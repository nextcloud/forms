<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\AppInfo\Application;
use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormLabelMapper;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Label;
use OCA\Forms\Db\LabelMapper;
use OCA\Forms\Db\Question;
use OCA\Forms\Exception\InvalidFormFileException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Helper\JumpHelper;
use OCA\Forms\Helper\TechnicalNameHelper;
use OCA\Forms\Vendor\Opis\JsonSchema\Errors\ErrorFormatter;
use OCA\Forms\Vendor\Opis\JsonSchema\Validator;
use OCP\App\IAppManager;
use OCP\DB\Exception;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * Writes a form to a form file and creates a form from one. The format is described by `schema/form-1.json`.
 *
 * @psalm-import-type FormsHeaderImage from \OCA\Forms\ResponseDefinitions
 */
class FormFileService {
	public const FILE_EXTENSION = '.form.json';
	private const FORMAT_MAJOR = 1;
	private const FORMAT_MINOR = 0;
	/** Most unknown keys named in the result of an import */
	private const MAX_REPORTED_KEYS = 100;
	private const NIL_UUID = '00000000-0000-0000-0000-000000000000';
	private const SCHEMA_FILE = __DIR__ . '/../../schema/form-1.json';

	/** Settings that are always in a form file */
	public const FORM_KEYS = [
		'title',
		'description',
		'isAnonymous',
		'submitMultiple',
		'allowEditSubmissions',
		'showExpiration',
		'submissionMessage',
		'maxSubmissions',
		'allowComments',
		'shuffleQuestions',
		'showProgressBar',
		'headerImage',
		'color',
	];
	private const CONFIRMATION_MAIL_KEYS = ['confirmationEmailEnabled', 'confirmationEmailSubject', 'confirmationEmailBody'];
	private const DATES_AND_ACCESS_KEYS = ['opens', 'expires', 'access'];
	private const QUESTION_KEYS = ['correlationId', 'type', 'isRequired', 'text', 'name', 'description'];
	private const OPTION_KEYS = ['correlationId', 'text', 'name', 'optionType', 'media'];

	private ?\stdClass $schema = null;
	private ?Validator $validator = null;

