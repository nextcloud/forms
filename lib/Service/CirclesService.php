<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Forms\Service;

use OCA\Circles\CirclesManager;
use OCA\Circles\Db\CircleRequest;
use OCA\Circles\Events\ChangingCircleOwnerEvent;
use OCA\Circles\Exceptions\CircleNotFoundException;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Member;
use OCA\Circles\Service\FederatedUserService;
use OCP\App\IAppManager;
use OCP\Teams\ITeamManager;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\TeamFolder;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Wrapper around circles app API since it is not in a public namespace so we need to make sure that
 * having the app disabled is properly handled
 */
class CirclesService {
	private readonly bool $circlesEnabled;

	/** @var array<string, array> the teams of each user looked up in this request */
	private array $userTeams = [];

	/** @var array<string, array<string, int>> */
	private array $userLevels = [];

	private array $owningTeams = [];

	/** @var array<string, string> the names of the teams of a user looked up in this request */
	private array $teamNames = [];

	/** @var array<string, ?TeamFolder> the folder of each team looked up in this request */
	private array $teamFolders = [];

	public function __construct(
		private readonly IAppManager $appManager,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
		$this->circlesEnabled = $appManager->isEnabledForUser('circles');
	}

	public function isCirclesEnabled(): bool {
		return $this->circlesEnabled;
	}

	/**
	 * Whether teams can own forms on this server, which needs Nextcloud 36 with the Teams app
	 */
	public function areTeamFormsAvailable(): bool {
		return $this->circlesEnabled
			&& interface_exists(ITeamOwnedResourceProvider::class)
			&& class_exists(ChangingCircleOwnerEvent::class);
	}

	/**
	 * Get the level of a user in a team, as one of the `LEVEL_` constants of the Member class of the Teams app.
	 * Members of a group or team that is a member itself have the level of that group or team.
	 *
	 * @return ?int 0 if the user is no member or the team does not exist, null if the level could not be determined
	 */
	public function getUserLevel(string $teamId, string $userId): ?int {
		if (!$this->circlesEnabled) {
			return null;
		}
		if (isset($this->userLevels[$teamId][$userId])) {
			return $this->userLevels[$teamId][$userId];
		}

		try {
			$circle = $this->inSession(static function ($circlesManager) use ($teamId, $userId) {
				$circlesManager->startSession($circlesManager->getFederatedUser($userId, Member::TYPE_USER));
				return $circlesManager->getCircle($teamId);
			});
			$level = $circle->hasInitiator() ? $circle->getInitiator()->getLevel() : 0;
		} catch (CircleNotFoundException) {
			$level = 0;
		} catch (Throwable $e) {
			$this->logger->warning('Could not determine the level of a user in team {teamId}', ['teamId' => $teamId, 'exception' => $e]);
			return null;
		}

		return $this->userLevels[$teamId][$userId] = $level;
	}

	/**
	 * Whether a team exists
	 *
	 * @return ?bool null if that could not be determined
	 */
	public function teamExists(string $teamId): ?bool {
		$team = $this->getOwningTeam($teamId);
		return $team === null ? null : $team !== false;
	}

	/**
	 * Whether a team may own forms: personal, hidden, system and backend teams may not
	 */
	public function canOwnForms(string $teamId): bool {
		$team = $this->getOwningTeam($teamId);
		return $team instanceof Circle && self::isRegularTeam($team);
	}

