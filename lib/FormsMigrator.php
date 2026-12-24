<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms;

use OCA\Forms\AppInfo\Application;
use OCA\Forms\Db\Answer;
use OCA\Forms\Db\AnswerMapper;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Option;
use OCA\Forms\Db\OptionMapper;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Db\Submission;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Helper\JumpHelper;
use OCA\Forms\Helper\TechnicalNameHelper;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormColorService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\MediaService;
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

	public function __construct(
		private AnswerMapper $answerMapper,
		private FormMapper $formMapper,
		private OptionMapper $optionMapper,
		private QuestionMapper $questionMapper,
		private SubmissionMapper $submissionMapper,
		private FormsService $formsService,
		private MediaService $mediaService,
		private FormColorService $formColorService,
		private SubmissionService $submissionService,
		private IL10N $l10n,
		private IUserManager $userManager,
		private ConfigService $configService,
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
			$formData = $form->read();
			$formData['questions'] = $this->formsService->getQuestions($formData['id']);
			$formData['submissions'] = $this->submissionService->getSubmissions($formData['id']);

			// Unset ids and hash as we will anyways create new ones on import. UID is known through export.
			unset($formData['id']);
			unset($formData['hash']);
			unset($formData['ownerId']);
			if ($formData['deletedAt'] === null) {
				unset($formData['deletedAt']);
			}
			unset($formData['color']);
			foreach ($formData['questions'] as $qKey => $question) {
				// Do NOT unset ID of question here, as it is necessary for answers.
				unset($formData['questions'][$qKey]['formId']);
				foreach ($question['options'] as $oKey => $option) {
					unset($formData['questions'][$qKey]['options'][$oKey]['questionId']);
				}
			}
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

		$data = json_decode($importSource->getFileContents(FormsMigrator::PATH_MYAPP_FILE), true, 512, JSON_THROW_ON_ERROR);
		if ($importSource->pathExists(FormsMigrator::PATH_TRASH_FILE)) {
			$data = array_merge($data, json_decode($importSource->getFileContents(FormsMigrator::PATH_TRASH_FILE), true, 512, JSON_THROW_ON_ERROR));
		}
		try {
			foreach ($data as $formData) {
				$form = new Form();
				$form->setHash($this->formsService->generateFormHash());
				$form->setTitle($formData['title']);
				$form->setDescription($formData['description']);
				$form->setOwnerId($user->getUID());
				$form->setAccess($formData['access']);
				$form->setExpires($formData['expires']);
				$opens = (int)($formData['opens'] ?? 0);
				if ($opens !== 0 && !FormsService::areFormDatesValid($opens, (int)$formData['expires'])) {
					$output->writeln('Ignoring invalid opening date of form "' . $formData['title'] . '"');
					$opens = 0;
				}
				$form->setOpens($opens);
				$form->setIsAnonymous($formData['isAnonymous']);
				$form->setSubmitMultiple($formData['submitMultiple']);
				$form->setAllowEditSubmissions($formData['allowEditSubmissions']);
				$form->setShowExpiration($formData['showExpiration']);
				$form->setMaxSubmissions($formData['maxSubmissions'] ?? null);
				$form->setConfirmationEmailEnabled($formData['confirmationEmailEnabled'] ?? false);
				$form->setConfirmationEmailSubject($formData['confirmationEmailSubject'] ?? null);
				$form->setConfirmationEmailBody($formData['confirmationEmailBody'] ?? null);
				$form->setConfirmationEmailQuestionId(null); // Set to null initially, updated after questions are imported
				$form->setAllowComments($formData['allowComments'] ?? false);
				$form->setShuffleQuestions($formData['shuffleQuestions'] ?? false);
				$form->setShowProgressBar($formData['showProgressBar'] ?? false);
				$form->setDeletedAt(isset($formData['deletedAt']) ? (int)$formData['deletedAt'] : null);
				$headerImage = $formData['headerImage'] ?? null;
				if ($headerImage !== null && !$this->mediaService->isHeaderImageValid($headerImage)) {
					$output->writeln('Ignoring the header image of form "' . $formData['title'] . '"');
					$headerImage = null;
				}
				$form->setHeaderImage($headerImage);
				$this->formColorService->updateColor($form);

				$this->formMapper->insert($form);

				$questionIdMap = [];
				$correlationIds = [];
				$questionTypeMap = [];
				$optionIdMap = [];
				$optionIdsByText = [];
				$optionCorrelationIds = [];
				$questions = [];
				$questionNames = [];
				foreach ($formData['questions'] as $questionData) {
					$question = new Question();
					$question->setCorrelationId(self::importedCorrelationId($questionData['correlationId'] ?? null, $correlationIds));
					$question->setFormId($form->getId());
					$question->setOrder($questionData['order']);
					$question->setType($questionData['type']);
					$question->setIsRequired($questionData['isRequired']);
					$question->setText($questionData['text']);
					$question->setName(self::importedName($questionData['name'] ?? null, $questionNames));
					$question->setDescription($questionData['description']);
					$extraSettings = $questionData['extraSettings'];
					if (array_key_exists('media', $extraSettings) && !(is_array($extraSettings['media']) && FormsService::isMediaValid($extraSettings['media']))) {
						unset($extraSettings['media']);
					}
					$question->setExtraSettings($this->mediaService->withDetectedType($extraSettings));

					$this->questionMapper->insert($question);

					// Store QuestionId to map Answers.
					$questionIdMap[$questionData['id']] = $question->getId();
					$questionTypeMap[$questionData['id']] = $questionData['type'];
					$questions[] = $question;
					$questionOptions = [];
					$optionNames = [];

					foreach ($questionData['options'] as $optionData) {
						$option = new Option();
						$option->setCorrelationId(self::importedCorrelationId($optionData['correlationId'] ?? null, $correlationIds));
						$option->setQuestionId($question->getId());
						$option->setText($optionData['text']);
						$option->setName($questionData['type'] === Constants::ANSWER_TYPE_DATEPOLL ? '' : self::importedName($optionData['name'] ?? null, $optionNames, TechnicalNameHelper::RESERVED_OPTION_NAMES));
						$option->setOrder($optionData['order'] ?? null);
						$option->setOptionType($optionData['optionType'] ?? null);
						$media = $optionData['media'] ?? null;
						if (is_array($media) && FormsService::isMediaValid($media) && in_array($questionData['type'], Constants::ANSWER_TYPES_OPTION_MEDIA, true)) {
							$option->setMedia($this->mediaService->withDetectedType(['media' => $media])['media']);
						}

						$this->optionMapper->insert($option);
						$questionOptions[] = (string)$option->getCorrelationId();
						if (in_array($questionData['type'], Constants::ANSWER_TYPES_OPTION_ID, true)) {
							$optionIdsByText[$question->getId()][(string)$option->getText()] ??= $option->getId();
						}

						if (isset($optionData['id'])) {
							$optionIdMap[$optionData['id']] = $option->getId();
						}
					}
					$optionCorrelationIds[] = $questionOptions;
				}

				foreach (JumpHelper::removeInvalidJumpsOfCopies($questions, $optionCorrelationIds) as $question) {
					$this->questionMapper->update($question);
				}

				if (($formData['confirmationEmailQuestionId'] ?? null) !== null
					&& isset($questionIdMap[$formData['confirmationEmailQuestionId']])) {
					$form->setConfirmationEmailQuestionId($questionIdMap[$formData['confirmationEmailQuestionId']]);
					$this->formMapper->update($form);
				}

				foreach ($formData['submissions'] as $submissionData) {
					$submission = new Submission();
					$submission->setFormId($form->getId());
					$submission->setUserId($submissionData['userId']);
					$submission->setTimestamp($submissionData['timestamp']);

					$this->submissionMapper->insert($submission);

					foreach ($submissionData['answers'] as $answerData) {
						if (!array_key_exists($answerData['questionId'], $questionIdMap)) {
							continue;
						}

						$answer = new Answer();
						$answer->setSubmissionId($submission->getId());
						$answer->setQuestionId($questionIdMap[$answerData['questionId']]);
						$answerText = $answerData['text'];
						if ($optionIdMap !== [] && in_array($questionTypeMap[$answerData['questionId']], [Constants::ANSWER_TYPE_GRID, Constants::ANSWER_TYPE_RANKING, Constants::ANSWER_TYPE_DATEPOLL], true)) {
							$answerText = $this->mapOptionIdsOfAnswer($answerText, $optionIdMap);
						}
						$answer->setText($answerText);
						$answer->setOptionId($optionIdsByText[$answer->getQuestionId()][$answerText] ?? null);

						$this->answerMapper->insert($answer);
					}
				}
			}
		} catch (Throwable $e) {
			throw new UserMigrationException('Could not properly import forms information', 0, $e);
		}
	}

	/**
	 * Replaces the exported option ids in the answer of a grid, ranking, or date poll question with the ids of the imported options
	 *
	 * Ranking answers are a list of option ids. Grid answers map row ids to a column id, a list of column ids, or column ids with numbers.
	 * Date poll answers map slot ids to yes, no, or maybe.
	 *
	 * @param string $answerText JSON answer as stored
	 * @param array<int, int> $optionIdMap exported option id to imported option id
	 * @return string JSON answer with the imported option ids, or the text unchanged if it is no JSON array
	 */
	private function mapOptionIdsOfAnswer(string $answerText, array $optionIdMap): string {
		$value = json_decode($answerText, true);
		if (!is_array($value) || $value === []) {
			return $answerText;
		}

		$map = static fn (mixed $id): mixed => (is_int($id) || is_string($id)) ? ($optionIdMap[$id] ?? $id) : $id;
		if (array_is_list($value)) {
			return json_encode(array_map($map, $value), JSON_THROW_ON_ERROR);
		}

		$mapped = [];
		foreach ($value as $rowId => $cell) {
			if (is_array($cell) && array_is_list($cell)) {
				$cell = array_map($map, $cell);
			} elseif (is_array($cell)) {
				$cell = array_combine(array_map($map, array_keys($cell)), $cell);
			} else {
				$cell = $map($cell);
			}
			$mapped[$map($rowId)] = $cell;
		}
		return json_encode($mapped, JSON_THROW_ON_ERROR);
	}

	/**
	 * @param array<string, true> $taken names already used among the siblings, extended by the returned one
	 * @param list<string> $reserved names that are not allowed
	 * @return string the exported technical name, or empty if it is no string, breaks the rule, is reserved or already used
	 */
	private static function importedName(mixed $name, array &$taken, array $reserved = []): string {
		if (!is_string($name) || !TechnicalNameHelper::isValid($name) || isset($taken[$name]) || in_array($name, $reserved, true)) {
			return '';
		}
		$taken[$name] = true;
		return $name;
	}

	/**
	 * @param array<string, true> $seen correlation IDs already used in the imported form, extended by the returned one
	 * @return string|null the exported correlation ID, or null so that a new one is assigned if it is no correlation ID,
	 *                     the nil UUID or already used in the form
	 */
	private static function importedCorrelationId(mixed $correlationId, array &$seen): ?string {
		if (!JumpHelper::isCorrelationId($correlationId) || $correlationId === '00000000-0000-0000-0000-000000000000' || isset($seen[$correlationId])) {
			return null;
		}
		$seen[$correlationId] = true;
		return $correlationId;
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
