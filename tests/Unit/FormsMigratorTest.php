<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit;

use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
use OCA\Forms\Constants;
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
use OCA\Forms\FormsMigrator;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormColorService;
use OCA\Forms\Service\FormSerializer;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\HeaderImageService;
use OCA\Forms\Service\MediaService;
use OCA\Forms\Service\SubmissionService;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IPreview;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\Bruteforce\MaxDelayReached;
use OCP\Security\ITrustedDomainHelper;
use OCP\Share\IManager as IShareManager;
use OCP\UserMigration\IExportDestination;
use OCP\UserMigration\IImportSource;
use OCP\UserMigration\UserMigrationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Test\TestCase;

class FormsMigratorTest extends TestCase {
	use CorrelationIdsTrait;

	private FormsMigrator $formsMigrator;
	private AnswerMapper|MockObject $answerMapper;
	private FormMapper|MockObject $formMapper;
	private OptionMapper|MockObject $optionMapper;
	private QuestionMapper|MockObject $questionMapper;
	private SubmissionMapper|MockObject $submissionMapper;
	private FormsService|MockObject $formsService;
	private MediaService|MockObject $mediaService;
	private FormColorService|MockObject $formColorService;
	private SubmissionService|MockObject $submissionService;
	private IL10N|MockObject $l10n;
	private IUserManager|MockObject $userManager;
	private ConfigService|MockObject $configService;
	private AuditLogger|MockObject $auditLogger;
	private IDBConnection|MockObject $db;

	public function setUp(): void {
		parent::setUp();

		$nextId = 1;
		$assignId = function (Entity $entity) use (&$nextId) {
			$entity->setId($nextId++);
			return $entity;
		};
		$this->answerMapper = $this->createMock(AnswerMapper::class);
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formMapper->method('insert')->willReturnCallback($assignId);
		$this->optionMapper = $this->createMock(OptionMapper::class);
		$this->questionMapper = $this->createMock(QuestionMapper::class);
		$this->questionMapper->method('insert')->willReturnCallback($assignId);
		$this->submissionMapper = $this->createMock(SubmissionMapper::class);
		$this->submissionMapper->method('insert')->willReturnCallback($assignId);
		$this->formsService = $this->createMock(FormsService::class);
		$this->mediaService = $this->createMock(MediaService::class);
		$this->formColorService = $this->createMock(FormColorService::class);
		$this->mediaService->method('withDetectedType')->willReturnArgument(0);
		$this->submissionService = $this->createMock(SubmissionService::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->configService->method('canCreateForms')->willReturn(true);

		$this->auditLogger = $this->createMock(AuditLogger::class);
		$this->db = $this->createMock(IDBConnection::class);

		$this->formsMigrator = $this->createMigrator($this->mediaService, $this->configService);
	}

	private function createMigrator(MediaService $mediaService, ConfigService $configService): FormsMigrator {
		return new FormsMigrator(
			$this->answerMapper,
			$this->formMapper,
			$this->submissionMapper,
			new FormSerializer($this->formMapper, $this->questionMapper, $this->optionMapper, $this->formsService, $mediaService, $this->formColorService, $this->db),
			$this->submissionService,
			$this->l10n,
			$this->userManager,
			$configService,
			$this->auditLogger,
		);
	}

	/**
	 * @param array<string, mixed> $form values to add to or replace in a form without questions and submissions
	 */
	private function importForm(array $form, ?OutputInterface $output = null): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn(json_encode([$form + [
			'title' => 'Form', 'description' => '', 'access' => ['permitAllUsers' => false, 'showToAllUsers' => false], 'expires' => 0,
			'isAnonymous' => false, 'submitMultiple' => false, 'allowEditSubmissions' => false, 'showExpiration' => false,
			'questions' => [], 'submissions' => [],
		]]));
		$this->formsMigrator->import($user, $importSource, $output ?? $this->createMock(OutputInterface::class));
	}

	public static function dataImportState(): array {
		return [
			'closed' => [['state' => 1], 1],
			'archived' => [['state' => 2], 2],
			'unknown' => [['state' => 7], 0],
			'no number' => [['state' => '1'], 0],
			'missing' => [[], 0],
		];
	}

	#[DataProvider('dataImportState')]
	public function testImportKeepsTheState(array $form, int $expected): void {
		$this->formMapper->expects($this->once())->method('insert')
			->with($this->callback(static fn (Form $inserted): bool => $inserted->getState() === $expected));

		$this->importForm($form);
	}

	public function testImportIsLoggedAndRunsInATransaction(): void {
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->auditLogger->expects($this->once())->method('log')->with(Operation::FormCreated);

		$this->importForm([]);
	}

	public function testImportRollsBackAFormThatFails(): void {
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');
		$this->auditLogger->expects($this->never())->method('log');
		$this->expectException(UserMigrationException::class);

		$this->submissionMapper->method('insert')->willThrowException(new \RuntimeException());

		$this->importForm(['submissions' => [['userId' => 'a@b', 'timestamp' => 1, 'answers' => []]]]);
	}

	public static function dataImportReportsADamagedArchive(): array {
		return ['cut off' => ['[{"title":'], 'no list' => ['null']];
	}

	#[DataProvider('dataImportReportsADamagedArchive')]
	public function testImportReportsADamagedArchive(string $content): void {
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($content);
		$this->expectException(UserMigrationException::class);

		$this->formsMigrator->import($this->createMock(IUser::class), $importSource, $this->createMock(OutputInterface::class));
	}

	public function testImportLeavesOutDeletedOptions(): void {
		$this->optionMapper->method('insert')->willReturnCallback(static function (Option $option): Option {
			$option->setId((int)$option->getText());
			return $option;
		});
		$stored = [];
		$this->answerMapper->method('insert')->willReturnCallback(function (Answer $answer) use (&$stored): Answer {
			$stored[] = [$answer->getText(), $answer->getOptionId()];
			return $answer;
		});
		$question = ['order' => 1, 'isRequired' => false, 'text' => 'Q', 'description' => '', 'extraSettings' => []];

		$this->importForm([
			'questions' => [
				$question + ['id' => 1, 'type' => 'ranking', 'options' => [['id' => 36, 'text' => '35'], ['id' => 37, 'text' => '36']]],
				$question + ['id' => 2, 'type' => 'multiple', 'name' => 'colour', 'options' => [['id' => 38, 'text' => '40', 'correlationId' => self::o(1)]]],
			],
			'submissions' => [['userId' => 'a@b', 'timestamp' => 1, 'answersByKey' => ['colour' => [['deleted' => 'Red'], ['other' => 'Blue']]], 'answers' => [
				['questionId' => 1, 'text' => '[35,36,37]'],
				['questionId' => 2, 'text' => 'Red'],
				['questionId' => 2, 'text' => 'Blue'],
				['questionId' => 2, 'text' => '40', 'optionCorrelationId' => self::o(1)],
			]]],
		]);

		$this->assertSame([['[0,35,36]', null], ['Red', 0], ['Blue', null], ['40', 40]], $stored);
	}

