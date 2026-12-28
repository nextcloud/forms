<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\Constants;
use OCA\Forms\ResponseDefinitions;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IAppConfig as IServerAppConfig;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;

/**
 * @psalm-import-type FormsAppConfig from ResponseDefinitions
 * @psalm-import-type FormsAppConfigGroup from ResponseDefinitions
 */
class ConfigService {
	private readonly ?IUser $currentUser;

	public function __construct(
		protected string $appName,
		private readonly IConfig $config,
		private readonly IAppConfig $appConfig,
		private readonly IServerAppConfig $serverAppConfig,
		private readonly IGroupManager $groupManager,
		IUserSession $userSession,
	) {
		$this->currentUser = $userSession->getUser();
	}

	/**
	 * Load the single values, decode, have default values
	 */
	public function getAllowPermitAll(): bool {
		return $this->appConfig->getAppValueBool(Constants::CONFIG_KEY_ALLOWPERMITALL, true);
	}
	public function getAllowPublicLink(): bool {
		return $this->appConfig->getAppValueBool(Constants::CONFIG_KEY_ALLOWPUBLICLINK, true);
	}
	public function getAllowCustomPublicToken(): bool {
		return $this->appConfig->getAppValueBool(Constants::CONFIG_KEY_ALLOWCUSTOMPUBLICTOKEN, false);
	}
	public function getAllowShowToAll(): bool {
		return $this->appConfig->getAppValueBool(Constants::CONFIG_KEY_ALLOWSHOWTOALL, true);
	}
	private function getUnformattedCreationAllowedGroups(): array {
		return $this->appConfig->getAppValueArray(Constants::CONFIG_KEY_CREATIONALLOWEDGROUPS, []);
	}
	/**
	 * @return list<FormsAppConfigGroup>
	 */
	public function getCreationAllowedGroups(): array {
		return $this->formatGroupsForMultiselect($this->getUnformattedCreationAllowedGroups());
	}
	public function getRestrictCreation(): bool {
		return $this->appConfig->getAppValueBool(Constants::CONFIG_KEY_RESTRICTCREATION, false);
	}

	public function getAllowConfirmationEmail(): bool {
		return $this->appConfig->getAppValueBool(Constants::CONFIG_KEY_ALLOWCONFIRMATIONEMAIL, false);
	}

	public function isMailConfigured(): bool {
		return $this->config->getSystemValue('mail_from_address', '') !== '';
	}

	public function getConfirmationEmailRateLimit(): int {
		return $this->appConfig->getAppValueInt(Constants::CONFIG_KEY_CONFIRMATIONEMAILRATELIMIT, 3);
	}

	public function getAllowComments(): bool {
		return $this->appConfig->getAppValueBool(Constants::CONFIG_KEY_ALLOWCOMMENTS, false);
	}

	/**
	 * Whether deleting a form moves it to the trash instead of deleting it permanently
	 */
	public function getAllowTrash(): bool {
		return $this->appConfig->getAppValueBool(Constants::CONFIG_KEY_ALLOWTRASH, true);
	}

	/**
	 * Whether users may delete a form permanently without moving it to the trash first, always true while the trash is turned off
	 */
	public function getAllowPermanentDelete(): bool {
		return !$this->getAllowTrash()
			|| $this->appConfig->getAppValueBool(Constants::CONFIG_KEY_ALLOWPERMANENTDELETE, true);
	}

	/**
	 * Days a form stays in the trash before it is deleted permanently: the default for a value below the minimum or not a number, the maximum for a value above it
	 */
	public function getTrashRetentionDays(): int {
		$days = $this->appConfig->getAppValueInt(Constants::CONFIG_KEY_TRASHRETENTIONDAYS, Constants::TRASH_RETENTION_DAYS_DEFAULT);
		if ($days < Constants::TRASH_RETENTION_DAYS_MIN) {
			return Constants::TRASH_RETENTION_DAYS_DEFAULT;
		}
		return min(Constants::TRASH_RETENTION_DAYS_MAX, $days);
	}

