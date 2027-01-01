<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\BackgroundJob;

use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\TeamFormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Moves the files of a form after the form was moved into, out of or between teams, and unlocks the form
 *
 * A failed move is repeated with growing delays of up to a day, and an interrupted one after 12 hours. The form stays
 * locked until it succeeds, or until the user it belonged to does not exist any more after 10 attempts.
 */
class MoveFormFilesJob extends QueuedJob {
	private const MAX_DELAY = 24 * 60 * 60;
	private const MAX_RUNTIME = 12 * 60 * 60;
	private const MAX_ATTEMPTS_WITHOUT_USER = 10;

	public function __construct(
		ITimeFactory $time,
		private readonly FormMapper $formMapper,
		private readonly TeamFormsService $teamFormsService,
		private readonly FilePathHelper $filePathHelper,
		private readonly IUserManager $userManager,
		private readonly IJobList $jobList,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	/**
	 * @param array{formId: int, sourceOwnerId: string, sourceTeamId: ?string, attempt: int} $argument the form, and its owner and team before the move
	 */
	#[\Override]
	public function run($argument): void {
		$attempt = $argument['attempt'];
		$nextArgument = ['attempt' => $attempt + 1] + $argument;
		$this->jobList->scheduleAfter(self::class, $this->time->getTime() + self::MAX_RUNTIME, $nextArgument);

		$source = self::getSource($argument);

		$isSourceGone = $source->getTeamId() === null
			&& $attempt > self::MAX_ATTEMPTS_WITHOUT_USER
			&& !$this->userManager->userExists($source->getOwnerId());

		try {
			try {
				$form = $this->formMapper->findById($argument['formId'], true);
			} catch (DoesNotExistException) {
				foreach ($isSourceGone ? [] : $this->filePathHelper->getAllFormFolders($source) as $folder) {
					$folder->delete();
				}
				$this->finish($nextArgument);
				return;
			}

			if ($isSourceGone) {
				$this->teamFormsService->unlinkMissingFile($form);
				$this->teamFormsService->shareFiles($form);
			} else {
				$this->teamFormsService->moveFiles($form, $source);
			}
			if ($form->isMovingFiles()) {
				$form->setLockedUntil(null);
			}
			$this->formMapper->update($form);
			if ($form->getFileId() !== null) {
				$this->jobList->add(SyncSubmissionsWithLinkedFileJob::class, ['form_id' => $form->getId()]);
			}
			$this->finish($nextArgument);
		} catch (\Throwable $e) {
			$this->logger->error('Could not move the files of form {formId} (attempt {attempt}), the form stays locked', [
				'formId' => $argument['formId'],
				'attempt' => $attempt,
				'exception' => $e,
			]);
			$this->jobList->scheduleAfter(
				self::class,
				$this->time->getTime() + min($attempt ** 3 * 60, self::MAX_DELAY),
				$nextArgument,
			);
		}
	}

	/**
	 * Forget the move, and do not repeat it
	 *
	 * @param array{formId: int, sourceOwnerId: string, sourceTeamId: ?string, attempt: int} $nextArgument the argument of the scheduled repetition
	 */
	private function finish(array $nextArgument): void {
		$this->appConfig->deleteAppValue(TeamFormsService::CONFIG_PREFIX_MOVE . $nextArgument['formId']);
		$this->jobList->remove(self::class, $nextArgument);
	}

	/**
	 * Get the form as it was before the move, with its id, owner and team only
	 *
	 * @param array{formId: int, sourceOwnerId: string, sourceTeamId: ?string, attempt: int} $argument
	 */
	public static function getSource(array $argument): Form {
		return Form::fromParams([
			'id' => $argument['formId'],
			'ownerId' => $argument['sourceOwnerId'],
			'teamId' => $argument['sourceTeamId'],
		]);
	}
}
