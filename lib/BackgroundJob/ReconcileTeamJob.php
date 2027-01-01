<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\BackgroundJob;

use OCA\Forms\Service\TeamFormsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/**
 * Brings the forms of one team in line with the team after a change
 */
class ReconcileTeamJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly TeamFormsService $teamFormsService,
	) {
		parent::__construct($time);
	}

	/**
	 * @param array{teamId: string} $argument
	 */
	#[\Override]
	public function run($argument): void {
		$this->teamFormsService->reconcileTeam($argument['teamId']);
	}
}