	/**
	 * Whether shares of disabled accounts are hidden, a sharing setting of Nextcloud that is enabled by default
	 */
	public function getHideDisabledUserShares(): bool {
		return $this->serverAppConfig->getValueString('files_sharing', 'hide_disabled_user_shares', 'yes') === 'yes';
	}

	/**
	 * Provide the full AppConfig
	 *
	 * @return FormsAppConfig
	 */
	public function getAppConfig(): array {
		return [
			Constants::CONFIG_KEY_ALLOWPERMITALL => $this->getAllowPermitAll(),
			Constants::CONFIG_KEY_ALLOWPUBLICLINK => $this->getAllowPublicLink(),
			Constants::CONFIG_KEY_ALLOWCUSTOMPUBLICTOKEN => $this->getAllowCustomPublicToken(),
			Constants::CONFIG_KEY_ALLOWSHOWTOALL => $this->getAllowShowToAll(),
			Constants::CONFIG_KEY_CREATIONALLOWEDGROUPS => $this->getCreationAllowedGroups(),
			Constants::CONFIG_KEY_RESTRICTCREATION => $this->getRestrictCreation(),
			Constants::CONFIG_KEY_ALLOWCONFIRMATIONEMAIL => $this->getAllowConfirmationEmail(),
			Constants::CONFIG_KEY_CONFIRMATIONEMAILRATELIMIT => $this->getConfirmationEmailRateLimit(),
			'isMailConfigured' => $this->isMailConfigured(),
			Constants::CONFIG_KEY_ALLOWCOMMENTS => $this->getAllowComments(),
			Constants::CONFIG_KEY_ALLOWTRASH => $this->getAllowTrash(),
			Constants::CONFIG_KEY_TRASHRETENTIONDAYS => $this->getTrashRetentionDays(),
			Constants::CONFIG_KEY_ALLOWPERMANENTDELETE => $this->appConfig->getAppValueBool(Constants::CONFIG_KEY_ALLOWPERMANENTDELETE, true),
			Constants::CONFIG_KEY_HIDDENHEADERIMAGES => array_values(array_filter($this->appConfig->getAppValueArray(Constants::CONFIG_KEY_HIDDENHEADERIMAGES, []), 'is_string')),
			Constants::CONFIG_KEY_ALLOWSHIPPEDHEADERIMAGES => $this->appConfig->getAppValueBool(Constants::CONFIG_KEY_ALLOWSHIPPEDHEADERIMAGES, true),

			// Additional, calculated information out of Config
			'canCreateForms' => $this->canCreateForms()
		];
	}

	/**
	 * Format the stored groups
	 *
	 * @param String[] $groups String Array of the groupIds
	 * @return list<FormsAppConfigGroup> Array of GroupObjects
	 */
	private function formatGroupsForMultiselect(array $groups): array {
		$formattedGroups = [];
		foreach ($groups as $groupId) {
			$group = $this->groupManager->get($groupId);
			if ($group instanceof IGroup) {
				$formattedGroups[] = [
					'groupId' => $groupId,
					'displayName' => $group->getDisplayName()
				];
			}
		}
		return $formattedGroups;
	}

	/**
	 * Check if a user is allowed to create Forms
	 *
	 * @param IUser|null $user the user to check, defaults to the current user
	 */
	public function canCreateForms(?IUser $user = null): bool {
		$user ??= $this->currentUser;
		if ($user === null) {
			return false;
		}

		// Restriction active or not
		if (!$this->getRestrictCreation()) {
			return true;
		}

		$userGroups = $this->groupManager->getUserGroupIds($user);
		// If array intersection is not empty, user is member of any allowed group.
		if (count(array_intersect($userGroups, $this->getUnformattedCreationAllowedGroups()))) {
			return true;
		}

		return false;
	}
}
