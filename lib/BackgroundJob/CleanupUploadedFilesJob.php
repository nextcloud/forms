<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\BackgroundJob;

use OCA\Forms\Constants;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\UploadedFileMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Share\IManager;
use OCP\Share\IShare;
use OCP\User\Exceptions\UserNotFoundException;
use Psr\Log\LoggerInterface;

class CleanupUploadedFilesJob extends TimedJob {
	private const FILE_LIFETIME = '-1 hour';

	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly FormMapper $formMapper,
		private readonly UploadedFileMapper $uploadedFileMapper,
		private readonly IManager $shareManager,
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
		$dateTime = new \DateTimeImmutable(self::FILE_LIFETIME);

		$this->logger->info('Deleting files that were uploaded before {before} and still not submitted.', [
			'before' => $dateTime->format(\DateTimeImmutable::ATOM),
		]);

		$uploadedFiles = $this->uploadedFileMapper->findUploadedEarlierThan($dateTime);

		$deleted = 0;
		$usersToCleanup = [];
		foreach ($uploadedFiles as $uploadedFile) {
			$this->logger->info('Deleting uploaded file "{originalFileName}" for form {formId}.', [
				'originalFileName' => $uploadedFile->getOriginalFileName(),
				'formId' => $uploadedFile->getFormId(),
			]);

			try {
				$form = $this->formMapper->findById($uploadedFile->getFormId());
			} catch (DoesNotExistException) {
				$this->logger->warning('Could not find form {formId} for uploaded file deletion.', [
					'formId' => $uploadedFile->getFormId(),
				]);
				$this->uploadedFileMapper->delete($uploadedFile);
				continue;
			}

			$usersToCleanup[$form->getOwnerId()] = true;
			try {
				$userFolder = $this->rootFolder->getUserFolder($form->getOwnerId());
			} catch (UserNotFoundException $e) {
				$this->logger->warning('Could not find user {ownerId} for uploaded file deletion.', [
					'ownerId' => $form->getOwnerId(),
				]);
				$this->uploadedFileMapper->delete($uploadedFile);
				continue;
			}

			$nodes = $userFolder->getById($uploadedFile->getFileId());

			if (!empty($nodes)) {
				$node = $nodes[0];
				$node->delete();
			} else {
				$this->logger->warning('Could not find uploaded file "{fileId}" for deletion.', [
					'fileId' => $uploadedFile->getFileId(),
				]);
			}

			$this->uploadedFileMapper->delete($uploadedFile);

			$deleted++;
		}

		$this->logger->info('Deleted {deleted} uploaded files.', ['deleted' => $deleted]);

		// Files uploaded to an upload share that were never registered leave no
		// database record behind, so every form owner needs to be checked.
		foreach ($this->formMapper->findAllOwnerIds() as $ownerId) {
			$usersToCleanup[$ownerId] = true;
		}

		// now delete empty folders in user folders
		$deleted = 0;
		foreach (array_keys($usersToCleanup) as $userId) {
			try {
				$userFolder = $this->rootFolder->getUserFolder($userId);
				$unsubmittedFilesFolder = $userFolder->get(Constants::UNSUBMITTED_FILES_FOLDER);
			} catch (UserNotFoundException|NotFoundException $e) {
				continue;
			}

			if (!$unsubmittedFilesFolder instanceof Folder) {
				continue;
			}

			$this->logger->info('Cleaning up empty folders for user {userId}.', ['userId' => $userId]);

			foreach ($unsubmittedFilesFolder->getDirectoryListing() as $node) {
				if ($node->getName() < $dateTime->getTimestamp()) {
					if ($node instanceof Folder) {
						$this->deleteUploadShares($node, $userId);
					}
					$node->delete();
					$deleted++;
				}
			}
		}

		$this->logger->info('Deleted {deleted} folders.', ['deleted' => $deleted]);
	}

	/**
	 * Delete link shares created for file question uploads within a folder
	 */
	private function deleteUploadShares(Folder $folder, string $userId): void {
		foreach ($this->shareManager->getSharesBy($userId, IShare::TYPE_LINK, $folder, false, -1) as $share) {
			$this->shareManager->deleteShare($share);
		}

		foreach ($folder->getDirectoryListing() as $node) {
			if ($node instanceof Folder) {
				$this->deleteUploadShares($node, $userId);
			}
		}
	}
}
