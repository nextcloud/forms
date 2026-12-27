<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\Share;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Helper\FilePathHelper;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\IManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

class UploadedFilesShareService {
	public function __construct(
		private readonly FilePathHelper $filePathHelper,
		private readonly IManager $shareManager,
		private readonly ShareMapper $shareMapper,
		private readonly IUserSession $userSession,
		private readonly IUserManager $userManager,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * remove all linked files shares (oc_share) for collaborators who have 'view responses' on the given form.
	 */
	public function removeAllForForm(Form $form): void {
		$formShares = $this->shareMapper->findByForm($form->getId());
		foreach ($formShares as $formShare) {
			if (in_array(Constants::PERMISSION_RESULTS, $formShare->getPermissions(), true)) {
				$this->removeForCollaborator($form, $formShare);
			}
		}
	}

	/**
	 * create the linked files share (oc_share) of the form's upload folder for one collaborator (either user, group, or team) on the given form.
	 * Nothing is shared with the team that owns the form, which has the files in its team folder, or while that team has no team folder. A share the Files sharing refuses is logged and skipped, the form share stays.
	 * On a team form, and without a current user, the share is created as the creator of the form share or else as the owner of the form.
	 */
	public function addForCollaborator(Form $form, Share $formShare): void {
		if (!self::getsFilesShare($form, $formShare) || !$this->filePathHelper->hasStorage($form)) {
			return;
		}

		$currentUser = $this->userSession->getUser();
		if ($form->getTeamId() !== null || $currentUser === null) {
			$this->userSession->setVolatileActiveUser($this->userManager->get($formShare->getCreatedBy() ?? $form->getOwnerId()));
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
	 * remove the linked files share (oc_share) for one collaborator (either user, group, or team) on the given form.
	 */
	public function removeForCollaborator(Form $form, Share $formShare): void {
		if (!self::getsFilesShare($form, $formShare)) {
			return;
		}

		try {
			$folders = $this->filePathHelper->getAllFormFolders($form);
			foreach ($folders as $folder) {
				$folderShares = $this->shareManager->getSharesBy($form->getOwnerId(), $formShare->getShareType(), $folder, false, -1, 0, false);
				foreach ($folderShares as $folderShare) {
					if ($folderShare->getSharedWith() === $formShare->getShareWith()) {
						$this->shareManager->deleteShare($folderShare);
					}
				}
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to remove uploaded files share for form', ['exception' => $e]);
		}
	}
}
