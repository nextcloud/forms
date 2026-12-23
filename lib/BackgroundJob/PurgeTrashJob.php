<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\BackgroundJob;

use OCA\Forms\Constants;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Override;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Deletes forms permanently once they have been in the trash for the configured number of days
 */
class PurgeTrashJob extends TimedJob {
	/** Most forms deleted in one run, the rest follows in the next run */
	public const BATCH_SIZE = 500;

	public function __construct(
		private readonly FormMapper $formMapper,
		private readonly FormsService $formsService,
		private readonly ConfigService $configService,
		private readonly LoggerInterface $logger,
		ITimeFactory $time,
	) {
		parent::__construct($time);

		$this->setInterval(60 * 60);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	/**
	 * @param mixed $argument
	 */
	#[Override]
	protected function run($argument): void {
		$before = $this->time->getTime() - $this->configService->getTrashRetentionDays() * 86400;

		foreach ($this->formMapper->findTrashedBefore($before, self::BATCH_SIZE) as $form) {
			try {
				$form = $this->formMapper->findById($form->getId(), true);
				if ($form->getDeletedAt() === null || $form->getDeletedAt() >= $before) {
					continue;
				}
				$this->formsService->deleteForm($form, Constants::FORM_DELETE_CAUSE_RETENTION);
			} catch (DoesNotExistException) {
				continue;
			} catch (Throwable $e) {
				$this->logger->error('Could not delete form {formId} from the trash', [
					'formId' => $form->getId(),
					'exception' => $e,
				]);
			}
		}
	}
}
