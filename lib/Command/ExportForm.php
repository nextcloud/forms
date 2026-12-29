<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Command;

use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\FormFileService;
use OCP\AppFramework\Db\DoesNotExistException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ExportForm extends Command {
	public function __construct(
		private readonly FormMapper $formMapper,
		private readonly FormFileService $formFileService,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('forms:export')
			->setDescription('Export a form without its responses and shares to a form file')
			->addArgument('form-id', InputArgument::REQUIRED, 'ID of the form')
			->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Absolute path of the file to write instead of printing it')
			->addOption('confirmation-mail', null, InputOption::VALUE_NONE, 'Include the confirmation email')
			->addOption('dates-and-access', null, InputOption::VALUE_NONE, 'Include the opening date, expiration date and access of all accounts')
			->addOption('labels', null, InputOption::VALUE_NONE, 'Include the labels the owner gave the form');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
		$formId = filter_var($input->getArgument('form-id'), FILTER_VALIDATE_INT);
		if ($formId === false) {
			$errorOutput->writeln('<error>Invalid form ID</error>');
			return self::FAILURE;
		}

		$path = $input->getOption('output');
		if ($path !== null && !str_starts_with((string)$path, '/')) {
			$errorOutput->writeln('<error>The path of the file must be absolute</error>');
			return self::FAILURE;
		}

		try {
			$form = $this->formMapper->findById($formId);
		} catch (DoesNotExistException) {
			$errorOutput->writeln('<error>Form not found</error>');
			return self::FAILURE;
		}

		$content = $this->formFileService->export(
			$form,
			$form->getOwnerId(),
			(bool)$input->getOption('confirmation-mail'),
			(bool)$input->getOption('dates-and-access'),
			(bool)$input->getOption('labels'),
		);

		if ($path === null) {
			$output->writeln($content, OutputInterface::OUTPUT_RAW);
			return self::SUCCESS;
		}
		if (@file_put_contents((string)$path, $content) === false) {
			$errorOutput->writeln('<error>Cannot write the file</error>');
			return self::FAILURE;
		}
		$output->writeln('Exported form ' . $form->getId());
		return self::SUCCESS;
	}
}