	public function testImportKeepsTheAnswerToAnOptionWithTheTextOfADeletedOne(): void {
		$this->optionMapper->method('insert')->willReturnCallback(static function (Option $option): Option {
			$option->setId(40);
			return $option;
		});
		$stored = [];
		$this->answerMapper->method('insert')->willReturnCallback(function (Answer $answer) use (&$stored): Answer {
			$stored[] = $answer->getOptionId();
			return $answer;
		});

		$this->importForm([
			'questions' => [['id' => 2, 'order' => 1, 'type' => 'multiple', 'isRequired' => false, 'text' => 'Q', 'name' => 'colour', 'description' => '', 'extraSettings' => [], 'options' => [['id' => 38, 'text' => 'Red', 'correlationId' => self::o(1)]]]],
			'submissions' => [['userId' => 'a@b', 'timestamp' => 1, 'answersByKey' => ['colour' => [['deleted' => 'Red'], self::o(1), ['other' => 'Red']]], 'answers' => [
				['questionId' => 2, 'text' => 'Red'],
				['questionId' => 2, 'text' => 'Red', 'optionCorrelationId' => self::o(1)],
				['questionId' => 2, 'text' => 'Red'],
			]]],
		]);

		$this->assertSame([0, 40, null], $stored);
	}

	public function testImportLeavesOutTheOptionsOfAFormWithoutOptions(): void {
		$this->answerMapper->expects($this->once())->method('insert')
			->with($this->callback(static fn (Answer $answer): bool => $answer->getText() === '[0,0]'));

		$this->importForm([
			'questions' => [['id' => 1, 'order' => 1, 'type' => 'ranking', 'isRequired' => false, 'text' => 'Q', 'description' => '', 'extraSettings' => [], 'options' => []]],
			'submissions' => [['userId' => 'a@b', 'timestamp' => 1, 'answers' => [['questionId' => 1, 'text' => '[35,36]']]]],
		]);
	}

	public function testImportGoesOnAfterTooManyUnknownLinks(): void {
		$mediaService = $this->createMock(MediaService::class);
		$mediaService->method('withDetectedType')->willThrowException(new MaxDelayReached());
		$mediaService->method('isHeaderImageValid')->willThrowException(new MaxDelayReached());
		$this->formsMigrator = $this->createMigrator($mediaService, $this->configService);
		$this->formMapper->expects($this->once())->method('insert')
			->with($this->callback(static fn (Form $form): bool => $form->getHeaderImage() === null));
		$this->questionMapper->expects($this->once())->method('insert')
			->with($this->callback(static fn (Question $question): bool => $question->getExtraSettings() === []));
		$output = new BufferedOutput();

		$this->importForm(['headerImage' => ['url' => 'https://cloud.example.com/s/b'], 'questions' => [[
			'id' => 1, 'order' => 1, 'type' => 'short', 'isRequired' => false, 'text' => 'Q', 'description' => '',
			'extraSettings' => ['media' => ['url' => 'https://cloud.example.com/s/a', 'type' => 'image']], 'options' => [],
		]]], $output);

		$this->assertStringContainsString('Some media of form "Form"', $output->fetch());
	}

	public function testExportUsesTheStoredIsRequired(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$this->formMapper->method('findAllByOwnerId')->willReturn([Form::fromParams(['id' => 1, 'title' => 'Form', 'access' => ['permitAllUsers' => false, 'showToAllUsers' => false]])]);
		$this->formsService->method('getQuestions')->willReturn([
			['id' => 1, 'formId' => 1, 'isRequired' => true, 'options' => []],
			['id' => 2, 'formId' => 1, 'isRequired' => true, 'options' => []],
		]);
		$this->questionMapper->method('findByForm')->with(1)->willReturn([
			Question::fromParams(['id' => 1, 'isRequired' => false]),
			Question::fromParams(['id' => 2, 'isRequired' => true]),
		]);
		$this->submissionService->method('getSubmissions')->willReturn([]);
		$files = [];
		$exportDestination = $this->createMock(IExportDestination::class);
		$exportDestination->method('addFileContents')->willReturnCallback(function (string $path, string $content) use (&$files): void {
			$files[$path] = json_decode($content, true);
		});

		$this->formsMigrator->export($user, $exportDestination, $this->createMock(OutputInterface::class));

		$this->assertSame([false, true], array_column($files['forms/forms.json'][0]['questions'], 'isRequired'));
	}

	public static function dataExport() {
		return [
			'exactlyOneOfEach' => [
				'expectedJson' => <<<'JSON'
[
  {
    "title": "Link",
    "description": "",
    "fileId": null,
    "fileFormat": null,
    "fileTechnicalKeys": false,
    "created": 1646251830,
    "access": {
      "permitAllUsers": false,
      "showToAllUsers": false
    },
    "expires": 0,
    "opens": 0,
	"state": 0,
	"lockedBy": null,
	"lockedUntil": null,
	"maxSubmissions": null,
    "isAnonymous": false,
    "submitMultiple": false,
    "allowEditSubmissions": false,
    "showExpiration": false,
    "lastUpdated": 123456789,
	"submissionMessage": "Back to website",
	"confirmationEmailEnabled": false,
	"confirmationEmailSubject": "Thanks",
	"confirmationEmailBody": "Body",
	"confirmationEmailQuestionId": null,
	"allowComments": false,
	"shuffleQuestions": false,
	"showProgressBar": false,
	"headerImage": null,
	"color": "#0082c9",
	"questions": [
      {
        "id": 14,
        "order": 2,
        "type": "multiple",
        "isRequired": false,
        "text": "checkbox",
        "description": "huhu",
        "extraSettings": {},
        "options": [
          {
            "id": 35,
            "text": "ans1"
          }
        ]
      }
    ],
    "submissions": [
      {
        "userId": "anyUser@localhost",
        "timestamp": 1651354059,
        "answers": [
          {
            "questionId": 14,
            "text": "ans1"
          }
        ]
      }
    ]
  }
]
JSON
			]
		];
	}

	/**
	 * @dataProvider dataExport
	 *
	 * @param string $expectedJson
	 */
	public function testExport(string $expectedJson) {
		$user = $this->createMock(IUser::class);
		$exportDestination = $this->createMock(IExportDestination::class);
		$output = $this->createMock(OutputInterface::class);

		$output->expects($this->once())
			->method('writeln');

		$user->expects($this->once())
			->method('getUID')
			->willReturn('someUser');

		$form = new Form();
		$form->setId(42);
		$form->setState(0);
		$form->setLockedBy(null);
		$form->setLockedBy(null);
		$form->setHash('abcdefg');
		$form->setTitle('Link');
		$form->setDescription('');
		$form->setOwnerId('someUser');
		$form->setCreated(1646251830);
		$form->setAccess([
			'permitAllUsers' => false,
			'showToAllUsers' => false
		]);
		$form->setExpires(0);
		$form->setIsAnonymous(false);
		$form->setSubmitMultiple(false);
		$form->setAllowEditSubmissions(false);
		$form->setShowExpiration(false);
		$form->setLastUpdated(123456789);
		$form->setSubmissionMessage('Back to website');
		$form->setConfirmationEmailEnabled(false);
		$form->setConfirmationEmailSubject('Thanks');
		$form->setConfirmationEmailBody('Body');
		$form->setConfirmationEmailQuestionId(null);
		$form->setAllowComments(false);
		$form->setColor('#0082c9');

		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with(42)
			->willReturn([
				[
					'id' => 14,
					'formId' => 42,
					'order' => 2,
					'type' => 'multiple',
					'isRequired' => false,
					'text' => 'checkbox',
					'description' => 'huhu',
					'extraSettings' => (object)[],
					'options' => [
						[
							'id' => 35,
							'questionId' => 14,
							'text' => 'ans1'
						]
					]
				]
			]);
		$this->submissionService->expects($this->once())
			->method('getSubmissions')
			->with(42)
			->willReturn([
				[
					'id' => 28,
					'formId' => 42,
					'userId' => 'anyUser',
					'timestamp' => 1651354059,
					'answers' => [
						[
							'id' => 35,
							'submissionId' => 28,
							'questionId' => 14,
							'text' => 'ans1'
						]
					]
				]
			]);

		$this->formMapper->expects($this->once())
			->method('findAllByOwnerId')
			->with('someUser', null, true)
			->willReturn([$form]);

		$any_user = $this->createMock(IUser::class);
		$any_user->expects($this->once())
			->method('getCloudId')
			->willReturn('anyUser@localhost');

		$this->userManager->expects($this->once())
			->method('get')
			->with('anyUser')
			->willReturn($any_user);

		$files = [];
		$exportDestination->expects($this->exactly(2))
			->method('addFileContents')
			->willReturnCallback(function (string $path, string $jsonData) use (&$files): void {
				$files[$path] = $jsonData;
			});
		$this->formsMigrator->export($user, $exportDestination, $output);

		$this->assertJsonStringEqualsJsonString($expectedJson, $files['forms/forms.json']);
		$this->assertJsonStringEqualsJsonString('[]', $files['forms/trash.json']);
	}