	private static function isRegularTeam(Circle $team): bool {
		foreach ([Circle::CFG_SINGLE, Circle::CFG_PERSONAL, Circle::CFG_HIDDEN, Circle::CFG_SYSTEM, Circle::CFG_BACKEND, Circle::CFG_NO_OWNER] as $config) {
			if ($team->isConfig($config)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Get the user behind a member of a team
	 *
	 * @param string $memberId the single ID of the member
	 * @return ?string null if the member is no user of this server or could not be determined
	 */
	public function getUserIdOfMember(string $memberId): ?string {
		if (!$this->circlesEnabled) {
			return null;
		}

		try {
			$member = $this->container->get(CirclesManager::class)->getFederatedUser($memberId);
			return $member->getUserType() === Member::TYPE_USER && $member->isLocal() ? $member->getUserId() : null;
		} catch (Throwable $e) {
			$this->logger->warning('Could not find the user of a former member of a team', ['exception' => $e]);
			return null;
		}
	}

	/**
	 * Get the ID of the user who owns a team
	 *
	 * @return ?string null if the owner is no user of this server or could not be determined
	 */
	public function getTeamOwnerId(string $teamId): ?string {
		$team = $this->getOwningTeam($teamId);
		if (!$team instanceof Circle || !$team->hasOwner()) {
			return null;
		}
		$owner = $team->getOwner();
		return $owner->getUserType() === Member::TYPE_USER && $owner->isLocal() ? $owner->getUserId() : null;
	}

	/**
	 * Get the ID of the user of this server with the highest level in a team, of several the one who joined first.
	 * Members of a group or team that is a member itself have the level of that group or team.
	 *
	 * @return ?string null if the team has no such user or it could not be determined
	 */
	public function getHighestRankedUserId(string $teamId): ?string {
		$team = $this->getOwningTeam($teamId);
		if (!$team instanceof Circle) {
			return null;
		}
		$members = array_filter(
			$team->getInheritedMembers(),
			static fn (Member $member): bool => $member->getUserType() === Member::TYPE_USER && $member->isLocal(),
		);
		$levels = [];
		foreach ($team->getMembers() as $member) {
			$levels[$member->getSingleId()] = $member->getLevel();
		}
		$getLevel = static fn (Member $member): int => $member->getCircleId() === $teamId
			? $member->getLevel()
			: $levels[$member->getCircleId()] ?? Member::LEVEL_MEMBER;
		usort($members, static fn (Member $a, Member $b): int => [$getLevel($b), $a->getJoined()] <=> [$getLevel($a), $b->getJoined()]);
		return ($members[0] ?? null)?->getUserId();
	}

	/**
	 * Get the ID of the user of this server who is stored as owner of the forms of a team: its owner, or else the user with the highest level
	 */
	public function getFormOwnerId(string $teamId): ?string {
		return $this->getTeamOwnerId($teamId) ?? $this->getHighestRankedUserId($teamId);
	}

	/**
	 * Get the display name of a team
	 *
	 * @return ?string null if the team does not exist or could not be determined
	 */
	public function getTeamName(string $teamId): ?string {
		if (isset($this->teamNames[$teamId])) {
			return $this->teamNames[$teamId];
		}
		$team = $this->getOwningTeam($teamId);
		return $team instanceof Circle ? $team->getDisplayName() : null;
	}

	/**
	 * Get the folder that belongs to a team alone
	 *
	 * @return ?TeamFolder null if the team has none or it could not be determined
	 */
	public function getTeamFolder(string $teamId): ?TeamFolder {
		if (array_key_exists($teamId, $this->teamFolders)) {
			return $this->teamFolders[$teamId];
		}
		try {
			return $this->teamFolders[$teamId] = $this->container->get(ITeamManager::class)->getTeamFolderProvider()?->getTeamFolder($teamId);
		} catch (Throwable $e) {
			$this->logger->warning('Could not get the folder of team {teamId}', ['teamId' => $teamId, 'exception' => $e]);
			return null;
		}
	}

	/**
	 * Keep the folder of a team that is deleted, with its contents, for the administrators of the server
	 */
	public function keepTeamFolder(string $teamId): void {
		$folder = $this->container->get(ITeamManager::class)->getTeamFolderProvider()?->unlinkTeamFolder($teamId);
		if ($folder !== null) {
			$this->logger->error('Files of forms could not be moved out of the folder of the deleted team {teamId}. The team folder {folderId} ({mountPoint}) is kept with its contents.', [
				'teamId' => $teamId,
				'folderId' => $folder->getId(),
				'mountPoint' => $folder->getMountPoint(),
			]);
		}
	}

	/**
	 * Whether a team is known to have no folder, other than one that is not available at the moment, like while the Team folders app is disabled
	 */
	public function isWithoutTeamFolder(string $teamId): bool {
		try {
			$provider = $this->container->get(ITeamManager::class)->getTeamFolderProvider();
			return $provider === null
				? !isset($this->appManager->getAppInstalledVersions()['groupfolders'])
				: $provider->getTeamFolder($teamId) === null;
		} catch (Throwable) {
			return false;
		}
	}

	/**
	 * Forget everything looked up before, for a background job that runs in the same process as earlier ones
	 */
	public function clearCache(): void {
		$this->teamNames = [];
		$this->userTeams = [];
		$this->userLevels = [];
		$this->owningTeams = [];
		$this->teamFolders = [];
	}

	/**
	 * Get a team independent of the current user and app in the session of the Teams app
	 *
	 * @return Circle|false|null false if the team does not exist, null if that could not be determined
	 */
	private function getOwningTeam(string $teamId): Circle|false|null {
		if (!$this->circlesEnabled) {
			return null;
		}
		if (isset($this->owningTeams[$teamId])) {
			return $this->owningTeams[$teamId];
		}

		try {
			$team = $this->container->get(CircleRequest::class)->getCircle($teamId);
		} catch (CircleNotFoundException) {
			$team = false;
		} catch (Throwable $e) {
			$this->logger->warning('Could not get team {teamId}', ['teamId' => $teamId, 'exception' => $e]);
			return null;
		}

		return $this->owningTeams[$teamId] = $team;
	}

	/**
	 * Run a lookup in a session of its own, and continue the session that the Teams app is working with, if any
	 *
	 * @param \Closure $lookup gets the CirclesManager, starts the session it needs and returns the result
	 */
	private function inSession(\Closure $lookup): mixed {
		$circlesManager = $this->container->get(CirclesManager::class);
		$federatedUserService = $this->container->get(FederatedUserService::class);
		$user = $federatedUserService->getCurrentUser();
		$isSuperSession = $federatedUserService->canBypassCurrentUserCondition();
		try {
			return $lookup($circlesManager);
		} finally {
			$circlesManager->stopSession();
			if ($user !== null) {
				$federatedUserService->setCurrentUser($user);
			}
			$federatedUserService->bypassCurrentUserCondition($isSuperSession);
		}
	}

	/**
	 * Get a team with all its members, independent of the current user
	 */
	public function getCircle(string $circleId): ?Circle {
		return $this->getOwningTeam($circleId) ?: null;
	}

	/**
	 * Get a team as the current user sees it
	 *
	 * @param string $circleId the single ID of the team
	 * @return ?Circle the team, or null if it does not exist, the current user cannot see it or the Teams app is disabled
	 */
	public function getVisibleCircle(string $circleId): ?Circle {
		if (!$this->circlesEnabled) {
			return null;
		}

		try {
			$circlesManager = $this->container->get(CirclesManager::class);
			$circlesManager->startSession();
			try {
				return $circlesManager->getCircle($circleId);
			} finally {
				$circlesManager->stopSession();
			}
		} catch (Throwable) {
		}
		return null;
	}

	/**
	 * Check whether a user is a member of a team
	 *
	 * @return ?bool null if the Teams app is disabled or the membership could not be determined
	 */
	public function checkUserInCircle(string $circleId, string $userId): ?bool {
		$level = $this->getUserLevel($circleId, $userId);
		return $level === null ? null : $level >= Member::LEVEL_MEMBER;
	}

	/**
	 * Get the ids of all user which are member of a given circle
	 *
	 * @param string circleId Id of the circle
	 * @return string[]
	 */
	public function getCircleUsers(string $circleId): array {
		if (!$this->circlesEnabled) {
			$this->logger->debug('Teams app is disabled');
			return [];
		}

		$circle = $this->getCircle($circleId);
		if ($circle === null) {
			return [];
		}

		$users = [];
		try {
			$members = $circle->getInheritedMembers();
			$members = array_filter($members, fn ($member) => $member->getUserType() === Member::TYPE_USER);

			$users = array_map(fn ($user) => $user->getUserId(), $members);
		} catch (Throwable $error) {
			$this->logger->debug('Could not fetch users of team', ['error' => $error]);
		}
		return $users;
	}

	/**
	 * Get the ids of the teams a user is a member of, also through a group or another team
	 *
	 * @return list<string>
	 */
	public function getUserTeamIds(string $userId): array {
		return array_values(array_map(static fn ($team): string => $team->getSingleId(), $this->getUserTeams($userId)));
	}

	/**
	 * Get the teams a user can put forms into, sorted by name
	 *
	 * @return list<array{id: string, displayName: string}>
	 */
	public function getTeamsForForms(string $userId): array {
		if (!$this->areTeamFormsAvailable()) {
			return [];
		}
		$teams = [];
		foreach ($this->getUserTeams($userId) as $team) {
			if (self::isRegularTeam($team) && $this->getUserLevel($team->getSingleId(), $userId) >= Member::LEVEL_MEMBER) {
				$teams[] = ['id' => $team->getSingleId(), 'displayName' => $team->getDisplayName()];
			}
		}
		usort($teams, static fn (array $a, array $b): int => strnatcasecmp($a['displayName'], $b['displayName']));
		return $teams;
	}

	/**
	 * Get the teams a user is a member of and remember their names and the level of the user
	 */
	private function getUserTeams(string $userId): array {
		if (!$this->circlesEnabled) {
			$this->logger->debug('Teams app is disabled');
			return [];
		}
		if (isset($this->userTeams[$userId])) {
			return $this->userTeams[$userId];
		}

		try {
			$teams = $this->inSession(static function ($circlesManager) use ($userId) {
				$circlesManager->startSession($circlesManager->getLocalFederatedUser($userId));
				return $circlesManager->probeCircles();
			});
		} catch (Throwable $error) {
			$this->logger->debug('Could not fetch users of team', ['error' => $error]);
			return [];
		}
		foreach ($teams as $team) {
			$this->teamNames[$team->getSingleId()] = $team->getDisplayName();
			if ($team->hasInitiator()) {
				$this->userLevels[$team->getSingleId()][$userId] ??= $team->getInitiator()->getLevel();
			}
		}
		return $this->userTeams[$userId] = $teams;
	}
}
