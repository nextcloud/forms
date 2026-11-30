<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\BackgroundJob;

use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\ResultWebhookService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;

/**
 * Calls the result webhook of a submission whose respondent did not fetch the
 * result, e.g. because they closed the page right after submitting.
 */
class ResultWebhookFallbackJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly SubmissionMapper $submissionMapper,
		private readonly FormMapper $formMapper,
		private readonly FormsService $formsService,
		private readonly ResultWebhookService $resultWebhookService,
		private readonly IJobList $jobList,
	) {
		parent::__construct($time);
	}

	/**
	 * @param array{submissionId: int} $argument
	 */
	public function run($argument): void {
		try {
			$submission = $this->submissionMapper->findById($argument['submissionId']);
			$form = $this->formMapper->findById($submission->getFormId());
		} catch (DoesNotExistException) {
			return;
		}

		if ($submission->getResultToken() === null) {
			return;
		}

		// The respondent may still fetch the result, check again on a later run
		if (!$this->resultWebhookService->isResultTokenExpired($submission)) {
			$this->jobList->add(self::class, $argument);
			return;
		}

		$this->resultWebhookService->sendUnredeemed($form, $submission, $this->formsService->getQuestions($form->getId()));
	}
}
