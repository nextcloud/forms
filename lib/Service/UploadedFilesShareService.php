<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\AppInfo\Application;
use OCA\Forms\BackgroundJob\RemoveFilesShareJob;
use OCA\Forms\BackgroundJob\ReshareTeamFilesJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\Share;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Helper\FilePathHelper;
use OCP\BackgroundJob\IJobList;
use OCP\Files\NotFoundException;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\IManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

class UploadedFilesShareService {
	private const ATTRIBUTE_FORM_ID = 'formId';

	public function __construct(
		private readonly FilePathHelper $filePathHelper,
		private readonly IManager $shareManager,
		private readonly ShareMapper $shareMapper,
		private readonly IUserSession $userSession,
		private readonly IUserManager $userManager,
		private readonly LoggerInterface $logger,
		private readonly IJobList $jobList,
	) {
	}

	/**
	 * create the linked files shares (oc_share) for all collaborators who have 'view responses' on the given form.
	 */
	public function addAllForForm(Form $form): void {
		foreach ($this->shareMapper->findByForm($form->getId()) as $formShare) {
			if (in_array(Constants::PERMISSION_RESULTS, $formShare->getPermissions(), true)) {
				$this->shareUploadFolder($form, $formShare);
			}
		}
	}

	/**
	 * remove all linked files shares (oc_share) for collaborators who have 'view responses' on the given form.
	 *
	 * @param ?string $sharedBy the user who shared the files, null for the owner of the form
	 */
	public function removeAllForForm(Form $form, ?string $sharedBy = null): void {
		$this->removeForCollaborators($form, array_filter(
			$this->shareMapper->findByForm($form->getId()),
			static fn (Share $formShare): bool => in_array(Constants::PERMISSION_RESULTS, $formShare->getPermissions(), true),
		), $sharedBy);
	}

	/**
	 * create the linked files share (oc_share) of the form's upload folder for one collaborator, and also for all others with 'view responses' if a team form has no upload folder yet.
	 */
	public function addForCollaborator(Form $form, Share $formShare): void {
		if ($this->filePathHelper->lacksTeamUploadFolder($form)) {
			$this->addAllForForm($form);
			return;
		}
		$this->shareUploadFolder($form, $formShare);
	}

	/**
	 * create the linked files share (oc_share) of the form's upload folder for one collaborator (either user, group, or team) on the given form.
	 * Nothing is shared with the team that owns the form, which has the files in its team folder, or while that team has no team folder. If the team folder is not available at the moment, the files are shared later. A share the Files sharing refuses is logged and skipped, the form share stays.
	 * The share is created as the creator of the form share or else as the owner of the form. Nothing is shared if that user may not share files.
	 */
	private function shareUploadFolder(Form $form, Share $formShare): void {
		if (!self::getsFilesShare($form, $formShare)) {
			return;
		}
		if ($form->getTeamId() !== null) {
			try {
				$this->filePathHelper->getStorageFolder($form);
			} catch (TeamFolderNotAvailableException) {
				$this->jobList->add(ReshareTeamFilesJob::class, ['teamId' => $form->getTeamId(), 'previousOwnerIds' => [], 'attempt' => 1]);
				return;
			} catch (NotFoundException) {
				return;
			}
		}

		$currentUser = $this->userSession->getUser();
		$sharerId = $formShare->getCreatedBy() ?? $form->getOwnerId();
		if ($this->shareManager->sharingDisabledForUser($sharerId)) {
			$this->logger->info('The uploaded files of form {formId} are not shared, as user {userId} may not share files', ['formId' => $form->getId(), 'userId' => $sharerId]);
			return;
		}
		if ($currentUser?->getUID() !== $sharerId) {
			$this->userSession->setVolatileActiveUser($this->userManager->get($sharerId));
		}
		try {
			$uploadedFilesFolderPath = $this->filePathHelper->getFormUploadedFilesFolderPath($form);
			$folder = $this->filePathHelper->getUploadFolder($form, $uploadedFilesFolderPath);

			$folderShare = $this->shareManager->newShare();
			$folderShare->setShareType($formShare->getShareType());
			$folderShare->setSharedWith($formShare->getShareWith());
			$folderShare->setSharedBy($form->getOwnerId());
			$folderShare->setPermissions(\OCP\Constants::PERMISSION_READ);
			$folderShare->setNode($folder);
			$folderShare->setShareOwner($form->getOwnerId());
			$folderShare->setAttributes($folderShare->newAttributes()->setAttribute(Application::APP_ID, self::ATTRIBUTE_FORM_ID, (string)$form->getId()));

			$this->shareManager->createShare($folderShare);
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to create uploaded files share for form', ['exception' => $e]);
		} finally {
			$this->userSession->setVolatileActiveUser($currentUser);
		}
	}

