<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
use OCA\Forms\Constants;
use OCA\Forms\Db\AnswerMapper;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Option;
use OCA\Forms\Db\OptionMapper;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Exception\InvalidFormFileException;
use OCA\Forms\Helper\JumpHelper;
use OCA\Forms\Model\FormUpdate;
use OCA\Forms\ResponseDefinitions;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Http;
use OCP\IDBConnection;
use OCP\Security\Bruteforce\MaxDelayReached;

/**
 * Updates a form, with its questions and options, to the state in a form file. Elements are matched by their correlation ID.
 *
 * @psalm-import-type FormsFormUpdate from ResponseDefinitions
 * @psalm-import-type FormsFormUpdateElement from ResponseDefinitions
 * @psalm-import-type FormsMedia from ResponseDefinitions
 */
class FormUpdateService {
	use TTransactional;

	/** Changed settings that are written to the audit log */
	private const RESPONSE_SETTINGS = ['isAnonymous', 'submitMultiple', 'allowEditSubmissions', 'maxSubmissions'];

	/** @var array<string, null|false|'image'|'video'|'audio'> the detected types by address, false if an address was not looked up */
	private array $mediaTypes = [];

	public function __construct(
		private readonly FormFileService $formFileService,
		private readonly FormsService $formsService,
		private readonly QuestionService $questionService,
		private readonly MediaService $mediaService,
		private readonly FormColorService $formColorService,
		private readonly ConfigService $configService,
		private readonly FormMapper $formMapper,
		private readonly QuestionMapper $questionMapper,
		private readonly OptionMapper $optionMapper,
		private readonly AnswerMapper $answerMapper,
		private readonly SubmissionMapper $submissionMapper,
		private readonly AuditLogger $auditLogger,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * What an update would change, without changing anything
	 *
	 * @param string $content the content of the form file
	 * @return FormsFormUpdate
	 * @throws InvalidFormFileException
	 */
	public function preview(Form $form, string $content): array {
		return $this->plan($form, $content, $this->formFileService->readForUpdate($content))->summary;
	}

	/**
	 * Update a form. Either everything is changed or nothing.
	 *
	 * @param Form $form the form, with the lock of the current user set
	 * @param string $content the content of the form file
	 * @param ?string $fingerprint the fingerprint of the preview the user has seen
	 * @param bool $confirmRemovals whether the user has confirmed the removals in the preview
	 * @return array{status: Http::STATUS_OK|Http::STATUS_CONFLICT|Http::STATUS_PRECONDITION_FAILED, update: FormsFormUpdate} the changes with OK, or a new preview with CONFLICT for an outdated or missing fingerprint and PRECONDITION_FAILED for a missing confirmation
	 * @throws InvalidFormFileException
	 */
	public function apply(Form $form, string $content, ?string $fingerprint, bool $confirmRemovals): array {
		$file = $this->formFileService->readForUpdate($content);
		$getStatus = static fn (FormUpdate $update): int => match (true) {
			$update->summary['fingerprint'] !== $fingerprint => Http::STATUS_CONFLICT,
			$update->summary['needsConfirmation'] && !$confirmRemovals => Http::STATUS_PRECONDITION_FAILED,
			default => Http::STATUS_OK,
		};

		$update = $this->plan($form, $content, $file);
		$status = $getStatus($update);
		if ($status !== Http::STATUS_OK) {
			return ['status' => $status, 'update' => $update->summary];
		}

		[$status, $update] = $this->atomic(function () use ($form, $content, $file, $getStatus): array {
			$this->formMapper->writeLock($form);
			$update = $this->plan($this->formMapper->findById($form->getId()), $content, $file);
			$status = $getStatus($update);
			if ($status === Http::STATUS_OK) {
				$this->store($update);
			}
			return [$status, $update];
		}, $this->db);

		if ($status === Http::STATUS_OK) {
			$this->finish($update);
		}
		return ['status' => $status, 'update' => $update->summary];
	}

	/**
	 * Write the changes to the database
	 */
	private function store(FormUpdate $update): void {
		foreach ($update->removedOptions as $option) {
			$this->optionMapper->delete($option);
		}
		foreach ($update->removedQuestions as $question) {
			$this->questionService->markAsDeleted($question);
		}
		foreach ($update->questions as $index => $question) {
			if ($question->getId() === null) {
				$this->questionMapper->insert($question);
			} else {
				$this->questionMapper->update($question);
			}
			foreach ($update->options[$index] as $option) {
				if ($option->getId() === null) {
					$option->setQuestionId($question->getId());
					$this->optionMapper->insert($option);
				} else {
					$this->optionMapper->update($option);
				}
			}
		}
		$this->formMapper->update($update->form);
	}

	/**
	 * What follows a stored update: deleting uploaded files, renaming the upload folder and the audit log
	 */
	private function finish(FormUpdate $update): void {
		$form = $update->form;
		foreach ($update->removedQuestions as $question) {
			$this->questionService->queueFolderDeletion($form, $question);
		}
		if (in_array('title', $update->summary['settings'], true)) {
			$this->formsService->syncFormUploadFolderName($form);
		}
		$changedKeys = array_values(array_intersect(self::RESPONSE_SETTINGS, $update->summary['settings']));
		if ($changedKeys !== []) {
			$this->auditLogger->log(Operation::FormSettingsUpdated, 'Response settings of form %s were changed', [
				'formId' => $form->getId(),
				'changedKeys' => $changedKeys,
			]);
		}
	}

	/**
	 * Compare the form with the file and prepare the changes, without writing them
	 *
	 * @param Form $form the form as stored, it is not changed
	 * @param array{form: array<string, mixed>, droppedKeys: list<string>} $file the result of {@see FormFileService::readForUpdate()}
	 * @throws InvalidFormFileException
	 */
	private function plan(Form $form, string $content, array $file): FormUpdate {
		$stored = $this->questionMapper->findByForm($form->getId(), true);
		$storedOptions = $this->optionMapper->findByQuestions(array_map(static fn (Question $question): int => $question->getId(), $stored));
		$state = [
			array_column(array_map(static fn (Question $question): array => $question->read(), $stored), null, 'id'),
			array_column(array_map(static fn (Option $option): array => $option->read(), $storedOptions), null, 'id'),
		];
		array_walk($state, static fn (array &$elements): bool => ksort($elements));
		$active = array_values(array_filter($stored, static fn (Question $question): bool => $question->getOrder() !== 0));
		$skipped = array_fill_keys($file['droppedKeys'], true);

		$matched = $this->matchQuestions($file['form']['questions'], $stored, $storedOptions);
		$this->checkSections($active, $file['form']['questions']);

		$storedOptionsById = [];
		foreach ($storedOptions as $option) {
			$storedOptionsById[(int)$option->getQuestionId()][(string)$option->getCorrelationId()] = $option;
		}
		$questions = $options = $removedOptions = $optionElements = [];
		foreach ($file['form']['questions'] as $index => $data) {
			$question = $matched[$index] ?? $this->createQuestion($form, $data);
			$this->setQuestionData($question, $data, $skipped);
			$previous = $question->getId() === null ? [] : $storedOptionsById[$question->getId()] ?? [];
			$previousOrder = self::getOrderByType(array_values($previous));
			$options[$index] = [];
			$changes = [];
			foreach ($data['options'] as $optionData) {
				$option = $previous[$optionData['correlationId']] ?? null;
				unset($previous[$optionData['correlationId']]);
				$isNew = $option === null;
				if ($option === null) {
					$option = new Option();
					$option->setCorrelationId($optionData['correlationId'] === '' ? null : $optionData['correlationId']);
					$option->assignCorrelationId();
					$option->setOptionType($optionData['optionType']);
				}
				$changed = $this->setOptionData($option, $optionData, $skipped);
				$options[$index][] = $option;
				$changes[(string)$option->getCorrelationId()] = $isNew ? ['added'] : ($changed ? ['changed'] : []);
			}
			if ($question->getType() !== Constants::ANSWER_TYPE_DATEPOLL) {
				foreach (self::findMoved($previousOrder, self::getOrderByType($options[$index])) as $correlationId) {
					$changes[$correlationId][] = 'moved';
				}
			}
			array_push($removedOptions, ...array_values($previous));
			$questions[$index] = $question;
			$optionElements[$index] = [$changes, array_values($previous)];
		}

		$optionCorrelationIds = array_map(static fn (array $list): array => array_map(static fn (Option $option): string => (string)$option->getCorrelationId(), $list), $options);
		$removedJumps = array_map(static fn (Question $question): string => (string)$question->getText(), JumpHelper::removeInvalidJumpsOfCopies($questions, $optionCorrelationIds));

		$keptIds = array_filter(array_map(static fn (Question $question) => $question->getId(), $questions));
		$removedQuestions = array_values(array_filter($active, static fn (Question $question): bool => !in_array($question->getId(), $keptIds, true)));
		$answerCounts = $this->answerMapper->countSubmissionsByQuestions(array_values(array_unique([
			...array_map(static fn (Question $question): int => $question->getId(), $removedQuestions),
			...array_map(static fn (Option $option): int => (int)$option->getQuestionId(), $removedOptions),
		])));

		$previousForm = $form;
		$form = clone $form;
		$this->setFormData($form, $file['form'], $skipped);
		$recipientId = $form->getConfirmationEmailQuestionId();
		if ($recipientId !== null && array_filter($questions, static fn (Question $question): bool => $question->getId() === $recipientId && $question->isEmailType()) === []) {
			$form->setConfirmationEmailQuestionId(null);
		}

		$elements = $this->describe($state[0], $active, $questions, $options, $optionElements, $removedQuestions, $answerCounts);
		$isRemoved = static fn (array $element): bool => in_array('removed', $element['actions'], true);
		$removedElements = array_filter($elements, $isRemoved);
		$settings = $this->getChangedSettings($previousForm, $form);
		$canSeeCounts = in_array(Constants::PERMISSION_RESULTS, $this->formsService->getPermissions($form), true);
		$droppedKeys = array_keys($skipped);
		ksort($answerCounts);

		return new FormUpdate($form, $questions, $options, $removedQuestions, $removedOptions, [
			'fingerprint' => hash('sha256', json_encode([
				$content,
				$this->getSettings($previousForm),
				$this->getSettings($form),
				$previousForm->getConfirmationEmailQuestionId(),
				$previousForm->getState(),
				$previousForm->getFileId(),
				$state,
				array_keys($answerCounts),
				$droppedKeys,
			], JSON_THROW_ON_ERROR)),
			'needsConfirmation' => count($removedQuestions) > 1 || array_filter($removedElements, static fn (array $element): bool => $element['hasAnswers'] ?? false) !== [],
			'elements' => $canSeeCounts ? $elements : array_map(static fn (array $element): array => array_diff_key($element, ['answerCount' => true]), $elements),
			'settings' => $settings,
			'warnings' => $this->getWarnings($previousForm, $form, $settings, $removedQuestions !== []),
			'removedJumps' => $removedJumps,
			'droppedKeys' => $droppedKeys,
		]);
	}

	/**
	 * Find the stored question of each question in the file, and check that the stored elements can become what the file says
	 *
	 * @param list<array<string, mixed>> $fileQuestions
	 * @param Question[] $stored all questions of the form, also the deleted ones
	 * @param Option[] $storedOptions the options of these questions
	 * @return array<int, Question> the stored questions by position in the file, without the new ones
	 * @throws InvalidFormFileException
	 */
	private function matchQuestions(array $fileQuestions, array $stored, array $storedOptions): array {
		$questionsByCorrelationId = [];
		foreach ($stored as $question) {
			$questionsByCorrelationId[(string)$question->getCorrelationId()] = $question;
		}
		$optionsByCorrelationId = [];
		$hasOptions = [];
		foreach ($storedOptions as $option) {
			$optionsByCorrelationId[(string)$option->getCorrelationId()] = $option;
			$hasOptions[(int)$option->getQuestionId()] = true;
		}

		$matched = [];
		$matchedIds = [];
		foreach ($fileQuestions as $index => $data) {
			$path = ['form', 'questions', $index];
			if ($data['correlationId'] !== '' && isset($optionsByCorrelationId[$data['correlationId']])) {
				throw $this->formFileService->invalid([...$path, 'correlationId'], 'The correlation ID belongs to an option of the form');
			}
			$question = $data['correlationId'] === '' ? null : $questionsByCorrelationId[$data['correlationId']] ?? null;
			if ($question === null) {
				if ($data['type'] === Constants::ANSWER_TYPE_DATETIME) {
					throw $this->formFileService->invalid([...$path, 'type'], 'New questions of this type are not possible');
				}
				continue;
			}
			if ($question->getType() !== $data['type']) {
				throw $this->formFileService->invalid([...$path, 'type'], 'The type of a question cannot be changed, it is ' . $question->getType());
			}
			$changedFixedSetting = QuestionService::getChangedFixedSetting(
				$question->getType(),
				self::getExtraSettings($question),
				$data['extraSettings'],
				static fn (): bool => isset($hasOptions[$question->getId()]),
			);
			if ($changedFixedSetting !== null) {
				throw $this->formFileService->invalid([...$path, 'extraSettings', $changedFixedSetting], 'This setting cannot be changed');
			}
			$matched[$index] = $question;
			$matchedIds[$question->getId()] = $index;
		}

		foreach ($fileQuestions as $index => $data) {
			foreach ($data['options'] as $optionData) {
				if ($optionData['correlationId'] === '') {
					continue;
				}
				$path = ['form', 'questions', $index, 'options'];
				$option = $optionsByCorrelationId[$optionData['correlationId']] ?? null;
				if (isset($questionsByCorrelationId[$optionData['correlationId']])
					|| ($option !== null && !isset($matchedIds[(int)$option->getQuestionId()]))) {
					throw $this->formFileService->invalid($path, 'The correlation ID of "' . $optionData['text'] . '" belongs to another element of the form');
				}
				if ($option !== null && $matchedIds[(int)$option->getQuestionId()] === $index
					&& ($option->getOptionType() ?? $optionData['optionType']) !== $optionData['optionType']) {
					throw $this->formFileService->invalid($path, 'The type of the option "' . $optionData['text'] . '" cannot be changed');
				}
			}
		}
		return $matched;
	}

	/**
	 * @param list<Question> $active the questions of the form in their order
	 * @param list<array<string, mixed>> $fileQuestions
	 * @throws InvalidFormFileException if more questions than now would be before the first section
	 */
	private function checkSections(array $active, array $fileQuestions): void {
		$before = FormsService::countQuestionsOutsideSections(array_map(static fn (Question $question): string => $question->getType(), $active));
		if (FormsService::countQuestionsOutsideSections(array_column($fileQuestions, 'type')) > $before) {
			throw $this->formFileService->invalid(['form', 'questions'], 'Every question must be in a section');
		}
	}

	/**
	 * @param array<string, mixed> $data the question in the file
	 */
	private function createQuestion(Form $form, array $data): Question {
		$question = new Question();
		$question->setCorrelationId($data['correlationId'] === '' ? null : $data['correlationId']);
		$question->assignCorrelationId();
		$question->setFormId($form->getId());
		$question->setType($data['type']);
		return $question;
	}

	/**
	 * @param array<string, mixed> $data the question in the file
	 * @param array<string, true> $skipped extended by the keys left out
	 */
	private function setQuestionData(Question $question, array $data, array &$skipped): void {
		$question->setOrder($data['order']);
		foreach (['text', 'name', 'description'] as $key) {
			if ($data[$key] !== (string)$question->{'get' . ucfirst($key)}()) {
				$question->{'set' . ucfirst($key)}($data[$key]);
			}
		}
		if ($data['isRequired'] !== (bool)$question->getIsRequired()) {
			$question->setIsRequired($data['isRequired']);
		}

		$extraSettings = $data['extraSettings'];
		$stored = self::getExtraSettings($question);
		$media = $this->getMedia($extraSettings['media'] ?? null, $stored['media'] ?? null, 'form.questions.extraSettings.media', $skipped);
		unset($extraSettings['media']);
		if ($media !== null) {
			$extraSettings['media'] = $media;
		}
		if ($question->getId() === null || !self::isSame($stored, $extraSettings)) {
			$question->setExtraSettings($extraSettings);
		}
	}

	/**
	 * @param array<string, mixed> $data the option in the file
	 * @param array<string, true> $skipped extended by the keys left out
	 * @return bool whether the text, name or media changed
	 */
	private function setOptionData(Option $option, array $data, array &$skipped): bool {
		$option->setOrder($data['order']);
		$changed = false;
		if ($data['text'] !== (string)$option->getText()) {
			$option->setText($data['text']);
			$changed = true;
		}
		if ($data['name'] !== (string)$option->getName()) {
			$option->setName($data['name']);
			$changed = true;
		}
		$media = $this->getMedia($data['media'] ?? null, $option->getMedia(), 'form.questions.options.media', $skipped);
		if (!self::isSame($option->getMedia(), $media)) {
			$option->setMedia($media);
			$changed = true;
		}
		return $changed;
	}

	/**
	 * Apply the settings of the form in the file, and report what cannot be applied
	 *
	 * @param array<string, mixed> $data the form in the file
	 * @param array<string, true> $skipped extended by the keys left out
	 */
	private function setFormData(Form $form, array $data, array &$skipped): void {
		$previousTitle = $form->getTitle();
		$form->setTitle($data['title']);
		$form->setDescription($data['description']);
		foreach (['isAnonymous', 'submitMultiple', 'allowEditSubmissions', 'showExpiration', 'shuffleQuestions', 'showProgressBar'] as $key) {
			$form->{'set' . ucfirst($key)}($data[$key] ?? false);
		}
		if (($data['submissionMessage'] ?? '') !== (string)$form->getSubmissionMessage()) {
			$form->setSubmissionMessage($data['submissionMessage'] ?? null);
		}
		$form->setMaxSubmissions($data['maxSubmissions'] ?? null);

		$allowComments = $data['allowComments'] ?? false;
		if ($allowComments && !$form->getAllowComments() && !$this->configService->getAllowComments()) {
			$skipped['form.allowComments'] = true;
		} else {
			$form->setAllowComments($allowComments);
		}

		$headerImage = $data['headerImage'] ?? null;
		$headerImageChanged = !self::isSame($form->getHeaderImage(), $headerImage);
		if ($headerImageChanged && !$this->isHeaderImageValid($headerImage, $form->getHeaderImage())) {
			$skipped['form.headerImage'] = true;
			$headerImageChanged = false;
		}
		if ($headerImageChanged) {
			$form->setHeaderImage($headerImage);
		}

		$color = $data['color'] ?? null;
		if ($form->getHeaderImage() !== null) {
			if ($headerImageChanged) {
				$this->formColorService->updateColor($form);
			}
		} elseif ($color !== null) {
			$form->setColor($color);
		} elseif ($form->getColor() !== null || $headerImageChanged || $form->getTitle() !== $previousTitle) {
			$this->formColorService->updateColor($form);
		}
	}

	/**
	 * @param ?array<string, mixed> $stored the header image of the form
	 */
	private function isHeaderImageValid(mixed $headerImage, ?array $stored): bool {
		try {
			return $this->mediaService->isHeaderImageValid($headerImage, $stored);
		} catch (MaxDelayReached) {
			return false;
		}
	}

	/**
	 * The media to store with its type: unchanged media is not looked up again, new media that cannot be shown here although
	 * the file says what it shows, or that cannot be looked up now, is left out
	 *
	 * @param ?FormsMedia $media the media in the file
	 * @param ?FormsMedia $stored the media stored so far
	 * @param string $key the key to report if the media is left out
	 * @param array<string, true> $skipped
	 * @return ?FormsMedia the media in the file, or the stored one if that is left out
	 */
	private function getMedia(?array $media, ?array $stored, string $key, array &$skipped): ?array {
		$url = $media['url'] ?? '';
		if ($media === null || $url === '') {
			return $media === null ? null : ['type' => null] + $media;
		}
		if ($url === ($stored['url'] ?? null)) {
			return ['type' => $stored['type'] ?? null] + $media;
		}
		if (!array_key_exists($url, $this->mediaTypes)) {
			try {
				$this->mediaTypes[$url] = $this->mediaService->detectType($url);
			} catch (MaxDelayReached) {
				$this->mediaTypes[$url] = false;
			}
		}
		$type = $this->mediaTypes[$url];
		if ($type === false || ($type === null && isset($media['type']))) {
			$skipped[$key] = true;
			return $stored;
		}
		return ['type' => $type] + $media;
	}

	/**
	 * The questions and options the update changes: the ones in the file in their order, each question followed by its
	 * options, then the removed questions
	 *
	 * @param array<int, array<string, mixed>> $before the questions as stored, by their id
	 * @param list<Question> $active the questions of the form in their order
	 * @param list<Question> $questions the questions after the update
	 * @param list<list<Option>> $options the options after the update, by position of their question
	 * @param list<array{array<string, list<'added'|'changed'|'moved'|'removed'|'restored'>>, list<Option>}> $optionChanges the actions by correlation ID and the removed options, by position of their question
	 * @param list<Question> $removedQuestions
	 * @param array<int, int> $answerCounts the number of responses with an answer by question, without the questions that have none
	 * @return list<FormsFormUpdateElement>
	 */
	private function describe(array $before, array $active, array $questions, array $options, array $optionChanges, array $removedQuestions, array $answerCounts): array {
		$getId = static fn (Question $question): string => (string)$question->getCorrelationId();
		$moved = self::findMoved(array_map($getId, $active), array_map($getId, $questions));
		$describeAnswers = static fn (int $questionId): array => [
			'hasAnswers' => isset($answerCounts[$questionId]),
			'answerCount' => $answerCounts[$questionId] ?? 0,
		];

		$elements = [];
		foreach ($questions as $index => $question) {
			if ($question->getId() === null) {
				$elements[] = self::describeQuestion($question, ['added']);
				continue;
			}
			$actions = [];
			if ($before[$question->getId()]['order'] === 0) {
				$actions[] = 'restored';
			}
			$keys = array_flip(['text', 'name', 'description', 'isRequired', 'extraSettings']);
			if (!self::isSame(array_intersect_key($before[$question->getId()], $keys), array_intersect_key($question->read(), $keys))) {
				$actions[] = 'changed';
			}
			if (in_array($question->getCorrelationId(), $moved, true)) {
				$actions[] = 'moved';
			}
			if ($actions !== []) {
				$elements[] = self::describeQuestion($question, $actions);
			}
			[$changes, $removedOptions] = $optionChanges[$index];
			foreach ($options[$index] as $option) {
				$actions = $changes[(string)$option->getCorrelationId()];
				if ($actions !== []) {
					$elements[] = self::describeOption($question, $option, $actions);
				}
			}
			foreach ($removedOptions as $option) {
				$elements[] = self::describeOption($question, $option, ['removed']) + $describeAnswers($question->getId());
			}
		}
		foreach ($removedQuestions as $question) {
			$elements[] = self::describeQuestion($question, ['removed']) + $describeAnswers($question->getId());
		}
		return $elements;
	}

	/**
	 * @param list<'added'|'changed'|'moved'|'removed'|'restored'> $actions
	 * @return FormsFormUpdateElement
	 */
	private static function describeQuestion(Question $question, array $actions): array {
		return [
			'actions' => $actions,
			'element' => 'question',
			'id' => $question->getId(),
			'correlationId' => (string)$question->getCorrelationId(),
			'questionCorrelationId' => null,
			'questionType' => $question->getType(),
			'optionType' => null,
			'text' => (string)$question->getText(),
		];
	}

	/**
	 * @param list<'added'|'changed'|'moved'|'removed'|'restored'> $actions
	 * @return FormsFormUpdateElement
	 */
	private static function describeOption(Question $question, Option $option, array $actions): array {
		return [
			'actions' => $actions,
			'element' => 'option',
			'id' => $option->getId(),
			'correlationId' => (string)$option->getCorrelationId(),
			'questionCorrelationId' => (string)$question->getCorrelationId(),
			'questionType' => $question->getType(),
			'optionType' => $option->getOptionType() ?? Constants::OPTION_TYPE_CHOICE,
			'text' => (string)$option->getText(),
		];
	}

	/**
	 * @return list<string> the names of the settings that differ
	 */
	private function getChangedSettings(Form $before, Form $after): array {
		$settings = $this->getSettings($after);
		$previous = $this->getSettings($before);
		return array_values(array_filter(array_keys($settings), static fn (string $key): bool => !self::isSame($settings[$key], $previous[$key])));
	}

	/**
	 * @return array<string, mixed> the settings an update can change
	 */
	private function getSettings(Form $form): array {
		$settings = array_intersect_key($form->read(), array_flip(FormFileService::FORM_KEYS));
		foreach (['title', 'description', 'submissionMessage'] as $key) {
			$settings[$key] = (string)$settings[$key];
		}
		return $settings;
	}

	/**
	 * @param list<string> $settings the names of the changed settings
	 * @param bool $questionsRemoved whether the update removes questions
	 * @return list<'anonymousDisabled'|'anonymousEnabled'|'confirmationRecipientRemoved'|'linkedFileColumnsRemoved'|'maxSubmissionsReached'>
	 */
	private function getWarnings(Form $before, Form $after, array $settings, bool $questionsRemoved): array {
		$warnings = [];
		if (in_array('isAnonymous', $settings, true)) {
			$warnings[] = $after->getIsAnonymous() ? 'anonymousEnabled' : 'anonymousDisabled';
		}
		if (in_array('maxSubmissions', $settings, true) && $after->getMaxSubmissions() !== null) {
			$count = $this->submissionMapper->countSubmissions($after->getId());
			if ($this->formsService->hasReachedMaxSubmissions($after, $count) && !$this->formsService->hasReachedMaxSubmissions($before, $count)) {
				$warnings[] = 'maxSubmissionsReached';
			}
		}
		if ($after->getConfirmationEmailQuestionId() !== $before->getConfirmationEmailQuestionId()) {
			$warnings[] = 'confirmationRecipientRemoved';
		}
		if ($after->getFileId() !== null && $questionsRemoved) {
			$warnings[] = 'linkedFileColumnsRemoved';
		}
		return $warnings;
	}

	/**
	 * The extra settings of a question, with the subtype of a grid that has none
	 *
	 * @return array<string, mixed>
	 */
	private static function getExtraSettings(Question $question): array {
		return $question->getExtraSettings()
			+ ($question->getType() === Constants::ANSWER_TYPE_GRID ? ['questionType' => Constants::ANSWER_GRID_TYPE_RADIO] : []);
	}

	/**
	 * Whether two values are the same, regardless of the order of keys and of keys without a value
	 */
	private static function isSame(mixed $left, mixed $right): bool {
		return json_encode(self::normalize($left)) === json_encode(self::normalize($right));
	}

	private static function normalize(mixed $value): mixed {
		if (!is_array($value)) {
			return $value;
		}
		$value = array_map(self::normalize(...), $value);
		if (!array_is_list($value)) {
			$value = array_filter($value, static fn (mixed $item): bool => $item !== null && $item !== false);
			ksort($value);
		}
		return $value === [] ? null : $value;
	}

	/**
	 * @param list<Option> $options
	 * @return list<string> the correlation IDs of the options in their order, grouped by option type, as each type has an order of its own
	 */
	private static function getOrderByType(array $options): array {
		usort($options, static fn (Option $left, Option $right): int => (string)$left->getOptionType() <=> (string)$right->getOptionType());
		return array_map(static fn (Option $option): string => (string)$option->getCorrelationId(), $options);
	}

	/**
	 * The fewest elements that have to move to get from one order to the other, ignoring added and removed ones
	 *
	 * @param list<string> $before
	 * @param list<string> $after
	 * @return list<string> in the order after
	 */
	private static function findMoved(array $before, array $after): array {
		$positions = array_flip($before);
		$common = array_values(array_filter($after, static fn (string $id): bool => isset($positions[$id])));
		$tails = [];
		$previous = [];
		foreach ($common as $id) {
			$low = 0;
			$high = count($tails);
			while ($low < $high) {
				$middle = intdiv($low + $high, 2);
				if ($positions[$tails[$middle]] < $positions[$id]) {
					$low = $middle + 1;
				} else {
					$high = $middle;
				}
			}
			$previous[$id] = $low === 0 ? null : $tails[$low - 1];
			$tails[$low] = $id;
		}
		$unmoved = [];
		for ($id = $tails === [] ? null : $tails[count($tails) - 1]; $id !== null; $id = $previous[$id]) {
			$unmoved[$id] = true;
		}
		return array_values(array_filter($common, static fn (string $id): bool => !isset($unmoved[$id])));
	}
}
