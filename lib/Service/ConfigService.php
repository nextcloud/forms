<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\Constants;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;

class ConfigService {
	private readonly ?IUser $currentUser;

	public function __construct(
		protected string $appName,
		private readonly IConfig $config,
		private readonly IAppConfig $appConfig,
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

	public function getAllowResultWebhook(): bool {
		return $this->appConfig->getAppValueBool(Constants::CONFIG_KEY_ALLOWRESULTWEBHOOK, false);
	}

	/**
	 * Hosts result webhook URLs must match, lower-cased. Empty means any host.
	 * An entry `http://host` also allows unencrypted http for that host, others only https.
	 *
	 * @return list<string>
	 */
	public function getResultWebhookAllowedHosts(): array {
		$hosts = $this->appConfig->getAppValueArray(Constants::CONFIG_KEY_RESULTWEBHOOKALLOWEDHOSTS, []);
		return array_values(array_unique(array_filter(array_map(
			static fn (mixed $host): string => is_string($host) ? strtolower(trim($host)) : '',
			$hosts,
		))));
	}

	private function getUnformattedResultWebhookAllowedGroups(): array {
		return $this->appConfig->getAppValueArray(Constants::CONFIG_KEY_RESULTWEBHOOKALLOWEDGROUPS, []);
	}
	public function getResultWebhookAllowedGroups(): array {
		return $this->formatGroupsForMultiselect($this->getUnformattedResultWebhookAllowedGroups());
	}

	/**
	 * Timeout in seconds for connecting to and calling a result webhook
	 */
	public function getResultWebhookTimeout(): int {
		$timeout = $this->appConfig->getAppValueInt(Constants::CONFIG_KEY_RESULTWEBHOOKTIMEOUT, Constants::RESULT_WEBHOOK_DEFAULT_TIMEOUT);
		return max(1, min(Constants::RESULT_WEBHOOK_MAX_TIMEOUT, $timeout));
	}

	/**
	 * Provide the full AppConfig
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
			Constants::CONFIG_KEY_ALLOWRESULTWEBHOOK => $this->getAllowResultWebhook(),
			Constants::CONFIG_KEY_RESULTWEBHOOKALLOWEDHOSTS => $this->getResultWebhookAllowedHosts(),
			Constants::CONFIG_KEY_RESULTWEBHOOKALLOWEDGROUPS => $this->getResultWebhookAllowedGroups(),
			Constants::CONFIG_KEY_RESULTWEBHOOKTIMEOUT => $this->getResultWebhookTimeout(),

			// Additional, calculated information out of Config
			'canCreateForms' => $this->canCreateForms(),
			'canConfigureResultWebhook' => $this->canConfigureResultWebhook(),
		];
	}

	/**
	 * Format the stored groups
	 *
	 * @param String[] $groups String Array of the groupIds
	 * @return Array[] Array of GroupObjects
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
	 * Check if currentUser is allowed to create Forms
	 * @return bool
	 */
	public function canCreateForms(): bool {
		if ($this->currentUser === null) {
			return false;
		}

		// Restriction active or not
		if (!$this->getRestrictCreation()) {
			return true;
		}

		$userGroups = $this->groupManager->getUserGroupIds($this->currentUser);
		// If array intersection is not empty, user is member of any allowed group.
		if (count(array_intersect($userGroups, $this->getUnformattedCreationAllowedGroups()))) {
			return true;
		}

		return false;
	}

	/**
	 * Check if the result webhook is enabled and the currentUser may configure it on forms they can edit
	 */
	public function canConfigureResultWebhook(): bool {
		if ($this->currentUser === null || !$this->getAllowResultWebhook()) {
			return false;
		}

		$allowedGroups = $this->getUnformattedResultWebhookAllowedGroups();
		if ($allowedGroups === []) {
			return true;
		}

		return count(array_intersect($this->groupManager->getUserGroupIds($this->currentUser), $allowedGroups)) > 0;
	}
}
