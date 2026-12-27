<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
use OCA\Forms\BackgroundJob\MoveFormFilesJob;
use OCA\Forms\BackgroundJob\ReshareTeamFilesJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\OptionMapper;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Db\Share;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Db\UploadedFile;
use OCA\Forms\Db\UploadedFileMapper;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Helper\FilePathHelper;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJobList;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

/**
 * Creates forms for teams, and moves forms and their files into, out of and between teams
 */
class TeamFormsService {
	use TTransactional;

	/** Prefix of the app config keys with the arguments of the jobs that move files, followed by the id of the form */
	public const CONFIG_PREFIX_MOVE = 'moveFiles_';

	public function __construct(
		private readonly IDBConnection $db,
		private readonly FormMapper $formMapper,
		private readonly ShareMapper $shareMapper,
		private readonly QuestionMapper $questionMapper,
		private readonly OptionMapper $optionMapper,
		private readonly SubmissionMapper $submissionMapper,
		private readonly UploadedFileMapper $uploadedFileMapper,
		private readonly CirclesService $circlesService,
		private readonly FormsService $formsService,
		private readonly MediaService $mediaService,
		private readonly FormColorService $formColorService,
		private readonly UploadedFilesShareService $uploadedFilesShareService,
		private readonly FilePathHelper $filePathHelper,
		private readonly AuditLogger $auditLogger,
		private readonly IJobList $jobList,
		private readonly IAppConfig $appConfig,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Create an empty form of a team, which is shared with its members
	 *
	 * @throws OCSForbiddenException if the user is no member of the team
	 * @throws OCSBadRequestException if the team cannot own forms
	 */
	public function createForm(string $teamId, string $userId): Form {
		$form = $this->formsService->createEmptyForm($userId);
		$this->formColorService->updateColor($form);
		$this->assignToTeam($form, $teamId, $userId);
		$this->insertForm($form);
		$this->auditLogger->log(Operation::FormCreated, 'Form %s was created by "%s"', [
			'formId' => $form->getId(),
			'createdBy' => $userId,
			'sourceFormId' => null,
			'teamId' => $teamId,
		]);
		return $form;
	}

	/**
	 * Change the title of a form, and with it the name of the folder of its uploaded files
	 *
	 * @throws OCSForbiddenException if the form is archived or locked by another user
	 */
	public function renameForm(Form $form, string $title): void {
		if ($this->formsService->isFormArchived($form)) {
			throw new OCSForbiddenException($this->l10n->t('This form is archived and can not be modified'));
		}
		$this->formsService->checkFormLock($form);
		$form->setTitle($title);
		$this->formsService->syncFormUploadFolderName($form);
		if ($form->getHeaderImage() === null) {
			$this->formColorService->updateColor($form);
		}
		$this->formMapper->update($form);
	}

	/**
	 * Make a form that is not stored yet a form of a team, created by one of its members
	 *
	 * @param ?Form $source the form it is a copy of
	 * @throws OCSForbiddenException if the user is no member of the team, the source form is locked, or the team cannot store its files
	 * @throws OCSBadRequestException if the team cannot own forms, or the source form has images from outside its team folder
	 */
	public function assignToTeam(Form $form, string $teamId, string $userId, ?Form $source = null): void {
		$ownerId = $this->getOwnerForNewForm($teamId, $userId);
		$form->setTeamId($teamId);
		$form->setOwnerId($ownerId);
		$form->setCreatedBy($userId);
		if ($source !== null) {
			$this->checkNotLocked($source, $userId);
			$this->checkContent($form, $source->getId());
		}
	}

	/**
	 * Store a new form of a team together with the share with its members
	 */
	public function insertForm(Form $form): void {
		$share = $this->atomic(function () use ($form): Share {
			$this->formMapper->insert($form);
			return $this->shareWithOwningTeam($form);
		}, $this->db);
		$this->formsService->notifyNewShares($form, $share);
	}

	/**
	 * Share a form with the team that owns it, with the permissions of its members
	 */
	private function shareWithOwningTeam(Form $form): Share {
		$share = new Share();
		$share->setFormId($form->getId());
		$share->setShareType(IShare::TYPE_CIRCLE);
		$share->setShareWith((string)$form->getTeamId());
		$share->setPermissions(Constants::PERMISSIONS_TEAM_MEMBER);
		$this->shareMapper->insert($share);
		$this->auditLogger->logShare(Operation::ShareCreated, 'Share %s of form %s was created for the team that owns the form', $share, ['teamId' => $form->getTeamId()]);
		return $share;
	}

	/**
	 * Move a form into a team, out of the possession of a user or of another team
	 *
	 * Shares of a personal form belong to the user afterwards. Shares whose creator is no member of the team, and the
	 * share of the previous team, do not stay with them.
	 *
	 * @param string $userId the user who moves the form, who has the rights of its owner
	 * @param bool $acceptFileLoss whether the form is also moved if its files stay behind, as its previous team has no team folder any more
	 * @throws OCSForbiddenException if the user is no member of the team, the form is locked, or the team cannot store its files or has not enough space for them
	 * @throws OCSBadRequestException if the team cannot own forms, or the form has images from outside its team folder
	 * @throws OCSException with the code 409 if the form would lose its files and that is not accepted
	 */
	public function moveToTeam(Form $form, string $teamId, string $userId, bool $acceptFileLoss = false): void {
		$ownerId = $this->getOwnerForNewForm($teamId, $userId);
		$this->checkNotLocked($form, $userId);
		$source = clone $form;

		$form->setTeamId($teamId);
		$form->setOwnerId($ownerId);
		if ($source->getTeamId() === null) {
			$form->setCreatedBy($userId);
		} elseif (!$this->isMember($teamId, $form->getCreatedBy())) {
			$form->setCreatedBy(null);
		}
		$this->checkContent($form, $form->getId(), $form->getFileId() !== null);

		$this->move($form, $source, function (Share $share) use ($source, $teamId, $userId): ?string {
			$creator = $source->getTeamId() === null ? $userId : $share->getCreatedBy();
			return $this->isMember($teamId, $creator) ? $creator : null;
		}, $acceptFileLoss);
	}

	/**
	 * Move a form out of its team into the possession of a user
	 *
	 * @param bool $acceptFileLoss whether the form is also moved if its files stay behind, as its team has no team folder any more
	 * @throws OCSForbiddenException if the form is locked or its files do not fit into the home of the user
	 * @throws OCSException with the code 409 if the form would lose its files and that is not accepted
	 */
	public function moveToUser(Form $form, string $userId, bool $acceptFileLoss = false): void {
		$this->checkNotLocked($form, $userId);
		$source = clone $form;

		$form->setTeamId(null);
		$form->setOwnerId($userId);
		$form->setCreatedBy(null);

		$this->move($form, $source, static fn (): ?string => null, $acceptFileLoss);
	}

	/**
	 * Store the new owner of a team as owner of its forms. A job shares the files uploaded to them by the new owner then.
	 *
	 * @param ?string $ownerId the new owner, or null if that is no user of this server: the user with the highest role in the team is stored then
	 */
	public function updateTeamOwner(string $teamId, ?string $ownerId): void {
		$ownerId ??= $this->circlesService->getHighestRankedUserId($teamId);
		if ($ownerId === null) {
			$this->logger->warning('Team {teamId} has no user of this server who could own its forms', ['teamId' => $teamId]);
			return;
		}
		$forms = $this->formMapper->findByTeam($teamId, $ownerId);
		if ($forms === []) {
			return;
		}
		$this->atomic(function () use ($forms, $teamId, $ownerId): void {
			$this->jobList->add(ReshareTeamFilesJob::class, [
				'teamId' => $teamId,
				'previousOwnerIds' => array_values(array_unique(array_map(static fn (Form $form): string => $form->getOwnerId(), $forms))),
				'attempt' => 1,
			]);
			$this->formMapper->updateOwnerOfTeam($teamId, $ownerId);
		}, $this->db);
		foreach ($forms as $form) {
			$this->auditLogger->log(Operation::FormOwnerTransferred, 'The owner of form %s was changed from "%s" to "%s" with the owner of its team', [
				'formId' => $form->getId(),
				'oldOwnerId' => $form->getOwnerId(),
				'newOwnerId' => $ownerId,
				'teamId' => $teamId,
			]);
		}
	}

	/**
	 * Move all files now that still wait in the home of a user or the folder of a team, before it is deleted
	 *
	 * @param ?string $teamId the team, or null for the home of the user and the folders of the teams they own
	 * @return bool whether no files are left there
	 */
	public function finishMoves(?string $teamId, ?string $userId = null): bool {
		$jobIds = $this->findMoveJobIds($teamId, $userId);
		if ($jobIds === []) {
			return true;
		}
		$this->circlesService->clearCache();
		$isReachable = $teamId === null || $this->circlesService->teamExists($teamId) !== false;
		foreach ($jobIds as $jobId) {
			$this->jobList->getById($jobId)?->start($this->jobList);
		}
		return $isReachable && $this->findMoveJobIds($teamId, $userId) === [];
	}

	/**
	 * Find the jobs that move files out of the home of a user or the folder of a team
	 *
	 * @param ?string $teamId the team, or null for the home of the user and the folders of the teams they own
	 * @return list<string>
	 */
	private function findMoveJobIds(?string $teamId, ?string $userId): array {
		$jobIds = [];
		foreach ($this->jobList->getJobsIterator(MoveFormFilesJob::class, null, 0) as $job) {
			$argument = $job->getArgument();
			$sourceTeamId = $argument['sourceTeamId'];
			if ($teamId !== null
				? $sourceTeamId === $teamId
				: $userId === ($sourceTeamId === null ? $argument['sourceOwnerId'] : $this->circlesService->getTeamOwnerId($sourceTeamId))) {
				$jobIds[] = $job->getId();
			}
		}
		return $jobIds;
	}

	/**
	 * Queue the moves of files again whose jobs are gone, like after a cron run while Forms was disabled
	 */
	public function queueLostMoves(): void {
		$queued = [];
		foreach ($this->jobList->getJobsIterator(MoveFormFilesJob::class, null, 0) as $job) {
			$queued[$job->getArgument()['formId']] = true;
		}
		foreach ($this->appConfig->getAllAppValues(self::CONFIG_PREFIX_MOVE) as $argument) {
			if (is_array($argument) && !isset($queued[$argument['formId']])) {
				$this->logger->warning('The move of the files of form {formId} got lost and is queued again', ['formId' => $argument['formId']]);
				$this->jobList->add(MoveFormFilesJob::class, $argument);
			}
		}
	}

	/**
	 * Delete all forms of a deleted team permanently, also those in the trash. A form that fails is logged and skipped,
	 * a form that is moved out of the team meanwhile is kept.
	 */
	public function deleteFormsOfTeam(string $teamId): void {
		foreach ($this->formMapper->findByTeam($teamId) as $form) {
			try {
				if (($this->formMapper->findTeamIds([$form->getId()])[$form->getId()] ?? null) !== $teamId) {
					continue;
				}
				$this->formsService->deleteForm($form, Constants::FORM_DELETE_CAUSE_TEAM_DELETED);
			} catch (\Throwable $e) {
				$this->logger->error('Could not delete form {formId} of a deleted team', ['formId' => $form->getId(), 'exception' => $e]);
			}
		}
	}

	/**
	 * Bring the forms of a team in line with the team: they are deleted if it does not exist any more, and otherwise
	 * have its owner. Nothing changes while the Teams app is disabled or does not answer.
	 */
	public function reconcileTeam(string $teamId): void {
		$this->circlesService->clearCache();
		$exists = $this->circlesService->teamExists($teamId);
		if ($exists === false) {
			$this->deleteFormsOfTeam($teamId);
		} elseif ($exists === true) {
			$this->updateTeamOwner($teamId, $this->circlesService->getTeamOwnerId($teamId));
		}
	}

	/**
	 * Move the files of a form to where it stores them now: the uploaded files, the files of unfinished submissions and
	 * the linked results file. Files that were moved already are skipped, so it can be repeated after a failure.
	 * The files of a team that was deleted meanwhile are gone. If the form has no files but only
	 * folders for them, those are deleted when it has no storage now.
	 *
	 * @param Form $source the form as it was before the move
	 * @throws \Exception if not all files could be moved
	 */
	public function moveFiles(Form $form, Form $source): void {
		$this->circlesService->clearCache();
		if ($source->getTeamId() !== null) {
			if ($this->circlesService->teamExists($source->getTeamId()) === false) {
				$this->unlinkMissingFile($form);
				$this->shareFiles($form);
				return;
			}
			$source->setOwnerId($this->circlesService->getFormOwnerId($source->getTeamId()) ?? $source->getOwnerId());
		}
		$sourceStorage = $this->filePathHelper->getStorageFolder($source);
		try {
			$targetStorage = $this->filePathHelper->getStorageFolder($form);
		} catch (NotFoundException $e) {
			if ($this->hasFilesOfAnswers($form, $source)) {
				throw $e;
			}
			foreach ($this->filePathHelper->getAllFormFolders($source) as $folder) {
				$folder->delete();
			}
			return;
		}
		if ($sourceStorage->getId() === $targetStorage->getId()) {
			return;
		}

		$this->uploadedFilesShareService->removeAllForForm($source);
		foreach ($this->filePathHelper->getAllFormFolders($source) as $folder) {
			$this->deleteFoldersWithoutAnswers($form, $folder);
			FilePathHelper::mergeInto($folder, $this->filePathHelper->getUploadFolder($form, $this->filePathHelper->getFormUploadedFilesFolderPath($form)));
		}
		foreach ($this->uploadedFileMapper->findByFormId($form->getId()) as $uploadedFile) {
			$file = $this->findUnmovedFile($form, $source, $sourceStorage, $uploadedFile->getFileId());
			if ($file !== null) {
				$folder = $this->filePathHelper->getUploadFolder($form, ltrim(dirname((string)$sourceStorage->getRelativePath($file->getPath())), '/'));
				$file->move($folder->getPath() . '/' . $folder->getNonExistingName($file->getName()));
			}
		}
		foreach ($this->filePathHelper->getAllFormFolders($form) as $folder) {
			$this->deleteFoldersWithoutAnswers($form, $folder);
		}
		$this->moveLinkedFile($form, $source, $sourceStorage);

		$this->shareFiles($form);
	}

	/**
	 * Share the uploaded files of a form with everyone who sees its results, unless it has been moved to the trash
	 */
	public function shareFiles(Form $form): void {
		if ($this->formMapper->findById($form->getId(), true)->getDeletedAt() === null) {
			$this->uploadedFilesShareService->addAllForForm($form);
		}
	}

	/**
	 * Delete the uploaded files of submissions and questions of a form that were deleted before their files. The move of a form does it for files that wait to be moved.
	 *
	 * @param Form $storedAs the form with the owner and team whose storage is cleaned
	 */
	public function deleteFilesWithoutAnswers(Form $form, Form $storedAs): void {
		if ($form->isMovingFiles()) {
			return;
		}
		foreach ($this->filePathHelper->getAllFormFolders($storedAs) as $folder) {
			$this->deleteFoldersWithoutAnswers($form, $folder);
		}
	}

	/**
	 * Delete the uploaded files of submissions and questions that do not exist any more. The folders are listed before the
	 * submissions, so that the files of a submission stored meanwhile are kept. Files and folders that someone else put there are kept as well.
	 *
	 * @param Folder $formFolder a folder of uploaded files, with a folder for each submission and in it for each question
	 */
	private function deleteFoldersWithoutAnswers(Form $form, Folder $formFolder): void {
		$submissionFolders = $formFolder->getDirectoryListing();
		$submissionIds = array_flip($this->submissionMapper->findIdsByForm($form->getId()));
		$questionIds = array_flip(array_map(static fn (Question $question): int => $question->getId(), $this->questionMapper->findByForm($form->getId())));
		foreach ($submissionFolders as $submissionFolder) {
			if (!$submissionFolder instanceof Folder || !ctype_digit($submissionFolder->getName())) {
				continue;
			}
			$isDeleted = !isset($submissionIds[(int)$submissionFolder->getName()]);
			$nodes = $submissionFolder->getDirectoryListing();
			$deletedNodes = array_filter($nodes, static fn (Node $node): bool => preg_match('/^(\d+) - /', $node->getName(), $match) === 1
				&& ($isDeleted || !isset($questionIds[(int)$match[1]])));
			if ($isDeleted && count($deletedNodes) === count($nodes)) {
				$submissionFolder->delete();
				continue;
			}
			foreach ($deletedNodes as $node) {
				$node->delete();
			}
		}
	}

	/**
	 * Move the linked results file. A file that is not in the home of its user is copied, and a file that is in neither
	 * storage is unlinked from a team form.
	 */
	private function moveLinkedFile(Form $form, Form $source, Folder $sourceStorage): void {
		$fileId = $form->getFileId();
		if ($fileId === null) {
			return;
		}
		$file = $this->findUnmovedFile($form, $source, $sourceStorage, $fileId);
		if ($file instanceof File) {
			$folder = $this->filePathHelper->getUploadFolder($form, Constants::FILES_FOLDER);
			$path = $folder->getPath() . '/' . $folder->getNonExistingName($file->getName());
			$isForeign = $file->isShared() || ($source->getTeamId() === null && $file->isMounted());
			$form->setFileId(($isForeign ? $file->copy($path) : $file->move($path))->getId());
		} elseif ($form->getTeamId() !== null) {
			$this->unlinkMissingFile($form);
		}
	}

	/**
	 * Unlink the results file of a form if it is not where the form stores its files
	 *
	 * @throws TeamFolderNotAvailableException
	 */
	public function unlinkMissingFile(Form $form): void {
		if ($form->getFileId() === null) {
			return;
		}
		try {
			$exists = $this->filePathHelper->getStorageFolder($form)->getFirstNodeById($form->getFileId()) !== null;
		} catch (TeamFolderNotAvailableException $e) {
			throw $e;
		} catch (NotFoundException) {
			$exists = false;
		}
		if (!$exists) {
			$form->setFileId(null);
			$form->setFileFormat(null);
			$form->setFileTechnicalKeys(false);
		}
	}

	/**
	 * Find a file that is still where the form was before the move. The home of a user also contains the folders of
	 * their teams, so a file in the folder of the new team is not one of them.
	 */
	private function findUnmovedFile(Form $form, Form $source, Folder $sourceStorage, int $fileId): ?Node {
		if ($source->getTeamId() === null && $this->filePathHelper->isInStorage($form, $fileId)) {
			return null;
		}
		return $sourceStorage->getFirstNodeById($fileId);
	}

	/**
	 * Whether a form has a linked file or uploaded files, after deleting those of deleted submissions and questions
	 */
	private function hasFilesOfAnswers(Form $form, Form $source): bool {
		if ($form->getFileId() !== null || $this->uploadedFileMapper->findByFormId($form->getId()) !== []) {
			return true;
		}
		foreach ($this->filePathHelper->getAllFormFolders($source) as $folder) {
			$this->deleteFoldersWithoutAnswers($form, $folder);
		}
		return array_filter($this->filePathHelper->getAllFormFolders($source), static fn (Folder $folder): bool => $folder->getSize() !== 0) !== [];
	}

	/**
	 * @throws OCSForbiddenException if the files of a form do not fit into its new storage
	 */
	private function checkFreeSpace(Form $form, Form $source): void {
		if (!$this->filePathHelper->hasStorage($form)) {
			return;
		}
		$freeSpace = $this->filePathHelper->getStorageFolder($form)->getFreeSpace();
		if ($freeSpace < 0) {
			return;
		}
		$fileIds = array_map(static fn (UploadedFile $file): int => $file->getFileId(), $this->uploadedFileMapper->findByFormId($form->getId()));
		if ($source->getFileId() !== null) {
			$fileIds[] = $source->getFileId();
		}
		$sourceStorage = $this->filePathHelper->getStorageFolder($source);
		$nodes = [
			...$this->filePathHelper->getAllFormFolders($source),
			...array_filter(array_map($sourceStorage->getFirstNodeById(...), $fileIds)),
		];
		if (array_sum(array_map(static fn (Node $node): int|float => $node->getSize(), $nodes)) > $freeSpace) {
			throw new OCSForbiddenException($this->l10n->t('There is not enough free space to move the files of this form.'));
		}
	}

	/**
	 * Store a moved form with its shares, and queue the move of its files with the form locked until it is done
	 *
	 * @param \Closure(Share): ?string $getCreator the creator of a share after the move
	 * @throws OCSForbiddenException if the form was moved or locked meanwhile, or its files do not fit
	 * @throws OCSException with the code 409 if the form would lose its files and that is not accepted
	 */
	private function move(Form $form, Form $source, \Closure $getCreator, bool $acceptFileLoss): void {
		$hasFiles = $this->hasFiles($source, $acceptFileLoss);
		if ($hasFiles) {
			$this->checkFreeSpace($form, $source);
			$form->lockForMovingFiles();
		} else {
			$this->unlinkMissingFile($form);
			$form->setLockedBy(null);
			$form->setLockedUntil(null);
		}

		$teamShare = $this->atomic(function () use ($form, $source, $hasFiles, $getCreator): ?Share {
			if (!$this->formMapper->writeLockUnchanged($source)) {
				throw new OCSForbiddenException($this->l10n->t('Form is locked'));
			}
			$this->formMapper->update($form);
			$this->auditLogger->log(Operation::FormTeamChanged, 'Form %s was moved to %s', [
				'formId' => $form->getId(),
				'target' => $form->getTeamId() === null ? 'user "' . $form->getOwnerId() . '"' : 'team "' . $form->getTeamId() . '"',
				'oldTeamId' => $source->getTeamId(),
				'oldOwnerId' => $source->getOwnerId(),
				'newTeamId' => $form->getTeamId(),
				'newOwnerId' => $form->getOwnerId(),
			]);
			foreach ($this->shareMapper->findByForm($form->getId()) as $share) {
				$this->updateMovedShare($form, $source, $share, $getCreator($share));
			}
			if ($hasFiles) {
				$argument = [
					'formId' => $form->getId(),
					'sourceOwnerId' => $source->getOwnerId(),
					'sourceTeamId' => $source->getTeamId(),
					'attempt' => 1,
				];
				$this->appConfig->setAppValueArray(self::CONFIG_PREFIX_MOVE . $form->getId(), $argument, true);
				$this->jobList->add(MoveFormFilesJob::class, $argument);
			}
			return $form->getTeamId() === null ? null : $this->shareWithOwningTeam($form);
		}, $this->db);
		if ($teamShare !== null) {
			$this->formsService->notifyNewShares($form, $teamShare);
		} elseif (!$hasFiles) {
			$this->uploadedFilesShareService->addAllForForm($form);
		}
		$this->formsService->removeFormFavoritesAndLabelsWithoutAccess($form);
	}

	/**
	 * Delete a share with the previous or the new team, which the share of the owning team replaces, and a public link
	 * that loses its disabled creator, and set the creator of any other share
	 */
	private function updateMovedShare(Form $form, Form $source, Share $share, ?string $creator): void {
		$shareType = (int)$share->getShareType();
		$shareWith = (string)$share->getShareWith();
		$previousCreator = $share->getCreatedBy();
		if ($this->formsService->isOwningTeam($source, $shareType, $shareWith)
			|| $this->formsService->isOwningTeam($form, $shareType, $shareWith)
			|| ($previousCreator !== $creator && $this->formsService->isLinkOfDisabledCreator($share))) {
			$this->shareMapper->delete($share);
			$this->auditLogger->logShare(Operation::ShareDeleted, 'Share %s of form %s was deleted as the form was moved', $share, ['teamId' => $form->getTeamId()]);
			return;
		}
		if ($previousCreator === $creator) {
			return;
		}
		$share->setCreatedBy($creator);
		$this->shareMapper->update($share);
		$this->auditLogger->logShare(Operation::ShareUpdated, 'The creator of share %s of form %s was changed as the form was moved', $share, [
			'previousCreatedBy' => $previousCreator,
			'teamId' => $form->getTeamId(),
		]);
	}

	/**
	 * Whether a form has files to move, which are left out if its team has no team folder any more and their loss is accepted
	 *
	 * @throws OCSForbiddenException if it may have files that are not available at the moment
	 * @throws OCSException with the code 409 if it would lose its files and that is not accepted
	 */
	private function hasFiles(Form $form, bool $acceptFileLoss): bool {
		$hasFiles = $form->getFileId() !== null || $this->uploadedFileMapper->findByFormId($form->getId()) !== [];
		if ($this->filePathHelper->hasStorage($form)) {
			return $hasFiles || $this->filePathHelper->getAllFormFolders($form) !== [];
		}
		if (!$this->circlesService->isWithoutTeamFolder((string)$form->getTeamId())
			&& ($hasFiles || $this->questionMapper->findFormIdsWithType([$form->getId()], Constants::ANSWER_TYPE_FILE) !== [])) {
			throw new OCSForbiddenException($this->l10n->t('The team folder with the files of this form is not available at the moment. Try again later.'));
		}
		if (!$acceptFileLoss && ($hasFiles || $this->submissionMapper->hasAnswersWithFiles($form->getId()))) {
			throw new OCSException($this->l10n->t('The team of this form has no team folder any more, so its files cannot be moved. The form permanently loses its uploaded files and its linked spreadsheet.'), Http::STATUS_CONFLICT);
		}
		return false;
	}

	private function isMember(string $teamId, ?string $userId): bool {
		return $userId !== null && $this->circlesService->getUserLevel($teamId, $userId) >= Constants::TEAM_LEVEL_MEMBER;
	}

	/**
	 * Get the user to store as owner of a form that a user puts into a team
	 *
	 * @throws OCSForbiddenException if team forms are not available or the user is no member of the team
	 * @throws OCSBadRequestException if the team cannot own forms
	 */
	private function getOwnerForNewForm(string $teamId, string $userId): string {
		if (!$this->circlesService->areTeamFormsAvailable()) {
			throw new OCSForbiddenException($this->l10n->t('Teams cannot own forms on this server'));
		}
		if (!$this->isMember($teamId, $userId)) {
			$this->logger->debug('Only members of a team can add forms to it');
			throw new OCSForbiddenException($this->l10n->t('Only members of a team can add forms to it'));
		}
		$ownerId = $this->circlesService->canOwnForms($teamId) ? $this->circlesService->getTeamOwnerId($teamId) : null;
		return $ownerId ?? throw new OCSBadRequestException($this->l10n->t('This team cannot own forms'));
	}

	/**
	 * @throws OCSForbiddenException if the form is locked by another user or permanently
	 */
	private function checkNotLocked(Form $form, string $userId): void {
		$lockedUntil = $form->getLockedUntil();
		if ($lockedUntil === 0 || ($lockedUntil !== null && $lockedUntil >= time() && $form->getLockedBy() !== $userId)) {
			throw new OCSForbiddenException($this->l10n->t('Form is locked'));
		}
	}

	/**
	 * Check that a team can keep the questions, images and results file of a form
	 *
	 * @param Form $form the form with the team that shall own it
	 * @param int $contentFormId id of the form with the questions
	 * @throws OCSForbiddenException if the form needs a team folder and the team has none
	 * @throws OCSBadRequestException if images are shared from outside the team folder
	 */
	private function checkContent(Form $form, int $contentFormId, bool $hasLinkedFile = false): void {
		$questions = $this->questionMapper->findByForm($contentFormId);
		$needsStorage = $hasLinkedFile;
		$options = $this->optionMapper->findByQuestions(array_map(static fn (Question $question): int => $question->getId(), $questions));
		$foreignMedia = $this->mediaService->findNamesWithForeignMedia($form, $questions, $options);
		if (!$this->mediaService->isAllowedOnForm($form, $form->getHeaderImage()['url'] ?? null)) {
			array_unshift($foreignMedia, $this->l10n->t('Header image'));
		}
		foreach ($questions as $question) {
			$needsStorage = $needsStorage || $question->getType() === Constants::ANSWER_TYPE_FILE;
		}
		if ($needsStorage && !$this->filePathHelper->hasStorage($form)) {
			throw new OCSForbiddenException($this->l10n->t('The team needs a team folder, as the form has a file question or a linked spreadsheet.'));
		}
		if ($foreignMedia !== []) {
			throw new OCSBadRequestException($this->l10n->t('Images and media of a team form must be in the team folder. Replace or remove them first: %s', [implode(', ', $foreignMedia)]));
		}
	}
}
