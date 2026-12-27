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
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class TransferOwnership extends Command {
	public function __construct(
		private readonly FormMapper $formMapper,
		private readonly FormsService $formsService,
		private readonly IUserManager $userManager,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('forms:transfer-ownership')
			->setDescription('Transfer the ownership of a form to another user')
			->addArgument('form-id', InputArgument::REQUIRED, 'ID of the form')
			->addArgument('new-owner', InputArgument::REQUIRED, 'User ID of the new owner');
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

		if ($form->getTeamId() !== null) {
			$output->writeln('<error>The form belongs to a team, change the owner of the team or move the form out of the team instead</error>');
			return self::FAILURE;
		}

		$newOwner = $this->userManager->get((string)$input->getArgument('new-owner'));
		if ($newOwner === null) {
			$output->writeln('<error>New owner not found</error>');
			return self::FAILURE;
		}

		$this->formsService->transferOwnership($form, $newOwner);
		$output->writeln('Transferred form ' . $form->getId() . ' to ' . $newOwner->getUID());
		return self::SUCCESS;
	}
}
