<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Helper;

use OCA\Forms\BackgroundJob\DeleteFormFilesJob;
use OCA\Forms\BackgroundJob\MoveFormFilesJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Service\CirclesService;
use OCP\BackgroundJob\IJobList;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Teams\TeamFolder;

class FilePathHelper {
	private const TEAM_FOLDER_MOUNT_TYPE = 'group';
	private const MAX_FILE_IDS_IN_JOB = 200;

	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly IFilenameValidator $fileNameValidator,
		private readonly CirclesService $circlesService,
		private readonly IJobList $jobList,
	) {
	}

	/**
	 * Normalize a filename by replacing invalid characters
	 */
	public function normalizeFileName(string $fileName): string {
		return $this->fileNameValidator->sanitizeFilename($fileName, '-');
	}

	/**
	 * Normalize the name of a download by also replacing control characters and the characters whose ASCII form has a slash,
	 * such as ½, which the server refuses
	 */
	public function normalizeDownloadName(string $fileName): string {
		return (string)preg_replace(
			['/\p{Cc}+/u', '/[\x{BC}-\x{BE}\x{F7}\x{2044}\x{2100}\x{2101}\x{2105}\x{2106}\x{2150}-\x{215F}\x{2189}\x{2215}\x{2216}\x{33A7}\x{33A8}\x{33AE}\x{33AF}\x{33C6}\x{33DE}\x{33DF}\x{FE68}\x{FF0F}\x{FF3C}]/u'],
			[' ', '-'],
			$this->normalizeFileName($fileName),
		);
	}

	/**
	 * Get the folder that all files of a form are stored in: the home of its owner, or the folder of the team that owns it,
	 * also if the owner of the team has changed since the form was loaded
	 *
	 * @throws TeamFolderNotAvailableException if the folder of the team cannot be reached at the moment
	 * @throws NotFoundException if the owner does not exist or the team has no folder
	 */
	public function getStorageFolder(Form $form): Folder {
		$teamId = $form->getTeamId();
		if ($teamId === null) {
			try {
				return $this->rootFolder->getUserFolder($form->getOwnerId());
			} catch (\Exception $e) {
				throw new NotFoundException('The files of the owner are not available', 0, $e);
			}
		}

		$teamFolder = $this->circlesService->getTeamFolder($teamId);
		if ($teamFolder === null) {
			throw $this->circlesService->isWithoutTeamFolder($teamId)
				? new NotFoundException('The team has no team folder')
				: new TeamFolderNotAvailableException('The team folder is not available');
		}
		$storageFolder = $this->getTeamFolderOfUser($teamFolder, $form->getOwnerId());
		if ($storageFolder === null) {
			$ownerId = $this->circlesService->getFormOwnerId($teamId);
			$storageFolder = $ownerId === null || $ownerId === $form->getOwnerId() ? null : $this->getTeamFolderOfUser($teamFolder, $ownerId);
		}
		return $storageFolder
			?? throw new TeamFolderNotAvailableException('The team folder is not available to the owner of the form');
	}

	/**
	 * Get a team folder as a user has it among their files
	 *
	 * @return ?Folder null if the user does not exist or has something else at its place, like a folder of their own or an external storage
	 */
	private function getTeamFolderOfUser(TeamFolder $teamFolder, string $userId): ?Folder {
		try {
			$node = $this->rootFolder->getUserFolder($userId)->get($teamFolder->getMountPoint());
		} catch (\Exception) {
			return null;
		}
		$mount = $node->getMountPoint();
		return $node instanceof Folder && $mount->getMountType() === self::TEAM_FOLDER_MOUNT_TYPE && rtrim($mount->getMountPoint(), '/') === $node->getPath()
			? $node
			: null;
	}

	/**
	 * Whether files can be stored for a form, which a form of a team without a team folder cannot do
	 */
	public function hasStorage(Form $form): bool {
		if ($form->getTeamId() === null) {
			return true;
		}
		try {
			$this->getStorageFolder($form);
			return true;
		} catch (NotFoundException|NotPermittedException) {
			return false;
		}
	}

	/**
	 * Whether a team form has no folder with its current title for uploaded files yet, although files can be stored for it
	 */
	public function lacksTeamUploadFolder(Form $form): bool {
		if ($form->getTeamId() === null) {
			return false;
		}
		try {
			return !$this->getStorageFolder($form)->nodeExists($this->getFormUploadedFilesFolderPath($form));
		} catch (NotFoundException|NotPermittedException) {
			return false;
		}
	}

	/**
	 * Whether a file or folder is in the folder that the files of the form are stored in
	 */
	public function isInStorage(Form $form, int $fileId): bool {
		try {
			return $this->getStorageFolder($form)->getFirstNodeById($fileId) !== null;
		} catch (NotFoundException|NotPermittedException) {
			return false;
		}
	}

	/**
	 * Find a file uploaded to a form, also if it has not been moved yet to where the form stores its files now
	 *
	 * @throws TeamFolderNotAvailableException if the file could be in a folder that cannot be reached at the moment
	 */
	public function findUploadedFile(Form $form, int $fileId): ?Node {
		$notAvailable = null;
		foreach ([$form, ...$this->getSourcesOfPendingMoves($form)] as $source) {
			try {
				$file = $this->getStorageFolder($source)->getFirstNodeById($fileId);
			} catch (TeamFolderNotAvailableException $e) {
				$notAvailable = $e;
				continue;
			} catch (NotFoundException|NotPermittedException) {
				continue;
			}
			if ($file !== null) {
				return $file;
			}
		}
		if ($notAvailable !== null) {
			throw $notAvailable;
		}
		return null;
	}

	/**
	 * Delete the files of a form that could not be deleted with it, its answers or its questions in the background, also those that have not been moved yet
	 *
	 * @param list<int> $fileIds ids of files of unfinished submissions, of a form that is deleted
	 */
	public function deleteFilesLater(Form $form, array $fileIds = []): void {
		foreach ([$form, ...$this->getSourcesOfPendingMoves($form)] as $storedAs) {
			foreach ($fileIds === [] ? [[]] : array_chunk($fileIds, self::MAX_FILE_IDS_IN_JOB) as $fileIdsOfJob) {
				$this->jobList->add(DeleteFormFilesJob::class, [
					'formId' => $form->getId(),
					'ownerId' => $storedAs->getOwnerId(),
					'teamId' => $storedAs->getTeamId(),
					'fileIds' => $fileIdsOfJob,
					'attempt' => 1,
				]);
			}
		}
	}

	/**
	 * @return list<Form> the form as it was before each move whose files have not been moved yet
	 */
	public function getSourcesOfPendingMoves(Form $form): array {
		$sources = [];
		if ($form->isMovingFiles()) {
			foreach ($this->jobList->getJobsIterator(MoveFormFilesJob::class, null, 0) as $job) {
				$argument = $job->getArgument();
				if ($argument['formId'] === $form->getId()) {
					$sources[] = MoveFormFilesJob::getSource($argument);
				}
			}
		}
		return $sources;
	}

	/**
	 * Get the folder path for uploaded files of a form
	 */
	public function getFormUploadedFilesFolderPath(Form $form): string {
		return implode('/', [
			Constants::FILES_FOLDER,
			$this->normalizeFileName($form->getId() . ' - ' . $form->getTitle()),
		]);
	}

	/**
	 * Get the full file path for a specific uploaded file
	 */
	public function getUploadedFilePath(Form $form, int $submissionId, int $questionId, ?string $questionName, string $questionText): string {
		return implode('/', [
			$this->getFormUploadedFilesFolderPath($form),
			$submissionId,
			$this->normalizeFileName($questionId . ' - ' . ($questionName ?: $questionText))
		]);
	}

	/**
	 * Get all form folders matching the form ID prefix
	 * Useful for cleanup operations when form may have been renamed or deleted
	 * @return Folder[]
	 * @throws TeamFolderNotAvailableException
	 */
	public function getAllFormFolders(Form $form): array {
		$formsFolder = $this->getFormsFolder($form);
		if ($formsFolder === null) {
			return [];
		}

		$formFolderPrefix = $form->getId() . ' - ';
		$matchingFolders = [];

		// Collect all folders matching the form ID prefix
		foreach ($formsFolder->getDirectoryListing() as $node) {
			if (str_starts_with((string)$node->getName(), $formFolderPrefix) && $node instanceof Folder) {
				$matchingFolders[] = $node;
			}
		}

		return $matchingFolders;
	}

	/**
	 * Rename the upload folder to the form's current title.
	 * If that name already contains files, move the other folder's contents into it and delete the other folder.
	 */
	public function syncFormUploadFolderName(Form $form): void {
		try {
			$formsFolder = $this->getFormsFolder($form);
		} catch (TeamFolderNotAvailableException) {
			return;
		}
		if ($formsFolder === null) {
			return;
		}

		$newName = $this->normalizeFileName($form->getId() . ' - ' . $form->getTitle());
		$folders = $this->getAllFormFolders($form);
		if ($folders === []) {
			return;
		}

		$source = $folders[0];
		foreach ($folders as $candidate) {
			if ($candidate->getDirectoryListing() !== []) {
				$source = $candidate;
				break;
			}
		}

		if ($source->getName() !== $newName) {
			if ($formsFolder->nodeExists($newName)) {
				$existing = $formsFolder->get($newName);
				if ($existing instanceof Folder && $existing->getId() !== $source->getId()) {
					if ($existing->getDirectoryListing() === []) {
						$existing->delete();
					} else {
						self::mergeInto($source, $existing);
					}
				}
			}
			if (!$formsFolder->nodeExists($newName)) {
				$source->move($formsFolder->getPath() . '/' . $newName);
			}
		}

		foreach ($this->getAllFormFolders($form) as $leftover) {
			if ($leftover->getName() !== $newName && $leftover->getDirectoryListing() === []) {
				$leftover->delete();
			}
		}
	}

	/**
	 * Move the contents of a folder into another one, merging folders that exist in both, and delete it
	 */
	public static function mergeInto(Folder $folder, Folder $target): void {
		foreach ($folder->getDirectoryListing() as $node) {
			$existing = $target->nodeExists($node->getName()) ? $target->get($node->getName()) : null;
			if ($node instanceof Folder && $existing instanceof Folder) {
				self::mergeInto($node, $existing);
			} else {
				$node->move($target->getPath() . '/' . ($existing instanceof Node ? $target->getNonExistingName($node->getName()) : $node->getName()));
			}
		}
		$folder->delete();
	}

	/**
	 * Get the forms folder that holds the uploaded files of a form, or null if it is missing or, for a personal form, not
	 * in the owner's own storage
	 *
	 * @throws TeamFolderNotAvailableException
	 */
	public function getFormsFolder(Form $form): ?Folder {
		try {
			$formsFolder = $this->getStorageFolder($form)->get(Constants::FILES_FOLDER);

			if (!$formsFolder instanceof Folder
				|| ($form->getTeamId() === null && ($formsFolder->isShared() || $formsFolder->isMounted()))) {
				return null;
			}

			return $formsFolder;
		} catch (TeamFolderNotAvailableException $e) {
			throw $e;
		} catch (NotFoundException) {
			return null;
		}
	}

	/**
	 * Get the folder at the given path in the storage folder of a form, creating it if needed.
	 * Files of a personal form are only stored in the owner's own storage: a share the owner received
	 * under the forms folder name is moved to the next free name first
	 *
	 * @param string $path path relative to the storage folder, starting with the forms folder
	 * @throws NotFoundException if the form has no storage folder, see {@see getStorageFolder()}
	 * @throws NotPermittedException if another storage is mounted under the forms folder name,
	 *                               or the path is not a folder or cannot be created
	 */
	public function getUploadFolder(Form $form, string $path): Folder {
		$storageFolder = $this->getStorageFolder($form);
		if ($form->getTeamId() === null) {
			$this->releaseFormsFolderName($storageFolder);
		}

		try {
			$node = $storageFolder->get($path);
		} catch (NotFoundException) {
			return $storageFolder->newFolder($path);
		}

		if (!$node instanceof Folder) {
			throw new NotPermittedException('The upload path is not a folder');
		}

		return $node;
	}

	/**
	 * @throws NotPermittedException if another storage is mounted under the forms folder name
	 */
	private function releaseFormsFolderName(Folder $userFolder): void {
		try {
			$node = $userFolder->get(Constants::FILES_FOLDER);
		} catch (NotFoundException) {
			return;
		}

		if ($node->isShared()) {
			$node->move($userFolder->getPath() . '/' . $userFolder->getNonExistingName(Constants::FILES_FOLDER));
		} elseif ($node->isMounted()) {
			throw new NotPermittedException('Another storage is mounted at the forms folder');
		}
	}

	/**
	 * Get the submission folder for a specific submission
	 * Searches across all form folders to handle form renames
	 */
	public function getSubmissionFolder(Form $form, int $submissionId): ?Folder {
		$formFolders = $this->getAllFormFolders($form);

		// Search for submission folder in all matching form folders
		foreach ($formFolders as $formFolder) {
			try {
				$submissionFolder = $formFolder->get((string)$submissionId);
				if ($submissionFolder instanceof Folder) {
					return $submissionFolder;
				}
			} catch (NotFoundException) {
				// Continue to next form folder
			}
		}

		return null;
	}
}
