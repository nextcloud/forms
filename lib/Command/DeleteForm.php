<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Command;

use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class DeleteForm extends Command {
	public function __construct(
		private readonly FormMapper $formMapper,
		private readonly FormsService $formsService,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('forms:delete')
			->setDescription('Delete a form permanently, also from the trash, with its questions, shares, submissions and uploaded files')
			->addArgument('form-id', InputArgument::REQUIRED, 'ID of the form');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$formId = filter_var($input->getArgument('form-id'), FILTER_VALIDATE_INT);
		if ($formId === false) {
			$output->writeln('<error>Invalid form ID</error>');
			return self::FAILURE;
		}

		try {
			$form = $this->formMapper->findById($formId, true);
		} catch (DoesNotExistException) {
			$output->writeln('<error>Form not found</error>');
			return self::FAILURE;
		}

		$this->formsService->deleteForm($form);
		$output->writeln('Deleted form ' . $form->getId());
		return self::SUCCESS;
	}
}
