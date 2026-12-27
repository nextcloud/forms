<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\BackgroundJob;

use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Share;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/**
 * Removes the favorites and labels on a form of every user who has no access to it any more
 */
class CleanUpFormAccessJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly FormMapper $formMapper,
		private readonly FormsService $formsService,
		private readonly CirclesService $circlesService,
	) {
		parent::__construct($time);
	}

	/**
	 * @param array{formId: int, shareType: ?int, shareWith: ?string, userId: ?string} $argument the form, the removed share and the only user whose access changed, if any
	 */
	#[\Override]
	public function run($argument): void {
		$this->circlesService->clearCache();
		try {
			$form = $this->formMapper->findById($argument['formId'], true);
		} catch (DoesNotExistException) {
			return;
		}

		$removedShare = null;
		if ($argument['shareType'] !== null) {
			$removedShare = new Share();
			$removedShare->setShareType($argument['shareType']);
			$removedShare->setShareWith($argument['shareWith'] ?? '');
		}
		$this->formsService->removeFormFavoritesAndLabelsWithoutAccess($form, $removedShare, $argument['userId'] ?? null, true);
	}
}
