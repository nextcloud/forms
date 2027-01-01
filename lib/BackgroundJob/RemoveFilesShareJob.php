<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\BackgroundJob;

use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\UploadedFilesShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * Removes the share of the files uploaded to a team form from a collaborator whose access was revoked while the team
 * folder was not available. It is repeated with growing delays of up to a day until it succeeds.
 */
class RemoveFilesShareJob extends QueuedJob {
	private const MAX_DELAY = 24 * 60 * 60;

	public function __construct(
		ITimeFactory $time,
		private readonly FormMapper $formMapper,
		private readonly CirclesService $circlesService,
		private readonly UploadedFilesShareService $uploadedFilesShareService,
		private readonly IJobList $jobList,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	/**
	 * @param array{formId: int, shareType: int, shareWith: string, sharedBy: string, attempt: int} $argument
	 */
	#[\Override]
	public function run($argument): void {
		$this->circlesService->clearCache();
		try {
			$form = $this->formMapper->findById($argument['formId'], true);
			$this->uploadedFilesShareService->removeForFormerCollaborator($form, $argument['shareType'], $argument['shareWith'], $argument['sharedBy']);
		} catch (DoesNotExistException) {
			return;
		} catch (\Throwable $e) {
			$attempt = $argument['attempt'];
			$this->logger->warning('Could not remove the share of the files of form {formId} (attempt {attempt})', [
				'formId' => $argument['formId'],
				'attempt' => $attempt,
				'exception' => $e,
			]);
			$this->jobList->scheduleAfter(
				self::class,
				$this->time->getTime() + min($attempt ** 3 * 60, self::MAX_DELAY),
				['attempt' => $attempt + 1] + $argument,
			);
		}
	}
}
