<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\BackgroundJob;

use OCA\Forms\Constants;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\UploadedFileMapper;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\CirclesService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use Psr\Log\LoggerInterface;

class CleanupUploadedFilesJob extends TimedJob {
	private const FILE_LIFETIME = '-1 hour';

	public function __construct(
		private readonly FilePathHelper $filePathHelper,
		private readonly CirclesService $circlesService,
		private readonly FormMapper $formMapper,
		private readonly UploadedFileMapper $uploadedFileMapper,
		private readonly LoggerInterface $logger,
		ITimeFactory $time,
	) {
		parent::__construct($time);

		$this->setInterval(60 * 60);
	}

	/**
	 * @param array $argument
	 */
	#[\Override]
	public function run($argument): void {
		$this->circlesService->clearCache();
		$dateTime = new \DateTimeImmutable(self::FILE_LIFETIME);

		$this->logger->info('Deleting files that were uploaded before {before} and still not submitted.', [
			'before' => $dateTime->format(\DateTimeImmutable::ATOM),
		]);

		$uploadedFiles = $this->uploadedFileMapper->findUploadedEarlierThan($dateTime);

		$deleted = 0;
		$foldersToCleanup = [];
		foreach ($uploadedFiles as $uploadedFile) {
			$this->logger->info('Deleting uploaded file "{originalFileName}" for form {formId}.', [
				'originalFileName' => $uploadedFile->getOriginalFileName(),
				'formId' => $uploadedFile->getFormId(),
			]);

			try {
				$form = $this->formMapper->findById($uploadedFile->getFormId(), true);
			} catch (DoesNotExistException) {
				$this->logger->warning('Could not find form {formId} for uploaded file deletion.', [
					'formId' => $uploadedFile->getFormId(),
				]);
				$this->uploadedFileMapper->delete($uploadedFile);
				continue;
			}

			$node = null;
			try {
				$node = $this->filePathHelper->findUploadedFile($form, $uploadedFile->getFileId());
				$storageFolder = $this->filePathHelper->getStorageFolder($form);
				$foldersToCleanup[$storageFolder->getPath()] = $storageFolder;
			} catch (TeamFolderNotAvailableException) {
				$this->logger->notice('The team folder of form {formId} is not available, its uploaded files are deleted later.', [
					'formId' => $form->getId(),
				]);
				continue;
			} catch (NotFoundException) {
			}

			if ($node !== null) {
				if (!$this->delete($node)) {
					continue;
				}
			} else {
				$this->logger->warning('Could not find uploaded file "{fileId}" for deletion.', [
					'fileId' => $uploadedFile->getFileId(),
				]);
			}

			$this->uploadedFileMapper->delete($uploadedFile);

			$deleted++;
		}

		$this->logger->info('Deleted {deleted} uploaded files.', ['deleted' => $deleted]);

		// now delete empty folders in user and team folders
		$deleted = 0;
		foreach ($foldersToCleanup as $path => $storageFolder) {
			$this->logger->info('Cleaning up empty folders in {path}.', ['path' => $path]);
			try {
				$unsubmittedFilesFolder = $storageFolder->get(Constants::UNSUBMITTED_FILES_FOLDER);
			} catch (NotFoundException) {
				continue;
			}
			if (!$unsubmittedFilesFolder instanceof Folder) {
				continue;
			}

			foreach ($unsubmittedFilesFolder->getDirectoryListing() as $node) {
				if ($node->getName() < $dateTime->getTimestamp() && $this->delete($node)) {
					$deleted++;
				}
			}
		}

		$this->logger->info('Deleted {deleted} folders.', ['deleted' => $deleted]);
	}

	/**
	 * @return bool whether the node was deleted, a failure is logged
	 */
	private function delete(Node $node): bool {
		try {
			$node->delete();
			return true;
		} catch (\Throwable $e) {
			$this->logger->warning('Could not delete {path}, it is tried again later.', ['path' => $node->getPath(), 'exception' => $e]);
			return false;
		}
	}
}
