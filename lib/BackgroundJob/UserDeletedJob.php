<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\BackgroundJob;

use OCA\Forms\Constants;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\TeamFormsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * Deletes the forms of a deleted user, and gives the forms of the teams the user owned to the new owner of the team
 */
class UserDeletedJob extends QueuedJob {

	public function __construct(
		private readonly FormMapper $formMapper,
		private readonly FormsService $formsService,
		private readonly TeamFormsService $teamFormsService,
		ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	/**
	 * @param array $argument
	 */
	#[\Override]
	public function run($argument): void {
		$ownerId = $argument['owner_id'];
		$this->logger->info('Deleting forms for deleted user {user}', [
			'user' => $ownerId
		]);

		$forms = $this->formMapper->findAllByOwnerId($ownerId, null, true);
		$teamIds = [];
		foreach ($forms as $form) {
			if ($form->getTeamId() !== null) {
				$teamIds[$form->getTeamId()] = $form->getTeamId();
				continue;
			}
			$this->formsService->deleteForm($form, Constants::FORM_DELETE_CAUSE_OWNER_DELETED);
		}
		foreach ($teamIds as $teamId) {
			$this->teamFormsService->reconcileTeam($teamId);
		}
	}
}
