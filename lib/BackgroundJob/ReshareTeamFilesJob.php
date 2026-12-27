<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\BackgroundJob;

use OCA\Forms\Db\FormMapper;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\UploadedFilesShareService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use OCP\Files\NotFoundException;
use Psr\Log\LoggerInterface;

/**
 * Shares the files uploaded to the forms of a team again: after the team got a new owner, or later because the team
 * folder was not available. It is repeated with growing delays of up to a day while the folder is not available.
 */
class ReshareTeamFilesJob extends QueuedJob {
	private const MAX_DELAY = 24 * 60 * 60;
	private const MAX_ATTEMPTS = 40;

	public function __construct(
		ITimeFactory $time,
		private readonly FormMapper $formMapper,
		private readonly CirclesService $circlesService,
		private readonly UploadedFilesShareService $uploadedFilesShareService,
		private readonly FilePathHelper $filePathHelper,
		private readonly IJobList $jobList,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	/**
	 * @param array{teamId: string, previousOwnerIds: list<string>, attempt: int} $argument
	 */
	#[\Override]
	public function run($argument): void {
		$this->circlesService->clearCache();
		$forms = $this->formMapper->findByTeam($argument['teamId']);
		if ($forms === []) {
			return;
		}
		try {
			$this->filePathHelper->getStorageFolder($forms[0]);
		} catch (TeamFolderNotAvailableException) {
			$attempt = $argument['attempt'];
			if ($attempt < self::MAX_ATTEMPTS) {
				$this->jobList->scheduleAfter(
					self::class,
					$this->time->getTime() + min($attempt ** 3 * 60, self::MAX_DELAY),
					['attempt' => $attempt + 1] + $argument,
				);
			} else {
				$this->logger->error('The uploaded files of the forms of team {teamId} could not be shared, as its team folder is not available', ['teamId' => $argument['teamId']]);
			}
			return;
		} catch (NotFoundException) {
			return;
		}
		foreach ($forms as $form) {
			if ($form->isMovingFiles()) {
				continue;
			}
			foreach ($argument['previousOwnerIds'] as $previousOwnerId) {
				$this->uploadedFilesShareService->removeAllForForm($form, $previousOwnerId);
			}
			if ($form->getDeletedAt() === null) {
				$this->uploadedFilesShareService->addAllForForm($form);
			}
		}
	}
}
