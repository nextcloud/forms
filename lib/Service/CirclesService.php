<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Forms\Service;

use OCA\Circles\CirclesManager;
use OCA\Circles\Exceptions\CircleNotFoundException;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Member;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Wrapper around circles app API since it is not in a public namespace so we need to make sure that
 * having the app disabled is properly handled
 */
class CirclesService {
	private readonly bool $circlesEnabled;

	private $userCircleCache = [];

	public function __construct(
		IAppManager $appManager,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
		$this->circlesEnabled = $appManager->isEnabledForUser('circles');
	}

	public function isCirclesEnabled(): bool {
		return $this->circlesEnabled;
	}

	public function getCircle(string $circleId): ?Circle {
		if (!$this->circlesEnabled) {
			return null;
		}

		try {
			$circlesManager = $this->container->get(CirclesManager::class);
			// Enforce current user condition since we always want the full list of members
			$circlesManager->startSuperSession();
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
		if (!$this->circlesEnabled) {
			return null;
		}

		if (isset($this->userCircleCache[$circleId][$userId])) {
			return $this->userCircleCache[$circleId][$userId];
		}

		try {
			$circlesManager = $this->container->get(CirclesManager::class);
			$federatedUser = $circlesManager->getFederatedUser($userId, Member::TYPE_USER);
			$circlesManager->startSession($federatedUser);
			try {
				$circle = $circlesManager->getCircle($circleId);
			} finally {
				$circlesManager->stopSession();
			}
			$member = $circle->getInitiator();
			$isUserInCircle = $member !== null && $member->getLevel() >= Member::LEVEL_MEMBER;
		} catch (CircleNotFoundException) {
			$isUserInCircle = false;
		} catch (Throwable) {
			return null;
		}

		$this->userCircleCache[$circleId] ??= [];
		$this->userCircleCache[$circleId][$userId] = $isUserInCircle;

		return $isUserInCircle;
	}

	/**
	 * Forget which users are members of which teams, after memberships changed
	 */
	public function clearMembershipCache(): void {
		$this->userCircleCache = [];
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

	public function getUserTeamIds(string $userId): array {
		if (!$this->circlesEnabled) {
			$this->logger->debug('Teams app is disabled');
			return [];
		}

		$teamsManager = $this->container->get(CirclesManager::class);

		try {
			$user = $teamsManager->getLocalFederatedUser($userId);
			$teamsManager->startSession($user);
			try {
				$teams = $teamsManager->probeCircles();
			} finally {
				$teamsManager->stopSession();
			}
		} catch (Throwable $error) {
			$this->logger->debug('Could not fetch users of team', ['error' => $error]);
			return [];
		}
		return array_map(fn (Circle $team) => $team->getSingleId(), $teams);
	}
}
