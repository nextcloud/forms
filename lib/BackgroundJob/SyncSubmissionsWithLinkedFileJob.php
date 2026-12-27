<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\BackgroundJob;

use OCA\Forms\Db\FormMapper;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\SubmissionService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

class SyncSubmissionsWithLinkedFileJob extends QueuedJob {
	public const MAX_ATTEMPTS = 10;

	private static ?int $runningFormId = null;
	private static ?string $reservedMemory = null;
	private static bool $shutdownFunctionRegistered = false;

	public function __construct(
		ITimeFactory $time,
		private readonly FormMapper $formMapper,
		private readonly FilePathHelper $filePathHelper,
		private readonly CirclesService $circlesService,
		private readonly SubmissionService $submissionService,
		private readonly LoggerInterface $logger,
		private readonly IUserManager $userManager,
		private readonly IUserSession $userSession,
		private readonly IJobList $jobList,
	) {
		parent::__construct($time);
	}

	/**
	 * @param array $argument
	 */
	#[\Override]
	public function run($argument): void {
		$this->circlesService->clearCache();
		$oldUser = $this->userSession->getUser();
		$formId = $argument['form_id'];
		$attempt = $argument['attempt'] ?? 1;
		$this->watchForFatalError($formId);

		try {
			$form = $this->formMapper->findById($formId, true);

			$ownerId = $form->getOwnerId();
			$user = $this->userManager->get($ownerId);
			$this->userSession->setUser($user);

			$fileFormat = $form->getFileFormat();
			try {
				$storageFolder = $this->filePathHelper->getStorageFolder($form);
			} catch (TeamFolderNotAvailableException $e) {
				throw new \RuntimeException($e->getMessage(), 0, $e);
			}
			$file = $storageFolder->getFirstNodeById($form->getFileId())
				?? throw new NotFoundException('File not found');

			if (!$file instanceof File || $file->getExtension() !== $fileFormat) {
				$this->logger->notice('Form {formId} is linked to a node that is not a {fileFormat} file anymore, skipping synchronization', [
					'formId' => $formId,
					'fileFormat' => $fileFormat,
				]);
				return;
			}

			$file->putContent($this->submissionService->getSubmissionsData($form, $fileFormat, $file, (bool)$form->getFileTechnicalKeys()));
		} catch (DoesNotExistException) {
			$this->logger->info('Form {formId} does not exist anymore, skipping synchronization', [
				'formId' => $formId
			]);
		} catch (NotFoundException) {
			$this->logger->notice('Form {formId} linked to a file that doesn\'t exist anymore', [
				'formId' => $formId
			]);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Failed to synchronize form {formId} with the file (attempt {attempt} of {maxAttempts}), reason: {message}',
				[
					'formId' => $formId,
					'message' => $e->getMessage(),
					'attempt' => $attempt,
					'maxAttempts' => self::MAX_ATTEMPTS,
				]
			);

			if ($attempt < self::MAX_ATTEMPTS) {
				$this->jobList->scheduleAfter(
					SyncSubmissionsWithLinkedFileJob::class,
					$this->nextAttempt($attempt),
					['form_id' => $formId, 'attempt' => $attempt + 1]
				);
			}
		} finally {
			self::$runningFormId = null;
			self::$reservedMemory = null;
			$this->userSession->setUser($oldUser);
		}
	}

	/**
	 * Logs the id of the form being synchronized when a fatal error, such as
	 * an exhausted memory limit, ends the process during the synchronization.
	 */
	private function watchForFatalError(int $formId): void {
		self::$runningFormId = $formId;
		self::$reservedMemory = str_repeat(' ', 1024 * 1024);
		if (self::$shutdownFunctionRegistered) {
			return;
		}
		self::$shutdownFunctionRegistered = true;
		register_shutdown_function($this->onShutdown(...));
	}

	/**
	 * Releases the reserved memory and logs a fatal error that ended a running synchronization.
	 */
	private function onShutdown(): void {
		self::$reservedMemory = null;
		$this->logFatalError(error_get_last());
	}

	/**
	 * @param array{type: int, message: string, file: string, line: int}|null $error The last error, as error_get_last() returns it
	 */
	private function logFatalError(?array $error): void {
		if (self::$runningFormId === null || $error === null || $error['type'] !== E_ERROR) {
			return;
		}
		$this->logger->error('Synchronizing form {formId} with its linked file aborted with a fatal error: {message}', [
			'formId' => self::$runningFormId,
			'message' => $error['message'],
		]);
	}

	/**
	 * Calculates exponential delay (cubic growth) in seconds.
	 */
	private function nextAttempt(int $numberOfAttempt): int {
		return $this->time->getTime() + $numberOfAttempt ** 3 * 60;
	}
}
