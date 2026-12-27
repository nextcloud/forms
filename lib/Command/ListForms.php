<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Command;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Helper\OutputHelper;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @psalm-type FormsListRow = array{id: int, title: string, owner: string, team: ?string, state: string, submissions: int, internal_shares: int, public_shares: int, shared_to_all: bool, shown_in_forms_list: bool, trashed: bool, last_changed: string}
 */
class ListForms extends Command {
	private const BATCH_SIZE = 500;
	private const HEADERS = [
		'id', 'title', 'owner', 'team', 'state', 'submissions', 'internal_shares', 'public_shares',
		'shared_to_all', 'shown_in_forms_list', 'trashed', 'last_changed',
	];

	public function __construct(
		private readonly FormMapper $formMapper,
		private readonly SubmissionMapper $submissionMapper,
		private readonly ShareMapper $shareMapper,
		private readonly IUserManager $userManager,
		private readonly ITimeFactory $time,
		private readonly FormsService $formsService,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('forms:list')
			->setDescription('List forms on the instance')
			->setHelp("Share counts and access flags reflect stored settings, which may be disabled by the administrator.\nThe team is the ID of the team that owns a form, whose owner is the owner of the team; it is empty for personal forms.\nLast-changed timestamps use ISO 8601 with the server timezone; an unset timestamp is empty.")
			->addOption('user', null, InputOption::VALUE_REQUIRED, 'Filter by owner UID')
			->addOption('title', null, InputOption::VALUE_REQUIRED, 'Filter by a case-insensitive title substring')
			->addOption('state', null, InputOption::VALUE_REQUIRED, 'Filter by comma-separated states: ' . implode(', ', Constants::FORM_STATE_NAMES) . '; closed includes expired, unopened and full forms')
			->addOption('include-trashed', null, InputOption::VALUE_NONE, 'Include forms in the trash')
			->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: csv or json; defaults to a table, or json with --output')
			->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Absolute path of the file to write');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
		$owner = $input->getOption('user');
		$title = $input->getOption('title');
		$stateOption = $input->getOption('state');
		$format = $input->getOption('format');
		$path = $input->getOption('output');

		if ($owner !== null) {
			$owner = (string)$owner;
			$user = $this->userManager->get($owner);
			if ($user !== null) {
				$owner = $user->getUID();
			} elseif ($this->formMapper->findForListing($owner, null, true, 0, 1) === []) {
				$errorOutput->writeln('<error>Owner not found and no forms exist for this UID</error>');
				return self::FAILURE;
			}
		}
		$states = $stateOption === null ? null : array_map('trim', explode(',', (string)$stateOption));
		if ($states !== null && array_diff($states, Constants::FORM_STATE_NAMES) !== []) {
			$errorOutput->writeln('<error>Invalid state; use ' . implode(', ', Constants::FORM_STATE_NAMES) . '</error>');
			return self::FAILURE;
		}
		if ($format !== null && !in_array($format, ['csv', 'json'], true)) {
			$errorOutput->writeln('<error>Invalid format; use csv or json</error>');
			return self::FAILURE;
		}
		if ($path !== null && !str_starts_with((string)$path, '/')) {
			$errorOutput->writeln('<error>The path of the file must be absolute</error>');
			return self::FAILURE;
		}

		$rows = $this->listRows($owner, $title === null ? null : (string)$title, (bool)$input->getOption('include-trashed'), $states);

		try {
			if ($format === null && $path === null) {
				$this->writeTable($output, $rows);
				return self::SUCCESS;
			}
			if ($path === null && $format === 'csv') {
				foreach ($rows as &$row) {
					$row['title'] = OutputHelper::printableText($row['title']);
					$row['owner'] = OutputHelper::printableText($row['owner']);
				}
				unset($row);
			}
			$content = ($format ?? 'json') === 'json'
				? json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | ($path !== null ? JSON_UNESCAPED_UNICODE : 0)) . "\n"
				: $this->csv($rows);
			if ($format === 'csv' && $path !== null) {
				$content = "\xEF\xBB\xBF" . $content;
			}
		} catch (\JsonException|\RuntimeException $e) {
			$errorOutput->writeln('<error>Cannot format forms: ' . OutputFormatter::escape($e->getMessage()) . '</error>');
			return self::FAILURE;
		}
		if ($path === null) {
			$output->write($content, false, OutputInterface::OUTPUT_RAW);
		} elseif (@file_put_contents((string)$path, $content) !== strlen($content)) {
			$errorOutput->writeln('<error>Cannot write the file</error>');
			return self::FAILURE;
		} else {
			$output->writeln('Exported ' . count($rows) . (count($rows) === 1 ? ' form' : ' forms'));
		}
		return self::SUCCESS;
	}

	/**
	 * @param list<string>|null $states
	 * @return list<FormsListRow>
	 */
	private function listRows(?string $owner, ?string $title, bool $includeTrashed, ?array $states): array {
		$now = $this->time->getTime();
		$rows = [];
		$afterId = 0;
		$storedStates = null;
		if ($states !== null) {
			$storedStates = array_keys(array_intersect(Constants::FORM_STATE_NAMES, $states));
			if (in_array(Constants::FORM_STATE_NAMES[Constants::FORM_STATE_CLOSED], $states, true)
				&& !in_array(Constants::FORM_STATE_ACTIVE, $storedStates, true)) {
				$storedStates[] = Constants::FORM_STATE_ACTIVE;
			}
			sort($storedStates);
		}
		do {
			$forms = $this->formMapper->findForListing($owner, $title, $includeTrashed, $afterId, self::BATCH_SIZE, $storedStates);
			$formIds = array_map(static fn (Form $form): int => $form->getId(), $forms);
			$counts = $this->submissionMapper->countSubmissionsByForms($formIds);
			$expiredFormIds = $this->formsService->findExpiredFormIds($forms, $now);
			$matchingForms = [];
			foreach ($forms as $form) {
				$afterId = $form->getId();
				$count = $counts[$afterId] ?? 0;
				$state = $this->effectiveState($form, $count, in_array($afterId, $expiredFormIds, true), $now);
				if ($states !== null && !in_array($state, $states, true)) {
					continue;
				}
				$matchingForms[] = [$form, $count, $state];
			}
			$shares = $this->shareMapper->countSharesByForms(array_map(static fn (array $match): int => $match[0]->getId(), $matchingForms));
			foreach ($matchingForms as [$form, $count, $state]) {
				$id = $form->getId();
				$access = $form->getAccess();
				$lastUpdated = (int)$form->getLastUpdated();
				$rows[] = [
					'id' => $id,
					'title' => (string)$form->getTitle(),
					'owner' => $form->getOwnerId(),
					'team' => $form->getTeamId(),
					'state' => $state,
					'submissions' => $count,
					'internal_shares' => $shares[$id]['internal'] ?? 0,
					'public_shares' => $shares[$id]['public'] ?? 0,
					'shared_to_all' => $access['permitAllUsers'],
					'shown_in_forms_list' => $access['showToAllUsers'],
					'trashed' => $form->getDeletedAt() !== null,
					'last_changed' => $lastUpdated !== 0 ? date(DATE_ATOM, $lastUpdated) : '',
				];
			}
		} while (count($forms) === self::BATCH_SIZE);
		return $rows;
	}

	private function effectiveState(Form $form, int $count, bool $isExpired, int $now): string {
		if ($this->formsService->isFormArchived($form)) {
			return Constants::FORM_STATE_NAMES[Constants::FORM_STATE_ARCHIVED];
		}
		if ($isExpired
			|| !$this->formsService->hasFormOpened($form, $now)
			|| $this->formsService->hasReachedMaxSubmissions($form, $count)) {
			return Constants::FORM_STATE_NAMES[Constants::FORM_STATE_CLOSED];
		}
		return Constants::FORM_STATE_NAMES[Constants::FORM_STATE_ACTIVE];
	}

	/**
	 * @param list<FormsListRow> $rows
	 */
	private function writeTable(OutputInterface $output, array $rows): void {
		$table = new Table($output);
		$table->setHeaders(self::HEADERS);
		foreach ($rows as $row) {
			$row['title'] = OutputHelper::printableText($row['title']);
			$row['owner'] = OutputHelper::printableText($row['owner']);
			$table->addRow(array_map(static fn ($value): string => OutputFormatter::escape(self::stringValue($value)), array_values($row)));
		}
		$table->render();
	}

	private static function stringValue(int|string|bool|null $value): string {
		return is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
	}

	/**
	 * @param list<FormsListRow> $rows
	 */
	private function csv(array $rows): string {
		$stream = fopen('php://temp', 'w+');
		if ($stream === false) {
			throw new \RuntimeException('Cannot open CSV stream');
		}
		try {
			if (fputcsv($stream, self::HEADERS, ',', '"', '') === false) {
				throw new \RuntimeException('Cannot write CSV headers');
			}
			foreach ($rows as $row) {
				$row['title'] = OutputHelper::escapeCsv($row['title']);
				$row['owner'] = OutputHelper::escapeCsv($row['owner']);
				$values = array_map(self::stringValue(...), array_values($row));
				if (fputcsv($stream, $values, ',', '"', '') === false) {
					throw new \RuntimeException('Cannot write CSV row');
				}
			}
			rewind($stream);
			$content = stream_get_contents($stream);
			if ($content === false) {
				throw new \RuntimeException('Cannot read CSV stream');
			}
			return $content;
		} finally {
			fclose($stream);
		}
	}
}