	/**
	 * Whether the uploaded files of a form are shared with a collaborator: a user, a group or a team, except the team that owns the form
	 */
	private static function getsFilesShare(Form $form, Share $formShare): bool {
		return in_array($formShare->getShareType(), [IShare::TYPE_USER, IShare::TYPE_GROUP, IShare::TYPE_USERGROUP, IShare::TYPE_CIRCLE], true)
			&& ($formShare->getShareType() !== IShare::TYPE_CIRCLE || $formShare->getShareWith() !== $form->getTeamId());
	}

	/**
	 * remove the linked files share (oc_share) for one collaborator (either user, group, or team) on the given form, also of files that have not been moved yet, or later if the team folder is not available at the moment.
	 *
	 * @param ?string $sharedBy the user who shared the files, null for the owner of the form
	 */
	public function removeForCollaborator(Form $form, Share $formShare, ?string $sharedBy = null): void {
		$this->removeForCollaborators($form, [$formShare], $sharedBy);
	}

	/**
	 * @param array<Share> $formShares
	 */
	private function removeForCollaborators(Form $form, array $formShares, ?string $sharedBy): void {
		if ($formShares === []) {
			return;
		}
		$sharesOfUsers = [];
		foreach ([$form, ...$this->filePathHelper->getSourcesOfPendingMoves($form)] as $storedAs) {
			foreach ($formShares as $formShare) {
				$this->removeFilesShare($storedAs, $formShare, $sharedBy, $sharesOfUsers);
			}
		}
	}

	/**
	 * remove the linked files share (oc_share) for one collaborator where the given form stores its files.
	 *
	 * @param array<string, array<int, array<IShare>>> $sharesOfUsers see {@see removeFolderShares()}
	 */
	private function removeFilesShare(Form $form, Share $formShare, ?string $sharedBy, array &$sharesOfUsers): void {
		if (!self::getsFilesShare($form, $formShare)) {
			return;
		}

		$sharedBy ??= $form->getOwnerId();
		try {
			$this->removeFolderShares($form, $formShare->getShareType(), $formShare->getShareWith(), $sharedBy, $sharesOfUsers);
		} catch (TeamFolderNotAvailableException) {
			$this->jobList->add(RemoveFilesShareJob::class, [
				'formId' => $form->getId(),
				'shareType' => $formShare->getShareType(),
				'shareWith' => $formShare->getShareWith(),
				'sharedBy' => $sharedBy,
				'attempt' => 1,
			]);
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to remove uploaded files share for form', ['exception' => $e]);
		}
	}

	/**
	 * remove the linked files shares (oc_share) of a collaborator whose access was revoked earlier, unless they may view the responses again and the form is not in the trash.
	 *
	 * @throws TeamFolderNotAvailableException
	 */
	public function removeForFormerCollaborator(Form $form, int $shareType, string $shareWith, string $sharedBy): void {
		foreach ($form->getDeletedAt() === null ? $this->shareMapper->findByForm($form->getId()) : [] as $formShare) {
			if ($formShare->getShareType() === $shareType && $formShare->getShareWith() === $shareWith
				&& in_array(Constants::PERMISSION_RESULTS, $formShare->getPermissions(), true)) {
				return;
			}
		}
		$this->removeFolderShares($form, $shareType, $shareWith, $sharedBy);
	}

	/**
	 * Remove the shares of the upload folders of a form with one collaborator, also those of a disabled user. On a team form, the shares Forms created are removed wherever their folder is now and whatever it is called. Other shares of a team folder with more than read access were not created by Forms and stay.
	 *
	 * @param array<string, array<int, array<IShare>>> $sharesOfUsers the shares of users by user and share type, loaded once for several collaborators of a team form
	 * @throws TeamFolderNotAvailableException
	 */
	private function removeFolderShares(Form $form, int $shareType, string $shareWith, string $sharedBy, array &$sharesOfUsers = []): void {
		if ($form->getTeamId() !== null) {
			$sharesOfUsers[$sharedBy][$shareType] ??= $this->shareManager->getSharesBy($sharedBy, $shareType, null, false, -1, 0, false);
			foreach ($sharesOfUsers[$sharedBy][$shareType] as $key => $folderShare) {
				if ($folderShare->getSharedWith() === $shareWith
					&& $folderShare->getAttributes()?->getAttribute(Application::APP_ID, self::ATTRIBUTE_FORM_ID) === (string)$form->getId()) {
					$this->shareManager->deleteShare($folderShare);
					unset($sharesOfUsers[$sharedBy][$shareType][$key]);
				}
			}
		}
		foreach ($this->filePathHelper->getAllFormFolders($form) as $folder) {
			foreach ($this->shareManager->getSharesBy($sharedBy, $shareType, $folder, false, -1, 0, false) as $folderShare) {
				if ($folderShare->getSharedWith() === $shareWith
					&& ($form->getTeamId() === null || $folderShare->getPermissions() === \OCP\Constants::PERMISSION_READ)) {
					$this->shareManager->deleteShare($folderShare);
				}
			}
		}
	}
}
