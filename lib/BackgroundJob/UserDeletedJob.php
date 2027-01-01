<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\BackgroundJob;

use OCA\Forms\Constants;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * Deletes the forms of a deleted user. It is repeated after a day for the forms that could not be deleted, and keeps forms of a new user with the same ID then.
 */
class UserDeletedJob extends QueuedJob {
	private const RETRY_DELAY = 24 * 60 * 60;

	public function __construct(
		private readonly FormMapper $formMapper,
		private readonly FormsService $formsService,
		ITimeFactory $time,
		private readonly LoggerInterface $logger,
		private readonly IJobList $jobList,
	) {
		parent::__construct($time);
	}

	/**
	 * @param array{owner_id: string, form_ids?: list<int>} $argument the deleted user, and the only forms to delete when it is repeated
	 */
	#[\Override]
	public function run($argument): void {
		$ownerId = $argument['owner_id'];
		$this->logger->info('Deleting forms for deleted user {user}', [
			'user' => $ownerId
		]);

		$forms = $this->formMapper->findAllByOwnerId($ownerId, null, true);
		$failedIds = [];
		foreach ($forms as $form) {
			if (isset($argument['form_ids']) && !in_array($form->getId(), $argument['form_ids'], true)) {
				continue;
			}
			try {
				$this->formsService->deleteForm($form, Constants::FORM_DELETE_CAUSE_OWNER_DELETED);
			} catch (\Throwable $e) {
				$failedIds[] = $form->getId();
				$this->logger->error('Could not delete form {formId} of a deleted user', ['formId' => $form->getId(), 'exception' => $e]);
			}
		}
		if ($failedIds !== []) {
			$this->jobList->scheduleAfter(self::class, $this->time->getTime() + self::RETRY_DELAY, ['owner_id' => $ownerId, 'form_ids' => $failedIds]);
		}
	}
}
