<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\BackgroundJob;

use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\TeamFormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * Deletes the uploaded files that were left when their form, submission or question was deleted, for example as the
 * team folder was not available. It is repeated with growing delays of up to a day for about a month.
 */
class DeleteFormFilesJob extends QueuedJob {
	private const MAX_DELAY = 24 * 60 * 60;
	private const MAX_ATTEMPTS = 40;

	public function __construct(
		ITimeFactory $time,
		private readonly FormMapper $formMapper,
		private readonly FilePathHelper $filePathHelper,
		private readonly TeamFormsService $teamFormsService,
		private readonly CirclesService $circlesService,
		private readonly IJobList $jobList,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	/**
	 * @param array{formId: int, ownerId: string, teamId: ?string, fileIds: list<int>, attempt: int} $argument the form with its owner and team at that time, and files of unfinished submissions
	 */
	#[\Override]
	public function run($argument): void {
		$this->circlesService->clearCache();
		try {
			$storedAs = Form::fromParams(['id' => $argument['formId'], 'ownerId' => $argument['ownerId'], 'teamId' => $argument['teamId']]);
			try {
				$form = $this->formMapper->findById($argument['formId'], true);
				$this->teamFormsService->deleteFilesWithoutAnswers($form, $form);
				$this->teamFormsService->deleteFilesWithoutAnswers($form, $storedAs);
			} catch (DoesNotExistException) {
				$this->deleteFiles($storedAs, $argument['fileIds']);
			}
		} catch (\Throwable $e) {
			$attempt = $argument['attempt'];
			$this->logger->error('Could not delete the files of form {formId} (attempt {attempt} of {maxAttempts})', [
				'formId' => $argument['formId'],
				'attempt' => $attempt,
				'maxAttempts' => self::MAX_ATTEMPTS,
				'exception' => $e,
			]);
			if ($attempt < self::MAX_ATTEMPTS) {
				$this->jobList->scheduleAfter(
					self::class,
					$this->time->getTime() + min($attempt ** 3 * 60, self::MAX_DELAY),
					['attempt' => $attempt + 1] + $argument,
				);
			}
		}
	}

	/**
	 * @param list<int> $fileIds
	 */
	private function deleteFiles(Form $form, array $fileIds): void {
		foreach ($this->filePathHelper->getAllFormFolders($form) as $folder) {
			$folder->delete();
		}
		foreach ($fileIds as $fileId) {
			$this->filePathHelper->findUploadedFile($form, $fileId)?->delete();
		}
	}
}
