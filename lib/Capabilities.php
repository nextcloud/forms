<?php

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms;

use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\ConfigService;
use OCP\App\IAppManager;
use OCP\Capabilities\ICapability;

class Capabilities implements ICapability {
	public function __construct(
		private readonly IAppManager $appManager,
		private readonly ConfigService $configService,
		private readonly CirclesService $circlesService,
	) {
	}

	/**
	 * Provide App Capabilities
	 * @inheritdoc
	 * `trash.enabled` tells whether deleting a form moves it to the trash, `trash.retentionDays` how long it stays there,
	 * `trash.permanentDelete` whether a form not in the trash may be deleted permanently,
	 * `teamForms` whether teams can own forms
	 *
	 * @return array{forms: array{version: string, apiVersions: list<string>, trash: array{enabled: bool, retentionDays: int, permanentDelete: bool}, teamForms: bool}}
	 */
	#[\Override]
	public function getCapabilities() {
		return [
			'forms' => [
				'version' => $this->appManager->getAppVersion('forms'),
				'apiVersions' => ['v3'],
				'trash' => [
					'enabled' => $this->configService->getAllowTrash(),
					'retentionDays' => $this->configService->getTrashRetentionDays(),
					'permanentDelete' => $this->configService->getAllowPermanentDelete(),
				],
				'teamForms' => $this->circlesService->areTeamFormsAvailable(),
			]
		];
	}
}
