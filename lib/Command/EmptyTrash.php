<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Command;

use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class EmptyTrash extends Command {
	/** Most forms loaded at once when emptying the trash of all users */
	public const BATCH_SIZE = 500;

	public function __construct(
		private readonly FormMapper $formMapper,
		private readonly FormsService $formsService,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('forms:trash:empty')
			->setDescription('Delete the forms in the trash permanently, of one user or of all users')
			->addArgument('user-id', InputArgument::OPTIONAL, 'Owner whose personal forms in the trash are deleted, forms of teams are kept')
			->addOption('all-users', null, InputOption::VALUE_NONE, 'Delete the forms in the trash of all users and teams');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$userId = $input->getArgument('user-id');
		$allUsers = (bool)$input->getOption('all-users');
		if (($userId === null) === !$allUsers) {
			$output->writeln('<error>Give either a user ID or --all-users</error>');
			return self::FAILURE;
		}

		$deleted = 0;
		$failed = 0;
		do {
			$forms = $allUsers
				? $this->formMapper->findTrashedBefore(PHP_INT_MAX, self::BATCH_SIZE)
				: array_filter($this->formMapper->findTrashedByOwnerId((string)$userId, 0), static fn (Form $form): bool => $form->getTeamId() === null);
			$deletedInBatch = 0;
			foreach ($forms as $form) {
				try {
					$form = $this->formMapper->findById($form->getId(), true);
					if ($form->getDeletedAt() === null) {
						continue;
					}
					$this->formsService->deleteForm($form);
					$deletedInBatch++;
				} catch (DoesNotExistException) {
					continue;
				} catch (Throwable $e) {
					$failed++;
					$output->writeln('<error>Could not delete form ' . $form->getId() . ': ' . $e->getMessage() . '</error>');
				}
			}
			$deleted += $deletedInBatch;
		} while ($allUsers && $deletedInBatch > 0 && count($forms) === self::BATCH_SIZE);

		$output->writeln('Deleted ' . $deleted . ($deleted === 1 ? ' form' : ' forms') . ' from the trash');
		return $failed === 0 ? self::SUCCESS : self::FAILURE;
	}
}