	public function __construct(
		private readonly FormSerializer $formSerializer,
		private readonly FormMapper $formMapper,
		private readonly FormLabelMapper $formLabelMapper,
		private readonly LabelMapper $labelMapper,
		private readonly LabelService $labelService,
		private readonly FormsService $formsService,
		private readonly ConfigService $configService,
		private readonly FilePathHelper $filePathHelper,
		private readonly AuditLogger $auditLogger,
		private readonly IAppManager $appManager,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * The name of the form file of a form, at most 250 bytes long
	 *
	 * @param string $suffix what to append to the title
	 */
	public function getFileName(Form $form, string $suffix = ''): string {
		$title = trim((string)$form->getTitle());
		if ($title === '') {
			$title = $this->l10n->t('New form');
		}
		return $this->filePathHelper->normalizeDownloadName(mb_strcut($title, 0, 250 - strlen($suffix . self::FILE_EXTENSION)) . $suffix . self::FILE_EXTENSION);
	}

	/**
	 * Write a form to a form file
	 *
	 * @param string $userId the user whose labels on the form are included
	 * @param bool $confirmationMail whether to include the confirmation mail
	 * @param bool $datesAndAccess whether to include the opening and expiration date and the access of all users
	 * @param bool $labels whether to include the names of the labels
	 * @return string the content of the file
	 */
	public function export(Form $form, string $userId, bool $confirmationMail = false, bool $datesAndAccess = false, bool $labels = false): string {
		$formData = $this->formSerializer->serialize($form);

		$fileForm = self::pick($formData, self::FORM_KEYS);
		$parts = [];
		if ($confirmationMail) {
			$parts[] = self::pick($formData, self::CONFIRMATION_MAIL_KEYS) + [
				'confirmationEmailQuestion' => array_column($formData['questions'], 'correlationId', 'id')[$formData['confirmationEmailQuestionId']] ?? null,
			];
		}
		if ($datesAndAccess) {
			$parts[] = self::pick($formData, self::DATES_AND_ACCESS_KEYS);
		}
		if ($labels) {
			$parts[] = ['labels' => $this->getLabelNames($form, $userId)];
		}
		$fileForm = array_merge($fileForm, ...array_filter($parts, self::hasContent(...)));
		$fileForm['questions'] = array_map(static function (array $question): array {
			$optionTypes = Constants::OPTION_TYPES_PER_ANSWER_TYPE[$question['type']] ?? [];
			return self::pick($question, self::QUESTION_KEYS) + [
				'extraSettings' => (object)$question['extraSettings'],
				'options' => $optionTypes === [] ? [] : array_map(
					static fn (array $option): array => self::pick(['optionType' => $option['optionType'] ?? $optionTypes[0]] + $option, self::OPTION_KEYS),
					$question['options'],
				),
			];
		}, $formData['questions']);

		$content = json_encode([
			'$schema' => $this->getSchema()->{'$id'},
			'formatVersion' => self::FORMAT_MAJOR . '.' . self::FORMAT_MINOR,
			'appVersion' => $this->appManager->getAppVersion(Application::APP_ID),
			'form' => $fileForm,
		], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		return (string)preg_replace_callback('/[\x{7f}-\x{9f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', static fn (array $matches): string => sprintf('\u%04x', mb_ord($matches[0])), $content);
	}

	/**
	 * Create a form from a form file. An optional part is only applied if it is in the file and chosen here.
	 *
	 * @param string $content the content of the file
	 * @param string $userId the owner of the new form
	 * @param bool $confirmationMail whether to apply the confirmation mail
	 * @param bool $datesAndAccess whether to apply the opening and expiration date and the access of all users
	 * @param bool $labels whether to give the form the labels, creating the ones the user does not have
	 * @return array{form: Form, labels: list<int>, droppedKeys: list<string>, skippedLabels: list<string>} the form, the ids of the labels it got, what this server does not know or allow, and the labels over a limit or with an invalid name
	 * @throws InvalidFormFileException
	 */
	public function import(string $content, string $userId, bool $confirmationMail = false, bool $datesAndAccess = false, bool $labels = false): array {
		$droppedKeys = [];
		$fileForm = $this->parse($content, $droppedKeys);

		$formData = $this->toFormData($fileForm, $confirmationMail, $datesAndAccess, $droppedKeys);
		$formData['title'] = $this->getFreeTitle($formData['title'], $userId);

		$imported = $this->formSerializer->deserialize($formData, $userId);
		foreach ($imported->ignored as $key) {
			$droppedKeys[] = 'form.' . $key;
		}
		$this->auditLogger->log(Operation::FormCreated, 'Form %s of "%s" was created from a form file', [
			'formId' => $imported->form->getId(),
			'ownerId' => $userId,
		]);
		if ($formData['access']['permitAllUsers'] || $formData['access']['showToAllUsers']) {
			$this->auditLogger->log(Operation::FormAccessUpdated, 'Access to form %s was changed', [
				'formId' => $imported->form->getId(),
				'permitAllUsers' => $formData['access']['permitAllUsers'],
				'showToAllUsers' => $formData['access']['showToAllUsers'],
			]);
		}

		return [
			'form' => $imported->form,
			'droppedKeys' => $droppedKeys,
		] + $this->attachLabels($imported->form, $userId, $labels ? $fileForm['labels'] ?? [] : []);
	}

	/**
	 * What a form file shows before a form is created from it. The header image is not checked.
	 *
	 * @param string $content the content of the file
	 * @return array{title: string, color: ?string, headerImage: ?FormsHeaderImage, parts: list<'confirmationMail'|'datesAndAccess'|'labels'>} with the optional parts that have content in the file
	 * @throws InvalidFormFileException
	 */
	public function getSummary(string $content): array {
		$droppedKeys = [];
		$fileForm = $this->parse($content, $droppedKeys);
		$parts = array_filter([
			'confirmationMail' => self::pick($fileForm, [...self::CONFIRMATION_MAIL_KEYS, 'confirmationEmailQuestion']),
			'datesAndAccess' => self::pick($fileForm, self::DATES_AND_ACCESS_KEYS),
			'labels' => self::pick($fileForm, ['labels']),
		], self::hasContent(...));
		return [
			'title' => $fileForm['title'],
			'color' => $fileForm['color'] ?? null,
			'headerImage' => isset($fileForm['headerImage']['url']) || isset($fileForm['headerImage']['library']) ? $fileForm['headerImage'] : null,
			'parts' => array_keys($parts),
		];
	}

	/**
	 * Read a form file to update a form with it. Unlike for an import, correlation IDs and technical names that are invalid,
	 * reserved or repeated are refused, and questions of the type `datetime` are accepted. The optional parts are left out.
	 *
	 * @param string $content the content of the file
	 * @return array{form: array<string, mixed>, droppedKeys: list<string>} the form in the structure of {@see FormSerializer::deserialize()}, with an empty `correlationId` or `name` where the file has none and with `allowComments` as in the file, and the keys this server does not know
	 * @throws InvalidFormFileException
	 */
	public function readForUpdate(string $content): array {
		$droppedKeys = $notAllowed = [];
		$fileForm = $this->parse($content, $droppedKeys, true);
		$this->checkIdentifiers($fileForm['questions']);

		$formData = $this->toFormData($fileForm, false, false, $notAllowed);
		$formData['allowComments'] = $fileForm['allowComments'] ?? false;
		$identifiers = ['correlationId' => '', 'name' => ''];
		foreach ($formData['questions'] as $index => $question) {
			$question['options'] = array_map(static fn (array $option): array => $option + $identifiers, $question['options']);
			$formData['questions'][$index] = $question + $identifiers;
		}
		return ['form' => $formData, 'droppedKeys' => $droppedKeys];
	}

	/**
	 * @param list<array<string, mixed>> $questions the questions in the file
	 * @throws InvalidFormFileException if a correlation ID or technical name is invalid, reserved or repeated
	 */
	private function checkIdentifiers(array $questions): void {
		$correlationIds = [];
		$checkCorrelationId = function (array $element, array $path) use (&$correlationIds): void {
			$correlationId = $element['correlationId'] ?? '';
			if ($correlationId === '') {
				return;
			}
			if (!JumpHelper::isCorrelationId($correlationId) || $correlationId === self::NIL_UUID) {
				throw $this->invalid([...$path, 'correlationId'], 'Invalid correlation ID');
			}
			if (isset($correlationIds[$correlationId])) {
				throw $this->invalid([...$path, 'correlationId'], 'Another question or option has the same correlation ID');
			}
			$correlationIds[$correlationId] = true;
		};
		$checkName = function (array $element, array $path, array &$names, array $reserved): void {
			$name = $element['name'] ?? '';
			if ($name === '') {
				return;
			}
			if (!TechnicalNameHelper::isValid($name)) {
				throw $this->invalid([...$path, 'name'], TechnicalNameHelper::INVALID_MESSAGE);
			}
			if (in_array($name, $reserved, true)) {
				throw $this->invalid([...$path, 'name'], 'This technical name is reserved');
			}
			if (isset($names[$name])) {
				throw $this->invalid([...$path, 'name'], 'Another element has the same technical name');
			}
			$names[$name] = true;
		};

		$questionNames = [];
		foreach ($questions as $index => $question) {
			$path = ['form', 'questions', $index];
			$checkCorrelationId($question, $path);
			$checkName($question, $path, $questionNames, []);
			$optionNames = [];
			foreach ($question['options'] ?? [] as $optionIndex => $option) {
				$optionPath = [...$path, 'options', $optionIndex];
				$checkCorrelationId($option, $optionPath);
				if ($question['type'] === Constants::ANSWER_TYPE_DATEPOLL && ($option['name'] ?? '') !== '') {
					throw $this->invalid([...$optionPath, 'name'], 'Options of a date poll have no technical name');
				}
				$checkName($option, $optionPath, $optionNames, TechnicalNameHelper::RESERVED_OPTION_NAMES);
			}
		}
	}

	/**
	 * @param int|float $size the size of a form file in bytes
	 * @throws InvalidFormFileException
	 */
	public function checkSize(int|float $size): void {
		if ($size > Constants::MAX_FORM_FILE_SIZE) {
			throw new InvalidFormFileException($this->l10n->t('The file is larger than %s MB.', [(string)intdiv(Constants::MAX_FORM_FILE_SIZE, 1024 * 1024)]));
		}
	}

	/**
	 * @param list<string> $droppedKeys extended by the keys of a newer minor version and the time zones this server does not know
	 * @param bool $allowDatetime whether to accept questions of the deprecated type `datetime`
	 * @return array<string, mixed> the form in the file, in the structure of the schema
	 * @throws InvalidFormFileException
	 */
	private function parse(string $content, array &$droppedKeys, bool $allowDatetime = false): array {
		$this->checkSize(strlen($content));

		$file = preg_match('/(?<!\\\\)(?:\\\\\\\\)*+\\\\u0000/', $content) === 0 ? json_decode($content, false, 64) : null;
		$version = $file instanceof \stdClass ? ($file->formatVersion ?? null) : null;
		if (!is_string($version) || preg_match('/^([1-9]\d*)\.(\d+)$/D', $version, $matches) !== 1) {
			throw new InvalidFormFileException($this->l10n->t('This is not a form file.'));
		}
		if ((int)$matches[1] > self::FORMAT_MAJOR) {
			throw new InvalidFormFileException($this->l10n->t('The file was exported by a newer version of Forms.'));
		}
		$questions = ($file->form ?? null) instanceof \stdClass ? ($file->form->questions ?? null) : null;
		if (is_array($questions) && count($questions) > Constants::MAX_IMPORTED_QUESTIONS) {
			throw new InvalidFormFileException($this->l10n->t('The form has more than %s questions.', [(string)Constants::MAX_IMPORTED_QUESTIONS]));
		}
		$optionCounts = array_map(static fn (mixed $question): int => is_array($question->options ?? null) ? count($question->options) : 0, is_array($questions) ? $questions : []);
		if (array_sum($optionCounts) > Constants::MAX_IMPORTED_OPTIONS) {
			throw new InvalidFormFileException($this->l10n->t('The form has more than %s options.', [(string)Constants::MAX_IMPORTED_OPTIONS]));
		}

		$schema = $this->getSchema();
		$validator = $this->validator ??= new Validator();
		if ($allowDatetime) {
			$schema = self::readSchema();
			$schema->{'$defs'}->question->properties->type->enum[] = Constants::ANSWER_TYPE_DATETIME;
			$validator = new Validator();
		}
		if ((int)$matches[2] > self::FORMAT_MINOR) {
			$dropped = [];
			self::dropUnknownKeys($file, $schema, $schema, '', $dropped);
			$droppedKeys = array_map(strval(...), array_slice(array_keys($dropped), 0, self::MAX_REPORTED_KEYS));
		}

		$error = $validator->validate($file, $schema)->error();
		if ($error !== null) {
			while ($error->subErrors() !== []) {
				$error = $error->subErrors()[0];
			}
			throw $this->invalid($error->data()->fullPath(), (new ErrorFormatter())->formatErrorMessage($error));
		}

		try {
			$form = json_decode(json_encode($file->form, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new InvalidFormFileException($this->l10n->t('This is not a form file.'));
		}
		foreach ($form['questions'] as $index => $question) {
			$timeZone = $question['extraSettings']['timeZone'] ?? null;
			if ($question['type'] === Constants::ANSWER_TYPE_DATEPOLL && is_string($timeZone) && !FormsService::isDatePollTimeZone($timeZone)) {
				unset($question['extraSettings']['timeZone'], $form['questions'][$index]['extraSettings']['timeZone']);
				$droppedKeys[] = 'form.questions.extraSettings.timeZone';
			}
			$this->checkQuestion($question, $index);
		}
		$droppedKeys = array_values(array_unique($droppedKeys));
		return $form;
	}

	/**
	 * Checks what the schema cannot express
	 *
	 * @param array<string, mixed> $question
	 * @throws InvalidFormFileException
	 */
	private function checkQuestion(array $question, int $index): void {
		$type = $question['type'];
		$extraSettings = $question['extraSettings'] ?? [];
		$unknown = array_diff(array_keys($extraSettings), array_keys(FormsService::getAllowedExtraSettings($type)));
		if ($unknown !== []) {
			throw $this->invalid(['form', 'questions', $index, 'extraSettings'], 'Unknown settings for this question type: ' . implode(', ', $unknown));
		}
		if (!$this->formsService->areExtraSettingsValid($extraSettings, $type)) {
			throw $this->invalid(['form', 'questions', $index, 'extraSettings'], 'Invalid settings for this question type');
		}

		$optionTypes = Constants::OPTION_TYPES_PER_ANSWER_TYPE[$type] ?? [];
		$slots = [];
		foreach ($question['options'] ?? [] as $optionIndex => $option) {
			$path = ['form', 'questions', $index, 'options', $optionIndex];
			if (!in_array($option['optionType'] ?? Constants::OPTION_TYPE_CHOICE, $optionTypes, true)) {
				throw $this->invalid($path, 'Invalid option type for this question type');
			}
			if (isset($option['media']) && (!in_array($type, Constants::ANSWER_TYPES_OPTION_MEDIA, true) || !FormsService::isMediaValid($option['media']))) {
				throw $this->invalid([...$path, 'media'], 'Invalid media');
			}
			if ($type === Constants::ANSWER_TYPE_DATEPOLL) {
				if (!$this->formsService->isDatePollSlot($option['text'], ($extraSettings['allDay'] ?? false) === true)) {
					throw $this->invalid($path, 'Invalid date or time');
				}
				if (isset($slots[$option['text']])) {
					throw $this->invalid($path, 'This date and time is already an option');
				}
				$slots[$option['text']] = true;
			}
		}
	}

	/**
	 * The form in the structure of {@see FormSerializer::deserialize()}, with the values of a new form for everything
	 * that is not in the file, not chosen or not allowed on this server
	 *
	 * @param array<string, mixed> $fileForm
	 * @param list<string> $droppedKeys extended by the settings that are not allowed or not possible
	 * @return array<string, mixed>
	 */
	private function toFormData(array $fileForm, bool $confirmationMail, bool $datesAndAccess, array &$droppedKeys): array {
		$formData = self::pick($fileForm, self::FORM_KEYS);
		if (($formData['allowComments'] ?? false) && !$this->configService->getAllowComments()) {
			$formData['allowComments'] = false;
			$droppedKeys[] = 'form.allowComments';
		}

		$recipient = null;
		if ($confirmationMail && ($fileForm['confirmationEmailEnabled'] ?? false) && !$this->configService->getAllowConfirmationEmail()) {
			$droppedKeys[] = 'form.confirmationEmailEnabled';
		} elseif ($confirmationMail) {
			$formData += self::pick($fileForm, self::CONFIRMATION_MAIL_KEYS);
			$recipient = $fileForm['confirmationEmailQuestion'] ?? null;
		}
		if ($datesAndAccess) {
			$formData += self::pick($fileForm, self::DATES_AND_ACCESS_KEYS);
			if ((($formData['access']['permitAllUsers'] ?? false) && !$this->configService->getAllowPermitAll())
				|| (($formData['access']['showToAllUsers'] ?? false) && !$this->configService->getAllowShowToAll())) {
				unset($formData['access']);
				$droppedKeys[] = 'form.access';
			}
		}

		$formData['confirmationEmailQuestionId'] = null;
		$formData['questions'] = [];
		foreach ($fileForm['questions'] as $index => $question) {
			$question += ['isRequired' => false, 'description' => '', 'extraSettings' => [], 'options' => []];
			if ($question['type'] === Constants::ANSWER_TYPE_GRID) {
				$question['extraSettings'] += ['questionType' => Constants::ANSWER_GRID_TYPE_RADIO];
			}
			$question['id'] = $question['order'] = $index + 1;
			$question['options'] = $this->orderOptions($question['options'], $question['type']);
			$formData['questions'][] = $question;

			if ($recipient !== null && $formData['confirmationEmailQuestionId'] === null
				&& ($question['correlationId'] ?? null) === $recipient && Question::checkEmailType($question['type'], $question['extraSettings'])) {
				$formData['confirmationEmailQuestionId'] = $question['id'];
			}
		}
		if ($recipient !== null && $formData['confirmationEmailQuestionId'] === null) {
			$droppedKeys[] = 'form.confirmationEmailQuestion';
		}

		return $formData + [
			'description' => '',
			'isAnonymous' => false,
			'submitMultiple' => false,
			'allowEditSubmissions' => false,
			'showExpiration' => false,
			'access' => ['permitAllUsers' => false, 'showToAllUsers' => false],
			'opens' => 0,
			'expires' => 0,
		];
	}

	/**
	 * @param list<array<string, mixed>> $options
	 * @return list<array<string, mixed>> the options with their type and their order among the options of that type, the slots of a date poll from oldest to newest
	 */
	private function orderOptions(array $options, string $questionType): array {
		if ($questionType === Constants::ANSWER_TYPE_DATEPOLL) {
			usort($options, fn (array $left, array $right): int => $this->formsService->compareDatePollSlots($left['text'], 0, $right['text'], 0));
		}
		$orders = [];
		foreach ($options as $index => $option) {
			$optionType = $option['optionType'] ?? Constants::OPTION_TYPE_CHOICE;
			$orders[$optionType] = ($orders[$optionType] ?? 0) + 1;
			$options[$index] = ['optionType' => $optionType, 'order' => $orders[$optionType]] + $option;
		}
		return $options;
	}

	/**
	 * The title, with the first free number appended if the user has a form with this title
	 */
	private function getFreeTitle(string $title, string $userId): string {
		$taken = array_map(static fn (Form $form): string => (string)$form->getTitle(), $this->formMapper->findAllByOwnerId($userId));
		$free = $title;
		for ($number = 2; $title !== '' && in_array($free, $taken, true); $number++) {
			$suffix = ' (' . $number . ')';
			$free = mb_substr($title, 0, Constants::MAX_STRING_LENGTHS['formTitle'] - strlen($suffix)) . $suffix;
		}
		return $free;
	}

	/**
	 * @return list<string> the names of the labels the user gave to the form
	 */
	private function getLabelNames(Form $form, string $userId): array {
		$labelIds = $this->formLabelMapper->findLabelIdsByUser($userId)[$form->getId()] ?? [];
		$labels = array_filter($this->labelMapper->findByUser($userId), static fn (Label $label): bool => in_array($label->getId(), $labelIds, true));
		return array_values(array_map(static fn (Label $label): string => $label->getName(), $labels));
	}

	/**
	 * Give the form the labels with these names, creating the ones the user does not have
	 *
	 * @param list<string> $names
	 * @return array{labels: list<int>, skippedLabels: list<string>} the ids of the labels, and the names that are invalid or over a limit, or all names if the labels cannot be stored
	 */
	private function attachLabels(Form $form, string $userId, array $names): array {
		if ($names === []) {
			return ['labels' => [], 'skippedLabels' => []];
		}
		try {
			return $this->storeLabels($form, $userId, $names);
		} catch (Exception $e) {
			$this->logger->error('Could not add the labels of an imported form', ['exception' => $e, 'formId' => $form->getId()]);
			return ['labels' => [], 'skippedLabels' => $names];
		}
	}

	/**
	 * @param list<string> $names
	 * @return array{labels: list<int>, skippedLabels: list<string>}
	 * @throws Exception
	 */
	private function storeLabels(Form $form, string $userId, array $names): array {
		$userLabels = array_filter($this->labelMapper->findByUser($userId), static fn (Label $label): bool => $label->isCustom());
		$labelIds = [];
		$skipped = [];
		foreach ($names as $name) {
			$label = LabelService::findByName($userLabels, LabelService::trimName($name));
			if ($label !== null && in_array($label->getId(), $labelIds, true)) {
				continue;
			}
			try {
				if (count($labelIds) >= Constants::MAX_LABELS_PER_FORM) {
					throw new \InvalidArgumentException('Too many labels');
				}
				if ($label === null) {
					$label = $this->labelService->createLabel($userId, $name);
					$userLabels[] = $label;
				}
				$labelIds[] = $label->getId();
			} catch (\InvalidArgumentException) {
				$skipped[] = $name;
			}
		}
		if ($labelIds !== []) {
			$this->formLabelMapper->setLabels($userId, $form->getId(), $labelIds);
		}
		return ['labels' => $labelIds, 'skippedLabels' => $skipped];
	}

	/**
	 * Remove the keys the schema does not know
	 *
	 * @param mixed $data part of the file
	 * @param \stdClass $node the schema of this part
	 * @param \stdClass $schema the whole schema
	 * @param string $path the keys leading to this part, without the positions in lists
	 * @param array<string, true> $dropped extended by the paths of the removed keys
	 */
	private static function dropUnknownKeys(mixed $data, \stdClass $node, \stdClass $schema, string $path, array &$dropped): void {
		if (isset($node->{'$ref'})) {
			$node = $schema->{'$defs'}->{basename($node->{'$ref'})};
		}
		if (is_array($data) && isset($node->items)) {
			foreach ($data as $item) {
				self::dropUnknownKeys($item, $node->items, $schema, $path, $dropped);
			}
			return;
		}
		if (!$data instanceof \stdClass || !isset($node->properties)) {
			return;
		}
		$prefix = $path === '' ? '' : $path . '.';
		foreach (get_object_vars($data) as $key => $value) {
			if (!isset($node->properties->$key)) {
				unset($data->$key);
				$dropped[$prefix . $key] = true;
			} elseif ($key === 'extraSettings' && $value instanceof \stdClass && is_string($data->type ?? null)) {
				foreach (array_diff(array_keys(get_object_vars($value)), array_keys(FormsService::getAllowedExtraSettings($data->type))) as $setting) {
					unset($value->$setting);
					$dropped[$prefix . $key . '.' . $setting] = true;
				}
				foreach (get_object_vars($node->properties->$key->properties) as $setting => $settingNode) {
					self::dropUnknownKeys($value->$setting ?? null, $settingNode, $schema, $prefix . $key . '.' . $setting, $dropped);
				}
			} else {
				self::dropUnknownKeys($value, $node->properties->$key, $schema, $prefix . $key, $dropped);
			}
		}
	}

	/**
	 * The exception for an invalid value in a form file
	 *
	 * @param array<array-key, int|string> $path the keys leading to the invalid value
	 * @param string $reason what is wrong with it
	 */
	public function invalid(array $path, string $reason): InvalidFormFileException {
		$place = '';
		foreach ($path as $key) {
			$key = is_int($key) ? $key : mb_strimwidth($key, 0, 200, '…');
			$place .= is_int($key) ? '[' . $key . ']' : ($place === '' ? '' : '.') . $key;
		}
		return new InvalidFormFileException($this->l10n->t('The form file is invalid at "%1$s": %2$s', [$place === '' ? '$' : $place, mb_strimwidth($reason, 0, 500, '…')]));
	}

	private function getSchema(): \stdClass {
		return $this->schema ??= self::readSchema();
	}

	private static function readSchema(): \stdClass {
		return json_decode((string)file_get_contents(self::SCHEMA_FILE), false, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * Whether the value, or anything in it, is set to something other than empty, zero or false
	 */
	private static function hasContent(mixed $value): bool {
		return is_array($value) ? array_filter($value, self::hasContent(...)) !== [] : !in_array($value, [null, false, 0, ''], true);
	}

	/**
	 * @param array<string, mixed> $values
	 * @param list<string> $keys
	 * @return array<string, mixed> the values of these keys, in the order of the keys
	 */
	private static function pick(array $values, array $keys): array {
		return array_intersect_key(array_merge(array_intersect_key(array_flip($keys), $values), $values), array_flip($keys));
	}
}
