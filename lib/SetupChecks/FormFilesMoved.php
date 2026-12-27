<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\SetupChecks;

use OCA\Forms\BackgroundJob\MoveFormFilesJob;
use OCP\BackgroundJob\IJobList;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Lists the forms that stay locked because their files could not be moved to or from a team folder
 */
class FormFilesMoved implements ISetupCheck {
	private const MIN_FAILED_ATTEMPTS = 3;

	public function __construct(
		private readonly IJobList $jobList,
		private readonly IL10N $l10n,
	) {
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Files of moved forms');
	}

	#[\Override]
	public function getCategory(): string {
		return 'forms';
	}

	#[\Override]
	public function run(): SetupResult {
		$formIds = [];
		foreach ($this->jobList->getJobsIterator(MoveFormFilesJob::class, null, 0) as $job) {
			$argument = $job->getArgument();
			if (($argument['attempt'] ?? 1) > self::MIN_FAILED_ATTEMPTS) {
				$formIds[] = $argument['formId'];
			}
		}
		if ($formIds === []) {
			return SetupResult::success($this->l10n->t('The files of all forms that were moved to or from a team are in place.'));
		}
		return SetupResult::warning($this->l10n->t('The files of these forms could not be moved to or from a team folder, and the forms stay locked until it succeeds. The reason is in the log. Form IDs: %s', [implode(', ', $formIds)]));
	}
}
