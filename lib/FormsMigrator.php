<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms;

use OCA\Forms\AppInfo\Application;
use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
use OCA\Forms\Db\Answer;
use OCA\Forms\Db\AnswerMapper;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Submission;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Helper\AnswerKeys;
use OCA\Forms\Model\ImportedForm;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormSerializer;
use OCA\Forms\Service\SubmissionService;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\UserMigration\IExportDestination;
use OCP\UserMigration\IImportSource;
use OCP\UserMigration\IMigrator;
use OCP\UserMigration\TMigratorBasicVersionHandling;
use OCP\UserMigration\UserMigrationException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class FormsMigrator implements IMigrator {
	use TMigratorBasicVersionHandling;

	private const PATH_ROOT = Application::APP_ID . '/';
	private const PATH_MYAPP_FILE = FormsMigrator::PATH_ROOT . 'forms.json';
	private const PATH_TRASH_FILE = FormsMigrator::PATH_ROOT . 'trash.json';

	/** Option id of an answer whose option was deleted before the export; no option has it */
	private const DELETED_OPTION_ID = 0;

	public function __construct(
		private AnswerMapper $answerMapper,
		private FormMapper $formMapper,
		private SubmissionMapper $submissionMapper,
		private FormSerializer $formSerializer,
		private SubmissionService $submissionService,
		private IL10N $l10n,
		private IUserManager $userManager,
		private ConfigService $configService,
		private AuditLogger $auditLogger,
	) {
	}

	/**
	 * Export user data: the forms in forms.json, the forms in the trash with their `deletedAt` in trash.json
	 *
	 * @throws UserMigrationException
	 */
	#[\Override]
	public function export(IUser $user, IExportDestination $exportDestination, OutputInterface $output): void {
		$output->writeln('Exporting forms information in ' . FormsMigrator::PATH_MYAPP_FILE . '…');

		try {
			$forms = $this->formMapper->findAllByOwnerId($user->getUID(), null, true);
			$exportDestination->addFileContents(FormsMigrator::PATH_MYAPP_FILE, json_encode($this->exportForms(
				array_filter($forms, fn (Form $form): bool => $form->getDeletedAt() === null),
			)));
			$exportDestination->addFileContents(FormsMigrator::PATH_TRASH_FILE, json_encode($this->exportForms(
				array_filter($forms, fn (Form $form): bool => $form->getDeletedAt() !== null),
			)));
		} catch (Throwable $e) {
			throw new UserMigrationException('Could not export forms', 0, $e);
		}
	}

	/**
	 * @param Form[] $forms
	 * @return list<array<string, mixed>> the forms with their questions and submissions, without ids
	 */
	private function exportForms(array $forms): array {
		$data = [];
		foreach ($forms as $form) {
			$formData = $this->formSerializer->serialize($form);
			$formData['submissions'] = $this->submissionService->getSubmissions($form->getId());

			if ($formData['deletedAt'] === null) {
				unset($formData['deletedAt']);
			}
			unset($formData['color']);
			foreach ($formData['submissions'] as $sKey => $submission) {
				unset($formData['submissions'][$sKey]['id']);
				unset($formData['submissions'][$sKey]['formId']);
				foreach ($submission['answers'] as $aKey => $answer) {
					// Do NOT unset questionId here, it is necessary to identify question/answers.
					unset($formData['submissions'][$sKey]['answers'][$aKey]['id']);
					unset($formData['submissions'][$sKey]['answers'][$aKey]['submissionId']);
				}
			}

			// Mark userIds with instance.
			foreach ($formData['submissions'] as $sKey => $submission) {
				// Anonymous submission or already migrated, just keep it.
				if (str_starts_with($submission['userId'], 'anon-user-')
					|| str_starts_with($submission['userId'], 'unknown~')) {
					continue;
				}

				// Try loading federated UserId, otherwise just mark userId as unknown.
				$exportId = '';
				$userEntity = $this->userManager->get($submission['userId']);
				if ($userEntity instanceof IUser) {
					$exportId = $userEntity->getCloudId();
				} else {
					// Fallback, should not occur regularly.
					$exportId = 'unknown~' . $submission['userId'];
				}
				$formData['submissions'][$sKey]['userId'] = $exportId;
			}

			// Add to catalog
			$data[] = $formData;
		}
		return $data;
	}

	/**
	 * Import user data
	 *
	 * @throws UserMigrationException
	 */
	#[\Override]
	public function import(IUser $user, IImportSource $importSource, OutputInterface $output): void {
		if ($importSource->getMigratorVersion($this->getId()) === null) {
			$output->writeln('No version for ' . static::class . ', skipping import…');
			return;
		}

		if (!$this->configService->canCreateForms($user)) {
			$output->writeln('User is not allowed to create forms, skipping import…');
			return;
		}

		$output->writeln('Importing forms information from ' . FormsMigrator::PATH_MYAPP_FILE . '…');

		try {
			$data = $this->readForms($importSource, FormsMigrator::PATH_MYAPP_FILE);
			if ($importSource->pathExists(FormsMigrator::PATH_TRASH_FILE)) {
				$data = array_merge($data, $this->readForms($importSource, FormsMigrator::PATH_TRASH_FILE));
			}
			foreach ($data as $formData) {
				$imported = $this->formSerializer->deserialize($formData, $user->getUID(), fn (ImportedForm $imported) => $this->insertSubmissions($imported, $formData));
				$title = self::printableTitle($formData['title']);
				if (in_array('opens', $imported->ignored, true)) {
					$output->writeln('Ignoring invalid opening date of form "' . $title . '"', OutputInterface::OUTPUT_RAW);
				}
				if (in_array('submissionMessage', $imported->ignored, true)) {
					$output->writeln('Ignoring the too long submission message of form "' . $title . '"', OutputInterface::OUTPUT_RAW);
				}
				if (in_array('headerImage', $imported->ignored, true)) {
					$output->writeln('Ignoring the header image of form "' . $title . '"', OutputInterface::OUTPUT_RAW);
				}
				if (array_intersect(['questions.extraSettings.media', 'questions.options.media'], $imported->ignored) !== []) {
					$output->writeln('Ignoring media of form "' . $title . '" because of too many unknown share links', OutputInterface::OUTPUT_RAW);
				}
				$this->auditLogger->log(Operation::FormCreated, 'Form %s of "%s" was created by an account import', [
					'formId' => $imported->form->getId(),
					'ownerId' => $imported->form->getOwnerId(),
				]);
			}
		} catch (Throwable $e) {
			throw new UserMigrationException('Could not properly import forms information', 0, $e);
		}
	}

	/**
	 * @return array<array-key, array<string, mixed>> the forms in a file of the archive
	 * @throws \JsonException if the file is no JSON
	 * @throws \UnexpectedValueException if the file is no list of forms
	 */
	private function readForms(IImportSource $importSource, string $path): array {
		$forms = json_decode($importSource->getFileContents($path), true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($forms)) {
			throw new \UnexpectedValueException($path . ' is no list of forms');
		}
		return $forms;
	}

	/**
	 * The title without characters that control a terminal
	 */
	private static function printableTitle(string $title): string {
		return (string)preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $title);
	}

	/**
	 * Store the submissions of a form
	 *
	 * @param array<string, mixed> $formData the exported form
	 */
	private function insertSubmissions(ImportedForm $imported, array $formData): void {
		$questionTypes = array_column($formData['questions'], 'type', 'id');
		$questionKeys = [];
		$hasOptionIds = true;
		foreach ($formData['questions'] as $questionData) {
			$questionKeys[$questionData['id']] = [$questionData['name'] ?? '', $questionData['correlationId'] ?? ''];
			$hasOptionIds = $hasOptionIds && count(array_column($questionData['options'], 'id')) === count($questionData['options']);
		}

		foreach ($formData['submissions'] as $submissionData) {
			$submission = new Submission();
			$submission->setFormId($imported->form->getId());
			$submission->setUserId($this->importedUserId($submissionData['userId']));
			$submission->setTimestamp($submissionData['timestamp']);

			$this->submissionMapper->insert($submission);

			$answersByKey = $submissionData['answersByKey'] ?? null;
			foreach ($submissionData['answers'] as $answerData) {
				if (!array_key_exists($answerData['questionId'], $imported->questionIds)) {
					continue;
				}

				$answer = new Answer();
				$answer->setSubmissionId($submission->getId());
				$answer->setQuestionId($imported->questionIds[$answerData['questionId']]);
				$answerText = $answerData['text'];
				if ($hasOptionIds && in_array($questionTypes[$answerData['questionId']], [Constants::ANSWER_TYPE_GRID, Constants::ANSWER_TYPE_RANKING, Constants::ANSWER_TYPE_DATEPOLL], true)) {
					$answerText = $this->mapOptionIdsOfAnswer($answerText, $imported->optionIds);
				}
				$answer->setText($answerText);
				if ($answersByKey === null) {
					$answer->setOptionId($imported->optionIdsByText[$answer->getQuestionId()][$answerText] ?? null);
				} elseif (isset($answerData['optionCorrelationId'])) {
					$answer->setOptionId($imported->optionIdsByCorrelationId[$answer->getQuestionId()][$answerData['optionCorrelationId']] ?? null);
				} elseif (self::takeDeletedOption($answersByKey, $questionKeys[$answerData['questionId']], $answerText)) {
					$answer->setOptionId(self::DELETED_OPTION_ID);
				}

				$this->answerMapper->insert($answer);
			}
		}
	}

	/**
	 * @param string $userId the exported id of a respondent, for users the federated cloud id
	 * @return string the id of the local user with this cloud id, or the exported id if there is none
	 */
	private function importedUserId(string $userId): string {
		$user = $this->userManager->get(substr($userId, 0, (int)strrpos($userId, '@')));
		return $user?->getCloudId() === $userId ? $user->getUID() : $userId;
	}

	/**
	 * @param array<array-key, mixed> $answersByKey the exported answers of a submission by the key of their question, without the deleted option afterwards
	 * @param list<string> $questionKeys the keys the question can have
	 * @return bool whether an answer with this text belongs to an option deleted before the export
	 */
	private static function takeDeletedOption(array &$answersByKey, array $questionKeys, string $text): bool {
		foreach ($questionKeys as $key) {
			$position = is_array($answersByKey[$key] ?? null) ? array_search(['deleted' => $text], $answersByKey[$key], true) : false;
			if ($position !== false) {
				unset($answersByKey[$key][$position]);
				return true;
			}
		}
		return false;
	}

	/**
	 * Replaces the exported option ids in the answer of a grid, ranking, or date poll question with the ids of the imported options
	 *
	 * Ranking answers are a list of option ids. Grid answers map row ids to a column id, a list of column ids, or column ids with numbers.
	 * Date poll answers map slot ids to yes, no, or maybe.
	 *
	 * @param string $answerText JSON answer as stored
	 * @param array<int, int> $optionIdMap exported option id to imported option id
	 * @return string JSON answer with the imported option ids, where options that were not exported are left out, or keep their place in a ranking as {@see DELETED_OPTION_ID}, or the text unchanged if it is no JSON array
	 */
	private function mapOptionIdsOfAnswer(string $answerText, array $optionIdMap): string {
		$value = json_decode($answerText, true);
		if (!is_array($value) || $value === []) {
			return $answerText;
		}

		$missing = array_is_list($value) ? self::DELETED_OPTION_ID : null;
		return json_encode(AnswerKeys::mapOptionIds($value, static fn (int|string $id): int|string|null => is_int($id) || ctype_digit($id) ? ($optionIdMap[$id] ?? $missing) : $id), JSON_THROW_ON_ERROR);
	}

	/**
	 * Unique AppID
	 */
	#[\Override]
	public function getId(): string {
		return 'forms';
	}

	/**
	 * App display name
	 */
	#[\Override]
	public function getDisplayName(): string {
		return $this->l10n->t('Forms');
	}

	/**
	 * Description for Data-Export
	 */
	#[\Override]
	public function getDescription(): string {
		return $this->l10n->t('Forms including questions and submissions');
	}
}
