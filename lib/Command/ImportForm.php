<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Command;

use OCA\Forms\Constants;
use OCA\Forms\Exception\InvalidFormFileException;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormFileService;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ImportForm extends Command {
	public function __construct(
		private readonly FormFileService $formFileService,
		private readonly ConfigService $configService,
		private readonly IUserManager $userManager,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('forms:import')
			->setDescription('Create a form from a form file')
			->addArgument('file', InputArgument::REQUIRED, 'Absolute path of the form file')
			->addOption('user', 'u', InputOption::VALUE_REQUIRED, 'User ID of the owner of the new form')
			->addOption('confirmation-mail', null, InputOption::VALUE_NONE, 'Apply the confirmation email in the file')
			->addOption('dates-and-access', null, InputOption::VALUE_NONE, 'Apply the opening date, expiration date and access of all accounts in the file')
			->addOption('labels', null, InputOption::VALUE_NONE, 'Give the form the labels in the file, creating missing ones');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$user = $this->userManager->get((string)$input->getOption('user'));
		if ($user === null) {
			$output->writeln('<error>User not found, set the owner with --user</error>');
			return self::FAILURE;
		}
		if (!$this->configService->canCreateForms($user)) {
			$output->writeln('<error>This user is not allowed to create forms</error>');
			return self::FAILURE;
		}

		$path = (string)$input->getArgument('file');
		if (!str_starts_with($path, '/')) {
			$output->writeln('<error>The path of the file must be absolute</error>');
			return self::FAILURE;
		}
		$content = is_file($path) ? @file_get_contents($path, length: Constants::MAX_FORM_FILE_SIZE + 1) : false;
		if ($content === false) {
			$output->writeln('<error>Cannot read the file</error>');
			return self::FAILURE;
		}

		try {
			$imported = $this->formFileService->import(
				$content,
				$user->getUID(),
				(bool)$input->getOption('confirmation-mail'),
				(bool)$input->getOption('dates-and-access'),
				(bool)$input->getOption('labels'),
			);
		} catch (InvalidFormFileException $e) {
			self::writeText($output, $e->getMessage());
			return self::FAILURE;
		}

		$output->writeln('Created form ' . $imported['form']->getId());
		foreach ($imported['droppedKeys'] as $key) {
			self::writeText($output, 'Left out: ' . $key);
		}
		foreach ($imported['skippedLabels'] as $label) {
			self::writeText($output, 'Label not added: ' . $label);
		}
		return self::SUCCESS;
	}

	/**
	 * Print a line with text from the file, without its control characters and without formatting
	 */
	private static function writeText(OutputInterface $output, string $text): void {
		$output->writeln((string)preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text), OutputInterface::OUTPUT_RAW);
	}
}
