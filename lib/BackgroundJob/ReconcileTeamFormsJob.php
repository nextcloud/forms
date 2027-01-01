<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\BackgroundJob;

use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\TeamFormsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Brings the forms of all teams in line with their teams once a day, for changes of a team that Forms was not told about,
 * and queues moves of files again that got lost
 */
class ReconcileTeamFormsJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly FormMapper $formMapper,
		private readonly TeamFormsService $teamFormsService,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);

		$this->setInterval(24 * 60 * 60);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	/**
	 * @param mixed $argument
	 */
	#[\Override]
	protected function run($argument): void {
		try {
			$this->teamFormsService->queueLostMoves();
		} catch (Throwable $e) {
			$this->logger->error('Could not queue lost moves of files again', ['exception' => $e]);
		}
		foreach ($this->formMapper->findOwningTeamIds() as $teamId) {
			try {
				$this->teamFormsService->reconcileTeam($teamId);
			} catch (Throwable $e) {
				$this->logger->error('Could not check the forms of team {teamId}', ['teamId' => $teamId, 'exception' => $e]);
			}
		}
	}
}