	public function testExportLeavesOutFormsOfTeams(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$this->formMapper->method('findAllByOwnerId')->willReturn([
			Form::fromParams(['id' => 1, 'ownerId' => 'someUser', 'teamId' => 'team1']),
			Form::fromParams(['id' => 2, 'ownerId' => 'someUser', 'teamId' => 'team1', 'deletedAt' => 1700000000]),
		]);
		$exportDestination = $this->createMock(IExportDestination::class);
		$exportDestination->expects($this->exactly(2))->method('addFileContents')->with($this->anything(), '[]');

		$this->formsMigrator->export($user, $exportDestination, $this->createMock(OutputInterface::class));
	}

	public function testExportPutsTrashedFormsIntoTheTrashFile(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$live = Form::fromParams(['id' => 1, 'title' => 'Live', 'ownerId' => 'someUser', 'access' => ['permitAllUsers' => false, 'showToAllUsers' => false], 'deletedAt' => null]);
		$trashed = Form::fromParams(['id' => 2, 'title' => 'Trashed', 'ownerId' => 'someUser', 'access' => ['permitAllUsers' => false, 'showToAllUsers' => false], 'deletedAt' => 1700000000]);
		$this->formMapper->method('findAllByOwnerId')->with('someUser', null, true)->willReturn([$live, $trashed]);
		$this->formsService->method('getQuestions')->willReturn([]);
		$this->submissionService->method('getSubmissions')->willReturn([]);

		$files = [];
		$exportDestination = $this->createMock(IExportDestination::class);
		$exportDestination->method('addFileContents')
			->willReturnCallback(function (string $path, string $jsonData) use (&$files): void {
				$files[$path] = json_decode($jsonData, true);
			});
		$this->formsMigrator->export($user, $exportDestination, $this->createMock(OutputInterface::class));

		$this->assertSame(['Live'], array_column($files['forms/forms.json'], 'title'));
		$this->assertArrayNotHasKey('deletedAt', $files['forms/forms.json'][0]);
		$this->assertSame(['Trashed'], array_column($files['forms/trash.json'], 'title'));
		$this->assertSame(1700000000, $files['forms/trash.json'][0]['deletedAt']);
	}

	public function testExportKeepsAnonymousAndMarksUnknownSubmitters(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$form = Form::fromParams(['id' => 1, 'title' => 'Form', 'ownerId' => 'someUser', 'access' => ['permitAllUsers' => false, 'showToAllUsers' => false]]);
		$this->formMapper->method('findAllByOwnerId')->willReturn([$form]);
		$this->formsService->method('getQuestions')->willReturn([]);
		$this->submissionService->method('getSubmissions')->willReturn([
			['id' => 1, 'formId' => 1, 'userId' => 'anon-user-abc', 'timestamp' => 1, 'answers' => []],
			['id' => 2, 'formId' => 1, 'userId' => 'unknown~gone', 'timestamp' => 2, 'answers' => []],
			['id' => 3, 'formId' => 1, 'userId' => 'deletedUser', 'timestamp' => 3, 'answers' => []],
		]);
		$this->userManager->expects($this->once())
			->method('get')
			->with('deletedUser')
			->willReturn(null);

		$files = [];
		$exportDestination = $this->createMock(IExportDestination::class);
		$exportDestination->method('addFileContents')
			->willReturnCallback(function (string $path, string $jsonData) use (&$files): void {
				$files[$path] = json_decode($jsonData, true);
			});
		$this->formsMigrator->export($user, $exportDestination, $this->createMock(OutputInterface::class));

		$this->assertSame(
			['anon-user-abc', 'unknown~gone', 'unknown~deletedUser'],
			array_column($files['forms/forms.json'][0]['submissions'], 'userId'),
		);
	}

