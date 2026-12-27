<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormLabelMapper;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Label;
use OCA\Forms\Db\LabelMapper;
use OCA\Forms\Exception\InvalidFormFileException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Model\ImportedForm;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormFileService;
use OCA\Forms\Service\FormSerializer;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\LabelService;
use OCA\Forms\Tests\Unit\CorrelationIdsTrait;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class FormFileServiceTest extends TestCase {
	use CorrelationIdsTrait;

	private FormSerializer&MockObject $formSerializer;
	private FormMapper&MockObject $formMapper;
	private FormLabelMapper&MockObject $formLabelMapper;
	private LabelMapper&MockObject $labelMapper;
	private ConfigService&MockObject $configService;
	private AuditLogger&MockObject $auditLogger;
	private FormFileService $formFileService;

	/** The form data handed to the serializer by the last import */
	private array $formData = [];

	public function setUp(): void {
		parent::setUp();

		$form = new Form();
		$form->setId(7);
		$this->formSerializer = $this->createMock(FormSerializer::class);
		$this->formSerializer->method('deserialize')->willReturnCallback(function (array $formData) use ($form): ImportedForm {
			$this->formData = $formData;
			return new ImportedForm($form, [], [], [], [], []);
		});
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formLabelMapper = $this->createMock(FormLabelMapper::class);
		$this->labelMapper = $this->createMock(LabelMapper::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->auditLogger = $this->createMock(AuditLogger::class);
		$formsService = $this->getMockBuilder(FormsService::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
		$fileNameValidator = $this->createMock(IFilenameValidator::class);
		$fileNameValidator->method('sanitizeFilename')->willReturnArgument(0);
		$filePathHelper = new FilePathHelper($this->createMock(IRootFolder::class), $fileNameValidator, $this->createMock(CirclesService::class), $this->createMock(IJobList::class));
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->with('forms')->willReturn('6.0.0');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$this->formFileService = new FormFileService(
			$this->formSerializer,
			$this->formMapper,
			$this->formLabelMapper,
			$this->labelMapper,
			new LabelService($this->labelMapper),
			$formsService,
			$this->configService,
			$filePathHelper,
			$this->auditLogger,
			$appManager,
			$l10n,
			$this->createMock(LoggerInterface::class),
		);
	}

	private static function file(array $form = [], string $formatVersion = '1.0', array $file = []): string {
		return json_encode($file + ['formatVersion' => $formatVersion, 'form' => $form + ['title' => 'Survey', 'questions' => []]], JSON_THROW_ON_ERROR);
	}

	private static function question(array $question): array {
		return self::form(['questions' => [$question + ['type' => 'short', 'text' => 'Q']]]);
	}

	private static function form(array $form): array {
		return ['form' => $form];
	}

	private static function label(int $id, string $name, string $type = Constants::LABEL_TYPE_CUSTOM): Label {
		$label = new Label();
		$label->setId($id);
		$label->setName($name);
		$label->setType($type);
		return $label;
	}

	private static function serializedForm(): array {
		return [
			'title' => 'Survey', 'description' => 'About pets', 'fileId' => 5, 'fileFormat' => 'csv', 'fileTechnicalKeys' => true, 'created' => 1, 'lastUpdated' => 2,
			'access' => ['permitAllUsers' => true, 'showToAllUsers' => false], 'opens' => 10, 'expires' => 20, 'isAnonymous' => true, 'submitMultiple' => true,
			'allowEditSubmissions' => false, 'showExpiration' => false, 'submissionMessage' => 'Thanks', 'state' => 2, 'lockedBy' => 'x', 'lockedUntil' => 3, 'maxSubmissions' => 4,
			'confirmationEmailEnabled' => true, 'confirmationEmailSubject' => 'S', 'confirmationEmailBody' => 'B', 'confirmationEmailQuestionId' => 14,
			'allowComments' => false, 'shuffleQuestions' => false, 'showProgressBar' => true, 'headerImage' => null, 'deletedAt' => null, 'color' => '#123456',
			'questions' => [
				['id' => 14, 'correlationId' => self::q(14), 'order' => 1, 'type' => 'short', 'isRequired' => true, 'text' => 'Email?', 'name' => 'email', 'description' => '', 'extraSettings' => ['validationType' => 'email'], 'accept' => [], 'options' => []],
				['id' => 15, 'correlationId' => self::q(15), 'order' => 2, 'type' => 'multiple', 'isRequired' => false, 'text' => 'Pets?', 'name' => '', 'description' => '', 'extraSettings' => [], 'accept' => [], 'options' => [
					['id' => 35, 'correlationId' => self::o(35), 'order' => 1, 'text' => 'Cat', 'name' => 'cat', 'optionType' => null, 'media' => null],
				]],
			],
		];
	}

	public function testGetSummary(): void {
		$content = self::file([
			'title' => 'Pets', 'color' => '#123456', 'headerImage' => ['library' => 'cat.webp'],
			'confirmationEmailEnabled' => false, 'opens' => 0, 'access' => ['permitAllUsers' => true, 'showToAllUsers' => false], 'labels' => ['Animals'],
		]);

		$this->assertSame([
			'title' => 'Pets',
			'color' => '#123456',
			'headerImage' => ['library' => 'cat.webp'],
			'parts' => ['datesAndAccess', 'labels'],
		], $this->formFileService->getSummary($content));
	}

	public function testGetSummaryOfMinimalFile(): void {
		$this->assertSame(['title' => 'Survey', 'color' => null, 'headerImage' => null, 'parts' => []], $this->formFileService->getSummary(self::file(['headerImage' => ['alt' => 'Cat']])));
	}

	public function testGetSummaryRefusesInvalidFile(): void {
		$this->expectException(InvalidFormFileException::class);
		$this->formFileService->getSummary('{}');
	}

	public function testGetFileNameKeepsTheSuffixOfLongTitles(): void {
		$form = new Form();
		$form->setTitle(str_repeat('ü', 200));

		$name = $this->formFileService->getFileName($form, ' (2)');

		$this->assertStringEndsWith('ü (2).form.json', $name);
		$this->assertLessThanOrEqual(250, strlen($name));
	}

	public function testExportWithoutOptionalParts(): void {
		$this->formSerializer->method('serialize')->willReturn(self::serializedForm());

		$file = json_decode($this->formFileService->export(new Form(), 'someUser'), true);

		$this->assertSame([
			'$schema' => 'https://raw.githubusercontent.com/nextcloud/forms/main/schema/form-1.json',
			'formatVersion' => '1.0',
			'appVersion' => '6.0.0',
			'form' => [
				'title' => 'Survey',
				'description' => 'About pets',
				'isAnonymous' => true,
				'submitMultiple' => true,
				'allowEditSubmissions' => false,
				'showExpiration' => false,
				'submissionMessage' => 'Thanks',
				'maxSubmissions' => 4,
				'allowComments' => false,
				'shuffleQuestions' => false,
				'showProgressBar' => true,
				'headerImage' => null,
				'color' => '#123456',
				'questions' => [
					['correlationId' => self::q(14), 'type' => 'short', 'isRequired' => true, 'text' => 'Email?', 'name' => 'email', 'description' => '', 'extraSettings' => ['validationType' => 'email'], 'options' => []],
					['correlationId' => self::q(15), 'type' => 'multiple', 'isRequired' => false, 'text' => 'Pets?', 'name' => '', 'description' => '', 'extraSettings' => [], 'options' => [
						['correlationId' => self::o(35), 'text' => 'Cat', 'name' => 'cat', 'optionType' => 'choice', 'media' => null],
					]],
				],
			],
		], $file);
	}

	public function testExportWithOptionalParts(): void {
		$form = new Form();
		$form->setId(7);
		$this->formSerializer->method('serialize')->willReturn(self::serializedForm());
		$this->formLabelMapper->method('findLabelIdsByUser')->with('someUser')->willReturn([7 => [2, 3], 8 => [1]]);
		$this->labelMapper->method('findByUser')->with('someUser')->willReturn([self::label(3, 'Team'), self::label(1, 'Private'), self::label(2, 'Events')]);

		$file = json_decode($this->formFileService->export($form, 'someUser', true, true, true), true);

		$this->assertSame(['confirmationEmailEnabled' => true, 'confirmationEmailSubject' => 'S', 'confirmationEmailBody' => 'B', 'confirmationEmailQuestion' => self::q(14)], array_filter($file['form'], static fn (string $key): bool => str_starts_with($key, 'confirmationEmail'), ARRAY_FILTER_USE_KEY));
		$this->assertSame([10, 20, ['permitAllUsers' => true, 'showToAllUsers' => false]], [$file['form']['opens'], $file['form']['expires'], $file['form']['access']]);
		$this->assertSame(['Team', 'Events'], $file['form']['labels']);
	}

	public function testExportLeavesOutOptionalPartsWithoutContent(): void {
		$this->formSerializer->method('serialize')->willReturn([
			'access' => ['permitAllUsers' => false, 'showToAllUsers' => false], 'opens' => 0, 'expires' => 0,
			'confirmationEmailEnabled' => false, 'confirmationEmailSubject' => null, 'confirmationEmailBody' => '', 'confirmationEmailQuestionId' => null,
		] + self::serializedForm());

		$this->assertSame(
			$this->formFileService->export(new Form(), 'someUser'),
			$this->formFileService->export(new Form(), 'someUser', true, true, true),
		);
	}

	public function testExportKeepsAllValuesOfAnOptionalPartWithContent(): void {
		$this->formSerializer->method('serialize')->willReturn([
			'access' => ['permitAllUsers' => false, 'showToAllUsers' => false], 'opens' => 0, 'expires' => 20,
			'confirmationEmailEnabled' => false, 'confirmationEmailSubject' => '0', 'confirmationEmailBody' => null, 'confirmationEmailQuestionId' => null,
		] + self::serializedForm());

		$form = json_decode($this->formFileService->export(new Form(), 'someUser', true, true), true)['form'];

		$this->assertSame([0, 20, ['permitAllUsers' => false, 'showToAllUsers' => false]], [$form['opens'], $form['expires'], $form['access']]);
		$this->assertSame([false, '0', null, null], [$form['confirmationEmailEnabled'], $form['confirmationEmailSubject'], $form['confirmationEmailBody'], $form['confirmationEmailQuestion']]);
	}

	public function testExportOfTheMostQuestionsAndOptionsCanBeImported(): void {
		$optionsPerQuestion = intdiv(Constants::MAX_IMPORTED_OPTIONS, Constants::MAX_IMPORTED_QUESTIONS);
		$questions = array_map(static fn (int $id): array => [
			'id' => $id, 'correlationId' => self::q($id), 'order' => $id, 'type' => 'multiple', 'isRequired' => false, 'text' => 'Question ' . $id, 'name' => '', 'description' => '', 'extraSettings' => [], 'accept' => [],
			'options' => array_map(static fn (int $order): array => ['id' => $order, 'correlationId' => self::o($order), 'order' => $order, 'text' => 'Option ' . $order, 'name' => '', 'optionType' => 'choice', 'media' => null], range(1, $optionsPerQuestion)),
		], range(1, Constants::MAX_IMPORTED_QUESTIONS));
		$this->formSerializer->method('serialize')->willReturn(['questions' => $questions] + self::serializedForm());

		$this->assertLessThan(Constants::MAX_FORM_FILE_SIZE, strlen($this->formFileService->export(new Form(), 'someUser')));
	}

	public function testExportEscapesWhatControlsATerminal(): void {
		$this->formSerializer->method('serialize')->willReturn(['title' => "a\x7f\u{9B}\u{202E}\u{2066}ä"] + self::serializedForm());

		$content = $this->formFileService->export(new Form(), 'someUser');

		$this->assertStringContainsString('"a\u007f\u009b\u202e\u2066ä"', $content);
		$this->assertSame("a\x7f\u{9B}\u{202E}\u{2066}ä", json_decode($content)->form->title);
	}

	public static function dataFileName(): array {
		return [
			'title' => ['Survey', 'Survey.form.json'],
			'control characters' => ["Name\tDate", 'Name Date.form.json'],
			'fraction' => ['½ Tag', '- Tag.form.json'],
			'full-width slash' => ['Ja／Nein', 'Ja-Nein.form.json'],
			'no title' => ['', 'New form.form.json'],
			'long title' => [str_repeat('ä', 256), str_repeat('ä', 120) . '.form.json'],
		];
	}

	#[DataProvider('dataFileName')]
	public function testGetFileName(string $title, string $expected): void {
		$form = new Form();
		$form->setTitle($title);

		$this->assertSame($expected, $this->formFileService->getFileName($form));
	}

	public static function dataInvalidFile(): array {
		$file = static fn (array $case): string => self::file($case['form']);
		return [
			'no JSON' => ['x', 'This is not a form file.'],
			'list' => ['[]', 'This is not a form file.'],
			'other JSON' => ['{"name":"forms"}', 'This is not a form file.'],
			'integer version' => ['{"formatVersion":1,"form":{}}', 'This is not a form file.'],
			'newer major version' => [self::file([], '2.0'), 'The file was exported by a newer version of Forms.'],
			'too large' => [str_repeat(' ', Constants::MAX_FORM_FILE_SIZE + 1), 'The file is larger than 5 MB.'],
			'too many questions' => [self::file(['questions' => array_fill(0, Constants::MAX_IMPORTED_QUESTIONS + 1, 0)]), 'The form has more than 1000 questions.'],
			'too many options' => [self::file(['questions' => array_fill(0, 11, ['options' => array_fill(0, 1000, 0)])]), 'The form has more than 10000 options.'],
			'NUL character' => [self::file(['title' => "a\0b"]), 'This is not a form file.'],
			'infinite number' => ['{"formatVersion":"1.0","form":{"title":"","questions":[{"type":"short","text":"","extraSettings":{"numberMin":1e999}}]}}', 'This is not a form file.'],
			'file extension that is no text' => [$file(self::question(['type' => 'file', 'extraSettings' => ['allowedFileExtensions' => ['pdf', null]]])), '"form.questions[0].extraSettings.allowedFileExtensions[1]"'],
			'no responses allowed' => [$file(self::form(['maxSubmissions' => 0])), '"form.maxSubmissions"'],
			'number too large' => [$file(self::form(['maxSubmissions' => 1e30])), '"form.maxSubmissions"'],
			'expiration in milliseconds' => [$file(self::form(['expires' => 1798761600000])), '"form.expires"'],
			'many labels' => [$file(self::form(['labels' => array_fill(0, 101, 'a')])), '"form.labels"'],
			'long unknown key' => [$file(self::form([str_repeat('k', 1000) => 1])), 'not allowed: ' . str_repeat('k', 100)],
			'no form' => ['{"formatVersion":"1.0"}', '"$": The required properties (form) are missing'],
			'unknown form key' => [$file(self::form(['ownerId' => 'admin'])), '"form": Additional object properties are not allowed: ownerId'],
			'unknown question key' => [$file(self::question(['id' => 1])), '"form.questions[0]": Additional object properties are not allowed: id'],
			'unknown option key' => [$file(self::question(['type' => 'multiple', 'options' => [['text' => 'A', 'order' => 1]]])), '"form.questions[0].options[0]": Additional object properties are not allowed: order'],
			'unknown header image key' => [$file(self::form(['headerImage' => ['url' => 'https://example.com', 'editable' => true]])), '"form.headerImage": Additional object properties are not allowed: editable'],
			'unknown setting' => [$file(self::question(['extraSettings' => ['shuffleOptions' => true]])), '"form.questions[0].extraSettings": Unknown settings for this question type: shuffleOptions'],
			'invalid setting' => [$file(self::question(['extraSettings' => ['validationType' => 'iban']])), '"form.questions[0].extraSettings": Invalid settings for this question type'],
			'unsupported question type' => [$file(self::question(['type' => 'datetime'])), '"form.questions[0].type"'],
			'long title' => [$file(self::form(['title' => str_repeat('ä', 257)])), '"form.title": Maximum string length is 256, found 257'],
			'options of a type without options' => [$file(self::question(['options' => [['text' => 'A']]])), '"form.questions[0].options[0]": Invalid option type'],
			'grid option without type' => [$file(self::question(['type' => 'grid', 'options' => [['text' => 'A']]])), '"form.questions[0].options[0]": Invalid option type'],
			'option media with a wrong scheme' => [$file(self::question(['type' => 'multiple', 'options' => [['text' => 'A', 'media' => ['url' => 'ftp://x/cat.png']]]])), '"form.questions[0].options[0].media": Invalid media'],
			'media of an option that shows none' => [$file(self::question(['type' => 'dropdown', 'options' => [['text' => 'A', 'media' => ['url' => 'https://x/cat.png']]]])), '"form.questions[0].options[0].media": Invalid media'],
			'invalid slot' => [$file(self::question(['type' => 'datepoll', 'options' => [['text' => 'tomorrow']]])), '"form.questions[0].options[0]": Invalid date or time'],
			'repeated slot' => [$file(self::question(['type' => 'datepoll', 'extraSettings' => ['allDay' => true], 'options' => [['text' => '2027-01-01'], ['text' => '2027-01-01']]])), '"form.questions[0].options[1]": This date and time is already an option'],
		];
	}

	#[DataProvider('dataInvalidFile')]
	public function testImportRefusesInvalidFile(string $content, string $message): void {
		$this->formSerializer->expects($this->never())->method('deserialize');

		$this->expectException(InvalidFormFileException::class);
		$this->expectExceptionMessage($message);
		$this->formFileService->import($content, 'someUser');
	}

	public function testImportFillsInTheValuesOfANewForm(): void {
		$this->auditLogger->expects($this->once())->method('log');

		$imported = $this->formFileService->import(self::file(['questions' => [['type' => 'grid', 'text' => 'Rate', 'options' => [
			['text' => 'Food', 'optionType' => 'row'],
			['text' => 'Good', 'optionType' => 'column'],
			['text' => 'Music', 'optionType' => 'row'],
		]], ['type' => 'long', 'text' => 'Why?']]]), 'someUser');

		$this->assertSame(['permitAllUsers' => false, 'showToAllUsers' => false], $this->formData['access']);
		$this->assertSame([0, 0, false, false], [$this->formData['opens'], $this->formData['expires'], $this->formData['isAnonymous'], $this->formData['submitMultiple']]);
		$this->assertSame([[1, 1], [2, 2]], array_map(static fn (array $question): array => [$question['id'], $question['order']], $this->formData['questions']));
		$this->assertSame([1, 1, 2], array_column($this->formData['questions'][0]['options'], 'order'));
		$this->assertSame(['questionType' => 'radio'], $this->formData['questions'][0]['extraSettings']);
		$this->assertSame([], $imported['droppedKeys']);
		$this->assertSame([], $imported['skippedLabels']);
	}

	public function testImportOrdersTheSlotsOfADatePoll(): void {
		$this->formFileService->import(self::file(['questions' => [['type' => 'datepoll', 'text' => 'When?', 'options' => [['text' => '1800000000'], ['text' => '900000000']]]]]), 'someUser');

		$this->assertSame(['900000000', '1800000000'], array_column($this->formData['questions'][0]['options'], 'text'));
		$this->assertSame([1, 2], array_column($this->formData['questions'][0]['options'], 'order'));
	}

	public function testImportLeavesOutATimeZoneTheServerDoesNotKnow(): void {
		$question = ['type' => 'datepoll', 'text' => 'When?', 'options' => [['text' => '900000000']]];
		$imported = $this->formFileService->import(self::file(['questions' => [
			$question + ['extraSettings' => ['timeZone' => 'Mars/Base']],
			$question + ['extraSettings' => ['timeZone' => 'Mars/Base']],
			$question + ['extraSettings' => ['timeZone' => 'Europe/Berlin']],
		]]), 'someUser');

		$this->assertSame([[], [], ['timeZone' => 'Europe/Berlin']], array_column($this->formData['questions'], 'extraSettings'));
		$this->assertSame(['form.questions.extraSettings.timeZone'], $imported['droppedKeys']);
	}

	public function testImportDropsUnknownKeysOfANewerMinorVersion(): void {
		$content = self::file([
			'theme' => 'dark',
			'headerImage' => ['library' => 'a.png', 'position' => 'top'],
			'questions' => [
				['type' => 'short', 'text' => 'A', 'hint' => 'x', 'extraSettings' => ['validationType' => 'email', 'placeholder' => 'x']],
				['type' => 'short', 'text' => 'B', 'hint' => 'y'],
				['type' => 'linearscale', 'text' => 'C', 'extraSettings' => ['media' => ['url' => 'https://example.com', 'caption' => 'x'], 'goTo' => [['value' => 1, 'target' => 'submit', 'when' => 'x']]]],
			],
		], '1.7', ['exportedBy' => 'x']);

		$imported = $this->formFileService->import($content, 'someUser');

		$this->assertEqualsCanonicalizing(['exportedBy', 'form.theme', 'form.headerImage.position', 'form.questions.hint', 'form.questions.extraSettings.placeholder', 'form.questions.extraSettings.media.caption', 'form.questions.extraSettings.goTo.when'], $imported['droppedKeys']);
		$this->assertSame(['library' => 'a.png'], $this->formData['headerImage']);
		$this->assertSame(['validationType' => 'email'], $this->formData['questions'][0]['extraSettings']);
		$this->assertArrayNotHasKey('theme', $this->formData);
		$this->assertSame(['media' => ['url' => 'https://example.com'], 'goTo' => [['value' => 1, 'target' => 'submit']]], $this->formData['questions'][2]['extraSettings']);
	}

	public function testImportNamesOnlyTheFirstUnknownKeys(): void {
		$imported = $this->formFileService->import(self::file(array_fill_keys(range(1, 500), 1), '1.7'), 'someUser');

		$this->assertCount(100, $imported['droppedKeys']);
		$this->assertSame('form.1', $imported['droppedKeys'][0]);
	}

	public function testImportLogsTheAccessOfAnOpenForm(): void {
		$this->configService->method('getAllowPermitAll')->willReturn(true);
		$logged = [];
		$this->auditLogger->method('log')->willReturnCallback(function (Operation $operation, string $message, array $parameters) use (&$logged): void {
			$logged[] = [$operation, $parameters['permitAllUsers'] ?? null];
		});

		$this->formFileService->import(self::file(['access' => ['permitAllUsers' => true, 'showToAllUsers' => false]]), 'someUser', datesAndAccess: true);

		$this->assertSame([[Operation::FormCreated, null], [Operation::FormAccessUpdated, true]], $logged);
	}

	public function testImportLeavesOutTheConfirmationMailIfItIsNotAllowed(): void {
		$this->configService->method('getAllowConfirmationEmail')->willReturn(false);

		$imported = $this->formFileService->import(self::file(self::optionalParts()), 'someUser', confirmationMail: true);

		$this->assertSame(['form.confirmationEmailEnabled'], $imported['droppedKeys']);
		$this->assertArrayNotHasKey('confirmationEmailEnabled', $this->formData);
	}

	public function testImportKeepsTheFormIfItsLabelsCannotBeStored(): void {
		$this->labelMapper->method('findByUser')->willThrowException(new Exception());

		$imported = $this->formFileService->import(self::file(['labels' => ['Pets']]), 'someUser', labels: true);

		$this->assertSame(7, $imported['form']->getId());
		$this->assertSame([[], ['Pets']], [$imported['labels'], $imported['skippedLabels']]);
	}

	private static function optionalParts(): array {
		return [
			'confirmationEmailEnabled' => true,
			'confirmationEmailSubject' => 'S',
			'confirmationEmailBody' => 'B',
			'confirmationEmailQuestion' => self::q(15),
			'opens' => 10,
			'expires' => 20,
			'access' => ['permitAllUsers' => true, 'showToAllUsers' => false],
			'labels' => ['Team'],
			'questions' => [
				['correlationId' => self::q(14), 'type' => 'short', 'text' => 'Name?'],
				['correlationId' => self::q(15), 'type' => 'short', 'text' => 'Email?', 'extraSettings' => ['validationType' => 'email']],
			],
		];
	}

	public function testImportIgnoresOptionalPartsNotChosen(): void {
		$this->formLabelMapper->expects($this->never())->method('setLabels');

		$imported = $this->formFileService->import(self::file(self::optionalParts()), 'someUser');

		$this->assertSame([0, 0, ['permitAllUsers' => false, 'showToAllUsers' => false]], [$this->formData['opens'], $this->formData['expires'], $this->formData['access']]);
		$this->assertArrayNotHasKey('confirmationEmailEnabled', $this->formData);
		$this->assertNull($this->formData['confirmationEmailQuestionId']);
		$this->assertSame([], $imported['droppedKeys']);
	}

	public function testImportAppliesChosenOptionalParts(): void {
		$this->configService->method('getAllowPermitAll')->willReturn(true);
		$this->configService->method('getAllowConfirmationEmail')->willReturn(true);
		$this->labelMapper->method('findByUser')->willReturn([self::label(3, 'team')]);
		$this->formLabelMapper->expects($this->once())->method('setLabels')->with('someUser', 7, [3]);

		$imported = $this->formFileService->import(self::file(self::optionalParts()), 'someUser', true, true, true);

		$this->assertSame([10, 20, ['permitAllUsers' => true, 'showToAllUsers' => false]], [$this->formData['opens'], $this->formData['expires'], $this->formData['access']]);
		$this->assertSame([true, 'S', 'B', 2], [$this->formData['confirmationEmailEnabled'], $this->formData['confirmationEmailSubject'], $this->formData['confirmationEmailBody'], $this->formData['confirmationEmailQuestionId']]);
		$this->assertSame([], $imported['droppedKeys']);
		$this->assertSame([3], $imported['labels']);
	}

	public function testImportReportsWhatTheServerDoesNotAllow(): void {
		$this->configService->method('getAllowConfirmationEmail')->willReturn(true);
		$imported = $this->formFileService->import(self::file(['allowComments' => true, 'confirmationEmailQuestion' => self::q(14)] + self::optionalParts()), 'someUser', true, true);

		$this->assertSame(['form.allowComments', 'form.access', 'form.confirmationEmailQuestion'], $imported['droppedKeys']);
		$this->assertFalse($this->formData['allowComments']);
		$this->assertSame(['permitAllUsers' => false, 'showToAllUsers' => false], $this->formData['access']);
		$this->assertNull($this->formData['confirmationEmailQuestionId']);
	}

	public function testImportCreatesMissingLabelsUpToTheLimits(): void {
		$labels = array_map(static fn (int $id): Label => self::label($id, 'Label ' . $id), range(1, Constants::MAX_LABELS_PER_USER - 1));
		$labels[] = self::label(500, 'favorites', Constants::LABEL_TYPE_FAVORITES);
		$this->labelMapper->method('findByUser')->willReturn($labels);
		$this->labelMapper->method('findOrCreateByUser')->willReturnCallback(static function () use (&$labels): array {
			return $labels;
		});
		$this->labelMapper->method('insertAt')->willReturnCallback(static function (Label $label) use (&$labels): Label {
			$label->setId(900);
			$labels[] = $label;
			return $label;
		});
		$this->formLabelMapper->expects($this->once())->method('setLabels')->with('someUser', 7, [900, ...range(1, Constants::MAX_LABELS_PER_FORM - 1)]);

		$names = ['New', ' new ', 'One too many', '', ...array_map(static fn (int $id): string => 'Label ' . $id, range(1, Constants::MAX_LABELS_PER_FORM))];
		$imported = $this->formFileService->import(self::file(['labels' => $names]), 'someUser', labels: true);

		$this->assertSame(['One too many', '', 'Label ' . Constants::MAX_LABELS_PER_FORM], $imported['skippedLabels']);
	}

	public static function dataTitle(): array {
		return [
			'free' => ['Survey', ['Other'], 'Survey'],
			'taken' => ['Survey', ['Survey'], 'Survey (2)'],
			'taken twice' => ['Survey', ['Survey', 'Survey (2)'], 'Survey (3)'],
			'empty' => ['', [''], ''],
			'long' => [str_repeat('ä', 256), [str_repeat('ä', 256)], str_repeat('ä', 252) . ' (2)'],
		];
	}

	#[DataProvider('dataTitle')]
	public function testImportAppendsANumberToATakenTitle(string $title, array $taken, string $expected): void {
		$this->formMapper->method('findAllByOwnerId')->with('someUser')->willReturn(array_map(static function (string $title): Form {
			$form = new Form();
			$form->setTitle($title);
			return $form;
		}, $taken));

		$this->formFileService->import(self::file(['title' => $title]), 'someUser');

		$this->assertSame($expected, $this->formData['title']);
	}

	public function testSchemaMatchesTheConstants(): void {
		$defs = json_decode((string)file_get_contents(__DIR__ . '/../../../schema/form-1.json'), true, 512, JSON_THROW_ON_ERROR)['$defs'];
		$limits = Constants::MAX_STRING_LENGTHS;

		$this->assertEqualsCanonicalizing(array_values(array_diff(Constants::ANSWER_TYPES, [Constants::ANSWER_TYPE_DATETIME])), $defs['question']['properties']['type']['enum']);
		$this->assertSame(
			[$limits['formTitle'], $limits['formDescription'], $limits['submissionMessage'], $limits['confirmationEmailSubject'], $limits['confirmationEmailBody']],
			array_map(static fn (string $key): int => $defs['form']['properties'][$key]['maxLength'], ['title', 'description', 'submissionMessage', 'confirmationEmailSubject', 'confirmationEmailBody']),
		);
		$this->assertSame([$limits['questionText'], $limits['questionDescription'], $limits['optionText']], [$defs['question']['properties']['text']['maxLength'], $defs['question']['properties']['description']['maxLength'], $defs['option']['properties']['text']['maxLength']]);
		$this->assertSame(Constants::HEADER_IMAGE_NAME_MAX_LENGTH, $defs['headerImage']['properties']['library']['maxLength']);
		$this->assertSame([$limits['headerImageUrl'], $limits['headerImageAlt']], [$defs['headerImage']['properties']['url']['maxLength'], $defs['headerImage']['properties']['alt']['maxLength']]);
	}
}
