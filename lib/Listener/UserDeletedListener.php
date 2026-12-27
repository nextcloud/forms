<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Listener;

use OCA\Forms\BackgroundJob\UserDeletedJob;
use OCA\Forms\Db\FavoriteMapper;
use OCA\Forms\Db\FormLabelMapper;
use OCA\Forms\Db\LabelMapper;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Service\FormsService;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Share\IShare;
use OCP\User\Events\UserDeletedEvent;

/**
 * @implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private readonly IJobList $jobList,
		private readonly FormsService $formsService,
		private readonly SubmissionMapper $submissionMapper,
		private readonly FavoriteMapper $favoriteMapper,
		private readonly FormLabelMapper $formLabelMapper,
		private readonly LabelMapper $labelMapper,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!($event instanceof UserDeletedEvent)) {
			return;
		}

		$userId = $event->getUser()->getUID();
		$this->formsService->deleteSharesWith(IShare::TYPE_USER, $userId);
		$this->formsService->clearCreator($userId);
		$this->submissionMapper->anonymizeByUser($userId);

		// Set a Cron-Job to delete the Users Forms.
		$this->jobList->add(UserDeletedJob::class, ['owner_id' => $userId]);
		$this->favoriteMapper->deleteByUser($userId);
		$this->formLabelMapper->deleteByUser($userId);
		$this->labelMapper->deleteByUser($userId);
	}
}