	public function testExportHasNoTeamField(): void {
		$form = Form::fromParams(['id' => 1, 'ownerId' => 'someUser', 'teamId' => null, 'accessEnum' => 0]);
		$this->formMapper->method('findAllByOwnerId')->willReturn([$form]);
		$this->formsService->method('getQuestions')->willReturn([]);
		$this->submissionService->method('getSubmissions')->willReturn([]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$files = [];
		$destination = $this->createMock(IExportDestination::class);
		$destination->method('addFileContents')->willReturnCallback(function (string $path, string $content) use (&$files): void {
			$files[$path] = json_decode($content, true);
		});

		$this->formsMigrator->export($user, $destination, $this->createMock(OutputInterface::class));

		$exported = $files['forms/forms.json'][0];
		$this->assertArrayHasKey('title', $exported);
		$this->assertArrayNotHasKey('teamId', $exported);
	}

	public function testExportWrapsFailures(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$this->formMapper->method('findAllByOwnerId')->willThrowException(new \RuntimeException('db down'));

		$this->expectException(UserMigrationException::class);
		$this->expectExceptionMessage('Could not export forms');
		$this->formsMigrator->export($user, $this->createMock(IExportDestination::class), $this->createMock(OutputInterface::class));
	}

	public function testImportPutsTrashedFormsBackIntoTheTrash(): void {
		$form = ['description' => '', 'created' => 1646251830, 'access' => ['permitAllUsers' => false, 'showToAllUsers' => false], 'expires' => 0, 'state' => 0, 'isAnonymous' => false, 'submitMultiple' => false, 'allowEditSubmissions' => false, 'showExpiration' => false, 'lastUpdated' => 123456789, 'questions' => [], 'submissions' => []];
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('pathExists')->with('forms/trash.json')->willReturn(true);
		$importSource->method('getFileContents')->willReturnMap([
			['forms/forms.json', json_encode([['title' => 'Live'] + $form])],
			['forms/trash.json', json_encode([['title' => 'Trashed', 'deletedAt' => 1700000000] + $form])],
		]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$this->formsService->method('generateFormHash')->willReturn('abcdefg');

		$inserted = [];
		$this->formMapper->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(function (Form $form) use (&$inserted): Form {
				$inserted[$form->getTitle()] = $form->getDeletedAt();
				return $form;
			});

		$this->formsMigrator->import($user, $importSource, $this->createMock(OutputInterface::class));

		$this->assertSame(['Live' => null, 'Trashed' => 1700000000], $inserted);
	}

	public static function dataImport() {
		$base = '[{"title":"Link","description":"","created":1646251830,"access":{"permitAllUsers":false,"showToAllUsers":false},"expires":0,"state":0,"lockedBy":null,"lockedUntil":null,"maxSubmissions":null,"isAnonymous":false,"submitMultiple":false,"allowEditSubmissions":false,"showExpiration":false,"lastUpdated":123456789,"submissionMessage":"Thank you!","confirmationEmailEnabled":true,"confirmationEmailSubject":"Thanks","confirmationEmailBody":"Body","confirmationEmailQuestionId":null,"allowComments":false,"questions":[{"id":14,"order":2,"type":"multiple","isRequired":false,"text":"checkbox","description":"huhu","extraSettings":{},"options":[{"text":"ans1"}]}],"submissions":[{"userId":"anyUser@localhost","timestamp":1651354059,"answers":[{"questionId":14,"text":"ans1"}]}]}]';
		$withOpeningDate = json_decode($base, true);
		$withOpeningDate[0]['opens'] = 1700000000;
		$withOpeningDateAfterExpiration = json_decode($base, true);
		$withOpeningDateAfterExpiration[0]['opens'] = 1700003600;
		$withOpeningDateAfterExpiration[0]['expires'] = 1700000000;

		return [
			'exactlyOneOfEach' => [
				'inputJson' => $base,
				'expectedOpens' => 0,
			],
			'withOpeningDate' => [
				'inputJson' => json_encode($withOpeningDate),
				'expectedOpens' => 1700000000,
			],
			'withOpeningDateAfterExpiration' => [
				'inputJson' => json_encode($withOpeningDateAfterExpiration),
				'expectedOpens' => 0,
			],
		];
	}

	/**
	 * @param string $inputJson JsonString to input
	 * @param int $expectedOpens Opening date the imported form is expected to have
	 */
	#[DataProvider('dataImport')]
	public function testImport(string $inputJson, int $expectedOpens) {
		$user = $this->createMock(IUser::class);
		$importSource = $this->createMock(IImportSource::class);
		$output = $this->createMock(OutputInterface::class);

		$importSource->expects($this->once())
			->method('getMigratorVersion')
			->with('forms')
			->willReturn(1);
		$importSource->expects($this->once())
			->method('getFileContents')
			->willReturn($inputJson);

		$user->expects($this->once())
			->method('getUID')
			->willReturn('someUser');

		$this->formsService->expects($this->once())
			->method('generateFormHash')
			->willReturn('abcdefg');

		$this->formMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Form $form) use ($expectedOpens) {
				$this->assertSame($expectedOpens, $form->getOpens());
				$this->assertSame('Thank you!', $form->getSubmissionMessage());
				$this->assertTrue($form->getConfirmationEmailEnabled());
				$this->assertSame('Thanks', $form->getConfirmationEmailSubject());
				$this->assertSame('Body', $form->getConfirmationEmailBody());
				return $form;
			});
		$this->questionMapper->expects($this->once())->method('insert');
		$this->optionMapper->expects($this->once())->method('insert');
		$this->submissionMapper->expects($this->once())->method('insert');
		$this->answerMapper->expects($this->once())->method('insert');

		$this->formsMigrator->import($user, $importSource, $output);
	}

	public function testImportReportsATooLongSubmissionMessage(): void {
		$formData = json_decode(self::dataImport()['exactlyOneOfEach']['inputJson'], true);
		$formData[0]['submissionMessage'] = str_repeat('a', Constants::MAX_STRING_LENGTHS['submissionMessage'] + 1);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn(json_encode($formData));
		$this->formMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn (Form $form): bool => $form->getSubmissionMessage() === null))
			->willReturnArgument(0);
		$output = $this->createMock(OutputInterface::class);
		$output->expects($this->exactly(2))
			->method('writeln')
			->willReturnCallback(function (string $line) use (&$lines): void {
				$lines[] = $line;
			});

		$this->formsMigrator->import($user, $importSource, $output);

		$this->assertSame('Ignoring the too long submission message of form "Link"', $lines[1]);
	}

	public function testImportKeepsTechnicalNames(): void {
		$inputJson = '[{"title":"Names","description":"","created":1646251830,"access":{"permitAllUsers":false,"showToAllUsers":false},"expires":0,"state":0,"isAnonymous":false,"submitMultiple":false,"allowEditSubmissions":false,"showExpiration":false,"lastUpdated":123456789,'
			. '"questions":[{"id":14,"order":1,"type":"multiple","isRequired":false,"text":"Colour?","name":"colour","description":"","extraSettings":{},"options":[{"text":"Red","name":"red"},{"text":"Blue","name":["blue"]},{"text":"Green","name":"' . str_repeat('g', 201) . '"},{"text":"Other","name":"other"},{"text":"Again","name":"red"},{"text":"Upper","name":"Red"}]},'
			. '{"id":15,"order":2,"type":"short","isRequired":false,"text":"Colour again?","name":"colour","description":"","extraSettings":{},"options":[]},'
			. '{"id":16,"order":3,"type":"datepoll","isRequired":false,"text":"When?","name":"Bad Name","description":"","extraSettings":{},"options":[{"text":"2026-01-01","name":"slot"}]}],'
			. '"submissions":[]}]';

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($inputJson);
		$questionNames = [];
		$questionId = 100;
		$this->questionMapper->method('insert')->willReturnCallback(function ($question) use (&$questionNames, &$questionId) {
			$questionNames[] = $question->getName();
			$question->setId($questionId++);
			return $question;
		});
		$names = [];
		$this->optionMapper->method('insert')->willReturnCallback(function ($option) use (&$names) {
			$names[] = $option->getName();
			return $option;
		});

		$this->formsMigrator->import($user, $importSource, $this->createMock(OutputInterface::class));

		$this->assertSame(['colour', '', ''], $questionNames);
		$this->assertSame(['red', null, null, null, null, null, null], $names);
	}

	public function testImportSetsTheOptionOfChoiceAnswers(): void {
		$inputJson = '[{"title":"Options","description":"","created":1646251830,"access":{"permitAllUsers":false,"showToAllUsers":false},"expires":0,"state":0,"isAnonymous":false,"submitMultiple":false,"allowEditSubmissions":false,"showExpiration":false,"lastUpdated":123456789,'
			. '"questions":[{"id":14,"order":1,"type":"multiple","isRequired":false,"text":"Colour?","description":"","extraSettings":{},"options":[{"text":"Red"},{"text":"Blue"}]},{"id":15,"order":2,"type":"short","isRequired":false,"text":"Name?","description":"","extraSettings":{},"options":[]}],'
			. '"submissions":[{"userId":"anyUser@localhost","timestamp":1651354059,"answers":[{"questionId":14,"text":"Blue"},{"questionId":14,"text":"Green"},{"questionId":15,"text":"Blue"}]}]}]';

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($inputJson);
		$questionId = 100;
		$this->questionMapper->method('insert')->willReturnCallback(function ($question) use (&$questionId) {
			$question->setId($questionId++);
			return $question;
		});
		$optionId = 200;
		$this->optionMapper->method('insert')->willReturnCallback(function ($option) use (&$optionId) {
			$option->setId($optionId++);
			return $option;
		});
		$stored = [];
		$this->answerMapper->method('insert')->willReturnCallback(function ($answer) use (&$stored) {
			$stored[] = [$answer->getQuestionId(), $answer->getText(), $answer->getOptionId()];
			return $answer;
		});

		$this->formsMigrator->import($user, $importSource, $this->createMock(OutputInterface::class));

		$this->assertSame([[100, 'Blue', 201], [100, 'Green', null], [101, 'Blue', null]], $stored);
	}

	public function testImportSetsTheOptionOfTheQuestionTheAnswerIsStoredFor(): void {
		$inputJson = '[{"title":"Options","description":"","created":1646251830,"access":{"permitAllUsers":false,"showToAllUsers":false},"expires":0,"state":0,"isAnonymous":false,"submitMultiple":false,"allowEditSubmissions":false,"showExpiration":false,"lastUpdated":123456789,'
			. '"questions":[{"id":14,"order":1,"type":"multiple","isRequired":false,"text":"Colour?","description":"","extraSettings":{},"options":[{"text":"Blue"}]},{"id":14,"order":2,"type":"multiple","isRequired":false,"text":"Colour again?","description":"","extraSettings":{},"options":[{"text":"Blue"}]}],'
			. '"submissions":[{"userId":"anyUser@localhost","timestamp":1651354059,"answers":[{"questionId":14,"text":"Blue"}]}]}]';

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($inputJson);
		$questionId = 100;
		$this->questionMapper->method('insert')->willReturnCallback(function ($question) use (&$questionId) {
			$question->setId($questionId++);
			return $question;
		});
		$optionId = 200;
		$this->optionMapper->method('insert')->willReturnCallback(function ($option) use (&$optionId) {
			$option->setId($optionId++);
			return $option;
		});
		$stored = [];
		$this->answerMapper->method('insert')->willReturnCallback(function ($answer) use (&$stored) {
			$stored[] = [$answer->getQuestionId(), $answer->getOptionId()];
			return $answer;
		});

		$this->formsMigrator->import($user, $importSource, $this->createMock(OutputInterface::class));

		$this->assertSame([[101, 201]], $stored);
	}

	public function testImportSetsTheOptionByItsCorrelationId(): void {
		$inputJson = '[{"title":"Options","description":"","created":1646251830,"access":{"permitAllUsers":false,"showToAllUsers":false},"expires":0,"state":0,"isAnonymous":false,"submitMultiple":false,"allowEditSubmissions":false,"showExpiration":false,"lastUpdated":123456789,'
			. '"questions":[{"id":14,"order":1,"type":"multiple","isRequired":false,"text":"Colour?","description":"","extraSettings":{},"options":[{"text":"Crimson","correlationId":"' . self::o(1) . '"},{"text":"Blue","correlationId":"' . self::o(2) . '"}]}],'
			. '"submissions":[{"userId":"anyUser@localhost","timestamp":1651354059,"answersByKey":{},"answers":['
			. '{"questionId":14,"text":"Red","optionCorrelationId":"' . self::o(1) . '"},{"questionId":14,"text":"Blue"},{"questionId":14,"text":"Gone","optionCorrelationId":"' . self::o(3) . '"}]}]}]';

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($inputJson);
		$this->questionMapper->method('insert')->willReturnCallback(function ($question) {
			$question->setId(100);
			return $question;
		});
		$optionId = 200;
		$this->optionMapper->method('insert')->willReturnCallback(function ($option) use (&$optionId) {
			$option->setId($optionId++);
			return $option;
		});
		$stored = [];
		$this->answerMapper->method('insert')->willReturnCallback(function ($answer) use (&$stored) {
			$stored[] = [$answer->getText(), $answer->getOptionId()];
			return $answer;
		});

		$this->formsMigrator->import($user, $importSource, $this->createMock(OutputInterface::class));

		$this->assertSame([['Red', 200], ['Blue', null], ['Gone', null]], $stored);
	}

	public static function dataImportLinksSubmissionsToLocalUsers(): array {
		return [
			'same cloud id' => ['bob@cloud.example', 'bob'],
			'email address as user id' => ['carol@example.com@cloud.example', 'carol@example.com'],
			'same user id on another server' => ['bob@old.example', 'bob@old.example'],
			'no local user' => ['dave@cloud.example', 'dave@cloud.example'],
			'deleted user' => ['unknown~bob', 'unknown~bob'],
			'anonymous' => ['anon-user-abc', 'anon-user-abc'],
		];
	}

	#[DataProvider('dataImportLinksSubmissionsToLocalUsers')]
	public function testImportLinksSubmissionsToLocalUsers(string $exportedId, string $expectedId): void {
		$inputJson = json_encode([[
			'title' => 'Survey', 'description' => '', 'access' => ['permitAllUsers' => false, 'showToAllUsers' => false], 'expires' => 0, 'isAnonymous' => false,
			'submitMultiple' => false, 'allowEditSubmissions' => false, 'showExpiration' => false, 'questions' => [],
			'submissions' => [['userId' => $exportedId, 'timestamp' => 1, 'answers' => []]],
		]]);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($inputJson);
		$this->userManager->method('get')->willReturnCallback(function (string $userId): ?IUser {
			if (!in_array($userId, ['bob', 'carol@example.com'], true)) {
				return null;
			}
			$localUser = $this->createMock(IUser::class);
			$localUser->method('getUID')->willReturn($userId);
			$localUser->method('getCloudId')->willReturn($userId . '@cloud.example');
			return $localUser;
		});
		$this->submissionMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Submission $submission) use ($expectedId): Submission {
				$this->assertSame($expectedId, $submission->getUserId());
				return $submission;
			});

		$this->formsMigrator->import($user, $importSource, $this->createMock(OutputInterface::class));
	}

	public function testImportSkipsAnswersOfQuestionsNotExported(): void {
		$inputJson = '[{"title":"Link","description":"","created":1646251830,"access":{"permitAllUsers":false,"showToAllUsers":false},"expires":0,"state":0,"isAnonymous":false,"submitMultiple":false,"allowEditSubmissions":false,"showExpiration":false,"lastUpdated":123456789,'
			. '"questions":[{"id":14,"order":1,"type":"short","isRequired":false,"text":"Name?","description":"","extraSettings":{},"options":[]}],'
			. '"submissions":[{"userId":"anyUser@localhost","timestamp":1651354059,"answers":[{"questionId":14,"text":"Ann"},{"questionId":13,"text":"Answer of a deleted question"}]}]}]';

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($inputJson);
		$this->questionMapper->method('insert')->willReturnCallback(function ($question) {
			$question->setId(100);
			return $question;
		});

		$this->answerMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function ($answer) {
				$this->assertSame(100, $answer->getQuestionId());
				return $answer;
			});

		$this->formsMigrator->import($user, $importSource, $this->createMock(OutputInterface::class));
	}

	public static function dataImportMapsOptionsOfGridAndRankingQuestions(): array {
		return [
			'current archive' => [
				'options' => [
					['id' => 11, 'order' => 1, 'text' => 'Row', 'optionType' => 'row'],
					['id' => 12, 'order' => 1, 'text' => 'Yes', 'optionType' => 'column'],
					['id' => 13, 'order' => 2, 'text' => 'No', 'optionType' => 'column'],
				],
				'rankingOptions' => [
					['id' => 21, 'order' => 1, 'text' => 'A', 'optionType' => 'choice'],
					['id' => 22, 'order' => 2, 'text' => 'B', 'optionType' => 'choice'],
				],
				'expectedOptions' => [[1, 'row'], [1, 'column'], [2, 'column'], [1, 'choice'], [2, 'choice']],
				'expectedAnswers' => ['{"500":501}', '{"500":[501,502]}', '{"500":{"501":12,"502":"13"}}', '[504,503]'],
			],
			'archive without option ids, order and type' => [
				'options' => [['text' => 'Row'], ['text' => 'Yes'], ['text' => 'No']],
				'rankingOptions' => [['text' => 'A'], ['text' => 'B']],
				'expectedOptions' => [[null, null], [null, null], [null, null], [null, null], [null, null]],
				'expectedAnswers' => ['{"11":12}', '{"11":[12,13]}', '{"11":{"12":12,"13":"13"}}', '[22,21]'],
			],
		];
	}

	/**
	 * @param list<array<string, mixed>> $options exported options of the grid question
	 * @param list<array<string, mixed>> $rankingOptions exported options of the ranking question
	 * @param list<array{0: ?int, 1: ?string}> $expectedOptions order and type of each imported option
	 * @param list<string> $expectedAnswers texts of the imported answers
	 */
	#[DataProvider('dataImportMapsOptionsOfGridAndRankingQuestions')]
	public function testImportMapsOptionsOfGridAndRankingQuestions(array $options, array $rankingOptions, array $expectedOptions, array $expectedAnswers): void {
		$question = ['isRequired' => false, 'description' => '', 'extraSettings' => []];
		$formData = [[
			'title' => 'Grid', 'description' => '', 'access' => ['permitAllUsers' => false, 'showToAllUsers' => false], 'expires' => 0,
			'isAnonymous' => false, 'submitMultiple' => false, 'allowEditSubmissions' => false, 'showExpiration' => false,
			'questions' => [
				$question + ['id' => 1, 'order' => 1, 'type' => 'grid', 'text' => 'Grid', 'options' => $options],
				$question + ['id' => 2, 'order' => 2, 'type' => 'ranking', 'text' => 'Ranking', 'options' => $rankingOptions],
			],
			'submissions' => [[
				'userId' => 'anyUser@localhost', 'timestamp' => 1651354059,
				'answers' => [
					['questionId' => 1, 'text' => '{"11":12}'],
					['questionId' => 1, 'text' => '{"11":[12,13]}'],
					['questionId' => 1, 'text' => '{"11":{"12":12,"13":"13"}}'],
					['questionId' => 2, 'text' => '[22,21]'],
				],
			]],
		]];

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn(json_encode($formData));
		$questionId = 100;
		$this->questionMapper->method('insert')->willReturnCallback(function ($question) use (&$questionId) {
			$question->setId($questionId++);
			return $question;
		});
		$optionId = 500;
		$insertedOptions = [];
		$this->optionMapper->method('insert')->willReturnCallback(function (Option $option) use (&$optionId, &$insertedOptions) {
			$option->setId($optionId++);
			$insertedOptions[] = [$option->getOrder(), $option->getOptionType()];
			return $option;
		});
		$insertedAnswers = [];
		$this->answerMapper->method('insert')->willReturnCallback(function ($answer) use (&$insertedAnswers) {
			$insertedAnswers[] = $answer->getText();
			return $answer;
		});

		$this->formsMigrator->import($user, $importSource, $this->createMock(OutputInterface::class));

		$this->assertSame($expectedOptions, $insertedOptions);
		$this->assertSame($expectedAnswers, $insertedAnswers);
	}

	public function testImportMapsDatePollSlotIds(): void {
		$question = ['isRequired' => false, 'description' => '', 'extraSettings' => []];
		$formData = [[
			'title' => 'Poll', 'description' => '', 'access' => ['permitAllUsers' => false, 'showToAllUsers' => false], 'expires' => 0,
			'isAnonymous' => false, 'submitMultiple' => false, 'allowEditSubmissions' => false, 'showExpiration' => false,
			'questions' => [
				$question + ['id' => 3, 'order' => 1, 'type' => 'datepoll', 'text' => 'When', 'options' => [
					['id' => 31, 'order' => 1, 'text' => '2026-11-17 10:00', 'optionType' => 'choice'],
					['id' => 32, 'order' => 2, 'text' => '2026-11-17 14:00', 'optionType' => 'choice'],
				]],
			],
			'submissions' => [[
				'userId' => 'anyUser@localhost', 'timestamp' => 1651354059,
				'answers' => [
					['questionId' => 3, 'text' => '{"31":"yes","32":"maybe"}'],
				],
			]],
		]];

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn(json_encode($formData));
		$questionId = 100;
		$this->questionMapper->method('insert')->willReturnCallback(function ($question) use (&$questionId) {
			$question->setId($questionId++);
			return $question;
		});
		$optionId = 500;
		$this->optionMapper->method('insert')->willReturnCallback(function (Option $option) use (&$optionId) {
			$option->setId($optionId++);
			return $option;
		});
		$insertedAnswers = [];
		$this->answerMapper->method('insert')->willReturnCallback(function ($answer) use (&$insertedAnswers) {
			$insertedAnswers[] = $answer->getText();
			return $answer;
		});

		$this->formsMigrator->import($user, $importSource, $this->createMock(OutputInterface::class));

		$this->assertSame(['{"500":"yes","501":"maybe"}'], $insertedAnswers);
	}

	public function testImportKeepsJumpsWithinTheForm(): void {
		$inputJson = '[{"title":"Link","description":"","created":1646251830,"access":{"permitAllUsers":false,"showToAllUsers":false},"expires":0,"state":0,"isAnonymous":false,"submitMultiple":false,"allowEditSubmissions":false,"showExpiration":false,"lastUpdated":123456789,'
			. '"questions":[{"id":14,"correlationId":"00000000-0000-7000-8000-000000000014","order":1,"type":"multiple_unique","isRequired":false,"text":"Pet?","description":"","extraSettings":{"goTo":[{"option":"00000000-0000-7000-8001-000000000035","target":"00000000-0000-7000-8000-000000000015"},{"option":"00000000-0000-7000-8001-000000000036","target":"00000000-0000-7000-8000-000000000015"}],"next":"submit"},"options":[{"id":35,"correlationId":"00000000-0000-7000-8001-000000000035","text":"Yes"},{"text":"No"}]},'
			. '{"id":15,"correlationId":"00000000-0000-7000-8000-000000000015","order":2,"type":"short","isRequired":false,"text":"Which?","description":"","extraSettings":{},"options":[]}],'
			. '"submissions":[]}]';

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($inputJson);
		$questionIds = [100, 101];
		$this->questionMapper->method('insert')->willReturnCallback(function ($question) use (&$questionIds) {
			$question->setId(array_shift($questionIds));
			return $question;
		});
		$optionIds = [500, 501];
		$this->optionMapper->method('insert')->willReturnCallback(function ($option) use (&$optionIds) {
			$option->setId(array_shift($optionIds));
			return $option;
		});

		$this->questionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn ($question) => $question->getId() === 100
				&& $question->getExtraSettings() === ['goTo' => [['option' => self::o(35), 'target' => self::q(15)]]]));

		$this->formsMigrator->import($user, $importSource, $this->createMock(OutputInterface::class));
	}

	public function testImportDropsJumpsForOptionsOfOtherQuestions(): void {
		$inputJson = '[{"title":"Link","description":"","created":1646251830,"access":{"permitAllUsers":false,"showToAllUsers":false},"expires":0,"state":0,"isAnonymous":false,"submitMultiple":false,"allowEditSubmissions":false,"showExpiration":false,"lastUpdated":123456789,'
			. '"questions":[{"id":14,"correlationId":"00000000-0000-7000-8000-000000000014","order":1,"type":"multiple_unique","isRequired":false,"text":"Pet?","description":"","extraSettings":{"goTo":[{"option":"00000000-0000-7000-8001-000000000035","target":"submit"},{"option":"00000000-0000-7000-8001-000000000036","target":"submit"}]},"options":[{"id":35,"correlationId":"00000000-0000-7000-8001-000000000035","text":"Yes"}]},'
			. '{"id":15,"correlationId":"00000000-0000-7000-8000-000000000015","order":2,"type":"multiple_unique","isRequired":false,"text":"Which?","description":"","extraSettings":{},"options":[{"id":36,"correlationId":"00000000-0000-7000-8001-000000000036","text":"Cat"}]}],'
			. '"submissions":[]}]';

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($inputJson);
		$questionIds = [100, 101];
		$this->questionMapper->method('insert')->willReturnCallback(function ($question) use (&$questionIds) {
			$question->setId(array_shift($questionIds));
			return $question;
		});
		$optionIds = [500, 501];
		$this->optionMapper->method('insert')->willReturnCallback(function ($option) use (&$optionIds) {
			$option->setId(array_shift($optionIds));
			return $option;
		});

		$this->questionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn ($question) => $question->getId() === 100
				&& $question->getExtraSettings() === ['goTo' => [['option' => self::o(35), 'target' => 'submit']]]));

		$this->formsMigrator->import($user, $importSource, $this->createMock(OutputInterface::class));
	}

	public function testImportDetectsTheMediaType(): void {
		$inputJson = '[{"title":"Link","description":"","created":1646251830,"access":{"permitAllUsers":false,"showToAllUsers":false},"expires":0,"state":0,"isAnonymous":false,"submitMultiple":false,"allowEditSubmissions":false,"showExpiration":false,"lastUpdated":123456789,'
			. '"questions":[{"id":14,"order":1,"type":"content","isRequired":false,"text":"Look","description":"","extraSettings":{"media":{"url":"https://other.example.com/s/Ab12Cd34","alt":null,"type":"image"}},"options":[]}],'
			. '"submissions":[]}]';
		$imported = ['media' => ['url' => 'https://other.example.com/s/Ab12Cd34', 'alt' => null, 'type' => 'image']];
		$detected = ['media' => ['url' => 'https://other.example.com/s/Ab12Cd34', 'alt' => null, 'type' => null]];

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($inputJson);
		$mediaService = $this->createMock(MediaService::class);
		$mediaService->expects($this->once())->method('withDetectedType')->with($imported)->willReturn($detected);
		$this->questionMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn ($question) => $question->getExtraSettings() === $detected))
			->willReturnArgument(0);

		$migrator = $this->createMigrator($mediaService, $this->configService);
		$migrator->import($user, $importSource, $this->createMock(OutputInterface::class));
	}

	public static function dataImportKeepsOnlyAValidHeaderImage(): array {
		return [
			'valid' => [true, ['url' => 'https://cloud.example.com/s/Ab12Cd34', 'alt' => 'Our team']],
			'invalid' => [false, null],
		];
	}

	/**
	 * @dataProvider dataImportKeepsOnlyAValidHeaderImage
	 */
	public function testImportKeepsOnlyAValidHeaderImage(bool $valid, ?array $expected): void {
		$headerImage = ['url' => 'https://cloud.example.com/s/Ab12Cd34', 'alt' => 'Our team'];
		$inputJson = '[{"title":"Li\u001bnk","description":"","created":1646251830,"access":{"permitAllUsers":false,"showToAllUsers":false},"expires":0,"state":0,"isAnonymous":false,"submitMultiple":false,"allowEditSubmissions":false,"showExpiration":false,"lastUpdated":123456789,'
			. '"headerImage":' . json_encode($headerImage) . ',"questions":[],"submissions":[]}]';

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($inputJson);
		$mediaService = $this->createMock(MediaService::class);
		$mediaService->expects($this->once())->method('isHeaderImageValid')->with($headerImage)->willReturn($valid);
		$this->formMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn ($form) => $form->getHeaderImage() === $expected))
			->willReturnArgument(0);
		$lines = [];
		$output = $this->createMock(OutputInterface::class);
		$output->method('writeln')->willReturnCallback(function (string $line) use (&$lines): void {
			$lines[] = $line;
		});

		$migrator = $this->createMigrator($mediaService, $this->configService);
		$migrator->import($user, $importSource, $output);

		$this->assertSame(!$valid, in_array('Ignoring the header image of form "Link"', $lines, true));
	}

	public static function dataImportKeepsALibraryImageOnlyIfTheInstanceHasIt(): array {
		return [
			'shipped' => ['nextcloud-party.webp', true],
			'hidden shipped' => ['nextcloud-wedding.webp', false],
			'uploaded' => ['team.png', true],
			'missing' => ['board.png', false],
		];
	}

	#[DataProvider('dataImportKeepsALibraryImageOnlyIfTheInstanceHasIt')]
	public function testImportKeepsALibraryImageOnlyIfTheInstanceHasIt(string $name, bool $kept): void {
		$headerImage = ['library' => $name, 'alt' => 'Our team'];
		$inputJson = '[{"title":"Library","description":"","created":1646251830,"access":{"permitAllUsers":false,"showToAllUsers":false},"expires":0,"state":0,"isAnonymous":false,"submitMultiple":false,"allowEditSubmissions":false,"showExpiration":false,"lastUpdated":123456789,'
			. '"headerImage":' . json_encode($headerImage) . ',"questions":[],"submissions":[]}]';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($inputJson);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('getFile')->willReturnCallback(fn (string $file): ISimpleFile => $file === 'team.png'
			? $this->createMock(ISimpleFile::class)
			: throw new NotFoundException());
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->with('headers')->willReturn($folder);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueArray')->willReturn(['nextcloud-wedding.webp']);
		$appConfig->method('getAppValueBool')->willReturnArgument(1);
		$headerImageService = new HeaderImageService($l10n, $appData, $appConfig, $this->createMock(IDBConnection::class));
		$mediaService = new MediaService(
			$this->createMock(IShareManager::class),
			$this->createMock(ITrustedDomainHelper::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(IThrottler::class),
			$this->createMock(IRequest::class),
			$this->createMock(IPreview::class),
			$headerImageService,
			$this->createMock(\OCA\Forms\Helper\FilePathHelper::class),
		);
		$this->formMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn ($form) => $form->getHeaderImage() === ($kept ? $headerImage : null)))
			->willReturnArgument(0);

		$migrator = $this->createMigrator($mediaService, $this->configService);
		$migrator->import($user, $importSource, $this->createMock(OutputInterface::class));
	}

	public function testImportKeepsTheMediaOfOptions(): void {
		$inputJson = '[{"title":"Link","description":"","created":1646251830,"access":{"permitAllUsers":false,"showToAllUsers":false},"expires":0,"state":0,"isAnonymous":false,"submitMultiple":false,"allowEditSubmissions":false,"showExpiration":false,"lastUpdated":123456789,'
			. '"questions":[{"id":14,"order":1,"type":"multiple_unique","isRequired":false,"text":"Pet?","description":"","extraSettings":{},"options":[{"id":35,"text":"Cat","media":{"url":"https://cloud.example/s/Ab12Cd34","alt":"A cat","type":"image"}},{"id":36,"text":"Dog","media":null}]}],'
			. '"submissions":[]}]';

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($inputJson);
		$this->questionMapper->method('insert')->willReturnArgument(0);
		$media = [];
		$this->optionMapper->method('insert')->willReturnCallback(function ($option) use (&$media) {
			$media[$option->getText()] = $option->getMedia();
			return $option;
		});

		$this->formsMigrator->import($user, $importSource, $this->createMock(OutputInterface::class));

		$this->assertSame(['Cat' => ['url' => 'https://cloud.example/s/Ab12Cd34', 'alt' => 'A cat', 'type' => 'image'], 'Dog' => null], $media);
	}

	public static function dataImportDropsInvalidQuestionMedia(): array {
		return [
			'address no string' => [['url' => 5]],
			'unknown key' => [['url' => 'https://cloud.example/s/Ab12Cd34', 'size' => 3]],
			'script address' => [['url' => 'javascript:alert(1)']],
			'not an object' => ['https://cloud.example/s/Ab12Cd34'],
		];
	}

	/**
	 * @dataProvider dataImportDropsInvalidQuestionMedia
	 */
	public function testImportDropsInvalidQuestionMedia(mixed $media): void {
		$inputJson = json_encode([[
			'title' => 'Link', 'description' => '', 'created' => 1646251830, 'access' => ['permitAllUsers' => false, 'showToAllUsers' => false],
			'expires' => 0, 'state' => 0, 'isAnonymous' => false, 'submitMultiple' => false, 'allowEditSubmissions' => false, 'showExpiration' => false, 'lastUpdated' => 123456789,
			'questions' => [['id' => 14, 'order' => 1, 'type' => 'short', 'isRequired' => false, 'text' => 'Name?', 'description' => '', 'extraSettings' => ['media' => $media, 'validationType' => 'text'], 'options' => []]],
			'submissions' => [],
		]]);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($inputJson);
		$this->questionMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn ($question) => $question->getExtraSettings() === ['validationType' => 'text']))
			->willReturnArgument(0);

		$this->formsMigrator->import($user, $importSource, $this->createMock(OutputInterface::class));
	}

	public static function dataImportDropsInvalidOptionMedia(): array {
		return [
			'address no string' => ['multiple_unique', ['url' => 5]],
			'unknown key' => ['multiple_unique', ['url' => 'https://cloud.example/s/Ab12Cd34', 'size' => 3]],
			'script address' => ['multiple', ['url' => 'javascript:alert(1)']],
			'dropdown option' => ['dropdown', ['url' => 'https://cloud.example/s/Ab12Cd34']],
		];
	}

	/**
	 * @dataProvider dataImportDropsInvalidOptionMedia
	 */
	public function testImportDropsInvalidOptionMedia(string $type, array $media): void {
		$inputJson = json_encode([[
			'title' => 'Link', 'description' => '', 'created' => 1646251830, 'access' => ['permitAllUsers' => false, 'showToAllUsers' => false],
			'expires' => 0, 'state' => 0, 'isAnonymous' => false, 'submitMultiple' => false, 'allowEditSubmissions' => false, 'showExpiration' => false, 'lastUpdated' => 123456789,
			'questions' => [['id' => 14, 'order' => 1, 'type' => $type, 'isRequired' => false, 'text' => 'Pet?', 'description' => '', 'extraSettings' => [], 'options' => [['id' => 35, 'text' => 'Cat', 'media' => $media]]]],
			'submissions' => [],
		]]);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($inputJson);
		$this->questionMapper->method('insert')->willReturnArgument(0);
		$this->optionMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn ($option) => $option->getMedia() === null))
			->willReturnArgument(0);

		$this->formsMigrator->import($user, $importSource, $this->createMock(OutputInterface::class));
	}

	public function testImportSkipsFormsWhenUserMayNotCreateForms(): void {
		$user = $this->createMock(IUser::class);
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->expects($this->never())->method('getFileContents');

		$configService = $this->createMock(ConfigService::class);
		$configService->expects($this->once())
			->method('canCreateForms')
			->with($user)
			->willReturn(false);
		$this->formMapper->expects($this->never())->method('insert');

		$migrator = $this->createMigrator($this->mediaService, $configService);
		$migrator->import($user, $importSource, $this->createMock(OutputInterface::class));
	}

	public function testImportKeepsValidUniqueLowercaseCorrelationIds(): void {
		$inputJson = '[{"title":"Link","description":"","created":1646251830,"access":{"permitAllUsers":false,"showToAllUsers":false},"expires":0,"state":0,"isAnonymous":false,"submitMultiple":false,"allowEditSubmissions":false,"showExpiration":false,"lastUpdated":123456789,'
			. '"questions":[{"id":14,"correlationId":"01936b7e-0000-7000-8000-000000000001","order":1,"type":"multiple","isRequired":false,"text":"Pet?","description":"","extraSettings":{},"options":[{"id":35,"correlationId":"01936b7e-0000-7000-8000-000000000011","text":"Cat"},{"id":36,"correlationId":"no uuid","text":"Dog"},{"id":37,"correlationId":"00000000-0000-0000-0000-000000000000","text":"Bird"},{"id":38,"correlationId":"01936b7e-0000-7000-8000-000000000001","text":"Fish"}]},'
			. '{"id":15,"correlationId":"01936B7E-0000-7000-8000-00000000000A","order":2,"type":"short","isRequired":false,"text":"Name?","description":"","extraSettings":{},"options":[]}],'
			. '"submissions":[]}]';
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn($inputJson);

		$questionIds = [];
		$this->questionMapper->method('insert')->willReturnCallback(function (Question $question) use (&$questionIds) {
			$questionIds[] = $question->getCorrelationId();
			$question->setId(count($questionIds));
			return $question;
		});
		$optionIds = [];
		$this->optionMapper->method('insert')->willReturnCallback(function (Option $option) use (&$optionIds) {
			$optionIds[] = $option->getCorrelationId();
			$option->setId(count($optionIds));
			return $option;
		});

		$this->formsMigrator->import($user, $importSource, $this->createMock(OutputInterface::class));

		$this->assertSame(['01936b7e-0000-7000-8000-000000000001', null], $questionIds);
		$this->assertSame(['01936b7e-0000-7000-8000-000000000011', null, null, null], $optionIds);
	}

	public function testImport_NoVersion() {
		$user = $this->createMock(IUser::class);
		$importSource = $this->createMock(IImportSource::class);
		$output = $this->createMock(OutputInterface::class);

		$importSource->expects($this->once())
			->method('getMigratorVersion')
			->with('forms')
			->willReturn(null);
		$output->expects($this->once())
			->method('writeln');
		$importSource->expects($this->never())
			->method('getFileContents');

		$this->formsMigrator->import($user, $importSource, $output);
	}

	public function testGetId() {
		$this->assertEquals('forms', $this->formsMigrator->getId());
	}

	public function testGetDisplayName() {
		$this->l10n->expects($this->once())
			->method('t')
			->with('Forms')
			->willReturn('Translated Forms');
		$this->assertEquals('Translated Forms', $this->formsMigrator->getDisplayName());
	}

	public function testGetDescription() {
		$this->l10n->expects($this->once())
			->method('t')
			->with('Forms including questions and submissions')
			->willReturn('Translated Description');
		$this->assertEquals('Translated Description', $this->formsMigrator->getDescription());
	}

	public function testGetVersion() {
		$this->assertEquals(1, $this->formsMigrator->getVersion());
	}

	public static function dataCanImport() {
		return [
			'goodVersion' => [
				'version' => 1,
				'expected' => true
			],
			'badVersion' => [
				'version' => 2,
				'expected' => false
			],
		];
	}

	/**
	 * @dataProvider dataCanImport
	 *
	 * @param int $version Version to import
	 * @param bool $expected Expected boolean result
	 */
	public function testCanImport(int $version, bool $expected) {
		$importSource = $this->createMock(IImportSource::class);
		$importSource->expects($this->once())
			->method('getMigratorVersion')
			->willReturn($version);

		$this->assertEquals($expected, $this->formsMigrator->canImport($importSource));
	}
}
