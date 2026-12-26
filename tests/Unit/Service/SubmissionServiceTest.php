<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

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
use OCA\Forms\Db\UploadedFileMapper;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\SubmissionService;
use OCA\Forms\Tests\Unit\UserFolderMockTrait;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Config\IUserConfig;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Mail\IEmailValidator;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class SubmissionServiceTest extends TestCase {
	use UserFolderMockTrait;

	private SubmissionService $submissionService;
	private FormMapper|MockObject $formMapper;
	private QuestionMapper|MockObject $questionMapper;
	private SubmissionMapper|MockObject $submissionMapper;
	private AnswerMapper|MockObject $answerMapper;
	private IRootFolder|MockObject $storage;
	private IConfig|MockObject $config;
	private IL10N|MockObject $l10n;
	private LoggerInterface|MockObject $logger;
	private IUserManager|MockObject $userManager;
	private IEmailValidator|MockObject $emailValidator;
	private ITempManager|MockObject $tempManager;
	private FormsService|MockObject $formsService;
	private IURLGenerator|MockObject $urlGenerator;
	private UploadedFileMapper|MockObject $uploadedFileMapper;
	private OptionMapper|MockObject $optionMapper;
	private IUserConfig|MockObject $userConfig;

	public function setUp(): void {
		parent::setUp();
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->questionMapper = $this->createMock(QuestionMapper::class);
		$this->submissionMapper = $this->createMock(SubmissionMapper::class);
		$this->answerMapper = $this->createMock(AnswerMapper::class);
		$this->storage = $this->createMock(IRootFolder::class);
		$this->config = $this->createMock(IConfig::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->emailValidator = $this->getMockBuilder(IEmailValidator::class)->getMock();
		$this->userManager = $this->createMock(IUserManager::class);
		$userSession = $this->createMock(IUserSession::class);
		$this->tempManager = $this->createMock(ITempManager::class);
		$this->userConfig = $this->createMock(IUserConfig::class);

		$user = $this->createMock(IUser::class);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('currentUser');
		$userSession->expects($this->once())
			->method('getUser')
			->willReturn($user);

		$this->l10n->expects($this->any())
			->method('t')
			->will($this->returnCallback(fn (string $identity) => $identity));

		$this->formsService = $this->createMock(FormsService::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->uploadedFileMapper = $this->createMock(UploadedFileMapper::class);

		$this->optionMapper = $this->createMock(OptionMapper::class);

		$this->submissionService = new SubmissionService(
			$this->questionMapper,
			$this->submissionMapper,
			$this->answerMapper,
			$this->uploadedFileMapper,
			$this->storage,
			$this->config,
			$this->l10n,
			$this->logger,
			$this->userManager,
			$userSession,
			$this->tempManager,
			$this->formsService,
			$this->urlGenerator,
			$this->optionMapper,
			$this->emailValidator,
			$this->userConfig,
		);
	}

	public function testGetSubmissions() {
		$submission_1 = new Submission();
		$submission_1->setId(42);
		$submission_1->setFormId(5);
		$submission_1->setUserId('someUser');
		$submission_1->setTimestamp(123456);
		$answer_1 = new Answer();
		$answer_1->setId(35);
		$answer_1->setSubmissionId(42);
		$answer_1->setQuestionId(422);
		$answer_1->setText('Just some Text');
		$answer_2 = new Answer();
		$answer_2->setId(36);
		$answer_2->setSubmissionId(42);
		$answer_2->setQuestionId(423);
		$answer_2->setText('Just some more Text');

		$submission_2 = new Submission();
		$submission_2->setId(43);
		$submission_2->setFormId(5);
		$submission_2->setUserId('someOtherUser');
		$submission_2->setTimestamp(1234);

		$question_1 = new Question();
		$question_1->setId(422);
		$question_1->setFormId(5);
		$question_1->setOrder(1);

		$question_2 = new Question();
		$question_2->setId(423);
		$question_2->setFormId(5);
		$question_2->setOrder(2);

		$this->submissionMapper->expects($this->any())
			->method('findByForm')
			->willReturnCallback(function ($formId, $userId = null) use ($submission_1, $submission_2) {
				if ($userId === 'someOtherUser') {
					return [$submission_2];
				}

				return [$submission_1, $submission_2];
			});

		$this->answerMapper->expects($this->any())
			->method('findBySubmissions')
			->willReturnCallback(function (array $submissionIds) use ($answer_1, $answer_2) {
				if (in_array(42, $submissionIds, true)) {
					return [$answer_1, $answer_2];
				}
				return [];
			});

		$this->questionMapper->expects($this->any())
			->method('findByForm')
			->with(5)
			->willReturn([$question_1, $question_2]);

		$expected = [
			[
				'id' => 42,
				'formId' => 5,
				'userId' => 'someUser',
				'timestamp' => 123456,
				'answers' => [
					[
						'id' => 35,
						'submissionId' => 42,
						'questionId' => 422,
						'text' => 'Just some Text',
						'fileId' => null,
					],
					[
						'id' => 36,
						'submissionId' => 42,
						'questionId' => 423,
						'text' => 'Just some more Text',
						'fileId' => null,
					]
				]
			],
			[
				'id' => 43,
				'formId' => 5,
				'userId' => 'someOtherUser',
				'timestamp' => 1234,
				'answers' => []
			]
		];

		// All submissions
		$this->assertEquals($expected, $this->submissionService->getSubmissions(5));
		// Only submissions for a single user
		$this->assertEquals([$expected[1]], $this->submissionService->getSubmissions(5, 'someOtherUser'));
	}

	public function testGetSubmissionsReturnsEmptyListWithoutSubmissions(): void {
		$this->submissionMapper->expects($this->once())
			->method('findByForm')
			->willThrowException(new DoesNotExistException('none'));

		$this->assertSame([], $this->submissionService->getSubmissions(5));
	}

	public function testGetSubmissionsPassesOnDatabaseErrors(): void {
		$this->submissionMapper->expects($this->once())
			->method('findByForm')
			->willThrowException(new \RuntimeException('database down'));

		$this->expectException(\RuntimeException::class);
		$this->submissionService->getSubmissions(5);
	}

	public function testGetSubmissionPassesOnDatabaseErrorsOfAnswers(): void {
		$submission = new Submission();
		$submission->setId(42);
		$submission->setFormId(5);
		$submission->setUserId('someUser');
		$submission->setTimestamp(123456);
		$this->submissionMapper->method('findById')->willReturn($submission);
		$this->questionMapper->method('findByForm')->willReturn([]);
		$this->answerMapper->expects($this->once())
			->method('findBySubmission')
			->willThrowException(new \RuntimeException('database down'));

		$this->expectException(\RuntimeException::class);
		$this->submissionService->getSubmission(42);
	}

	public function testGetSubmission() {
		$submission_1 = new Submission();
		$submission_1->setId(42);
		$submission_1->setFormId(5);
		$submission_1->setUserId('someUser');
		$submission_1->setTimestamp(123456);
		$answer_1 = new Answer();
		$answer_1->setId(35);
		$answer_1->setSubmissionId(42);
		$answer_1->setQuestionId(422);
		$answer_1->setText('Just some Text');
		$answer_2 = new Answer();
		$answer_2->setId(36);
		$answer_2->setSubmissionId(42);
		$answer_2->setQuestionId(423);
		$answer_2->setText('Just some more Text');

		$question_1 = new Question();
		$question_1->setId(422);
		$question_1->setFormId(5);
		$question_1->setOrder(1);

		$question_2 = new Question();
		$question_2->setId(423);
		$question_2->setFormId(5);
		$question_2->setOrder(2);

		$this->submissionMapper->expects($this->once())
			->method('findById')
			->with(42)
			->willReturn($submission_1);

		$this->answerMapper->expects($this->any())
			->method('findBySubmission')
			->willReturnMap([
				[42, [$answer_1, $answer_2]]
			]);

		$this->questionMapper->expects($this->any())
			->method('findByForm')
			->with(5)
			->willReturn([$question_1, $question_2]);

		$expected = [
			'id' => 42,
			'formId' => 5,
			'userId' => 'someUser',
			'timestamp' => 123456,
			'answers' => [
				[
					'id' => 35,
					'submissionId' => 42,
					'questionId' => 422,
					'text' => 'Just some Text',
					'fileId' => null,
				],
				[
					'id' => 36,
					'submissionId' => 42,
					'questionId' => 423,
					'text' => 'Just some more Text',
					'fileId' => null,
				]
			]
		];

		$this->assertEquals($expected, $this->submissionService->getSubmission(42));
	}

	public function testGetSubmissionNotFound() {
		$this->submissionMapper->expects($this->once())
			->method('findById')
			->with(999)
			->willThrowException(new DoesNotExistException('Submission not found'));

		$this->assertNull($this->submissionService->getSubmission(999));
	}

	public static function dataWriteFileToCloud() {
		return [
			'rootFolder' => ['Some nice Form Title', '', Folder::class, 'csv', 'Some nice Form Title (responses).csv', false],
			'subFolder' => ['Some nice Form Title', '/folder path', Folder::class, 'csv', 'Some nice Form Title (responses).csv', false],
			'csv-file' => ['Some nice Form Title', '/fileName.csv', File::class, 'csv', 'fileName.csv', true],
			'invalidFormTitle' => ['Form 1 / 2', '', Folder::class, 'csv', 'Form 1 - 2 (responses).csv', false],
		];
	}

	/**
	 * @dataProvider dataWriteFileToCloud
	 *
	 * @param string $formTitle Given form title
	 * @param string $path Selected user-path (from frontend)
	 * @param string $pathClass Type of $path - Folder or File
	 * @param string $pathExtension Extension of the given file within path
	 * @param string $expectedFileName
	 * @param bool $fileExists If the file to write into does exist already.
	 */
	public function testWriteFileToCloud(string $formTitle, string $path, string $pathClass, string $pathExtension, string $expectedFileName, bool $fileExists) {
		// Simple default Form Data here, details are tested in testGetSubmissionsCsv
		$dataExpectation = $this->setUpSimpleCsvTest($formTitle);

		$fileNode = $this->createMock(File::class);
		$fileNode->expects($this->once())
			->method('putContent')
			->with($dataExpectation);

		$fileNode->expects($this->once())
			->method('getContent')
			->willReturn('');

		$folderNode = $this->createMock(Folder::class);
		if ($fileExists) {
			$folderNode->expects($this->once())
				->method('get')
				->with($expectedFileName)
				->willReturn($fileNode);
		} else {
			$folderNode->expects($this->exactly(2))
				->method('get')
				->with($expectedFileName)
				->will($this->onConsecutiveCalls(
					$this->throwException(new NotFoundException('File not found')),
					$fileNode
				));
			$folderNode->expects($this->once())
				->method('newFile')
				->with($expectedFileName);
		}

		if ($pathClass === File::class) {
			$pathNode = $this->createMock(File::class);
			$pathNode->expects($this->once())
				->method('getExtension')
				->willReturn($pathExtension);
			$pathNode->expects($this->any())
				->method('getName')
				->willReturn($expectedFileName);
			$pathNode->expects($this->once())
				->method('getParent')
				->willReturn($folderNode);
		} elseif ($pathClass === Folder::class) {
			$pathNode = $folderNode;
		}

		$userFolder = $this->createUserFolderMock();
		$userFolder->expects($this->once())
			->method('get')
			->with($path)
			->willReturn($pathNode);
		$this->storage->expects($this->once())
			->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		$this->tempManager->expects($this->once())
			->method('getTemporaryFile')
			->willReturn('/tmp/abcdefg.csv');

		$form = $this->formMapper->findByHash('abcdefg');

		$this->formsService->expects($this->once())
			->method('getFileName')
			->with($form, $pathExtension)
			->willReturn($expectedFileName);

		$this->submissionService->writeFileToCloud($form, $path, 'csv');
	}

	public function testWriteFileToCloudUsesOwnerIdZero(): void {
		$userFolder = $this->createUserFolderMock();
		$userFolder->expects($this->once())
			->method('get')
			->with('export')
			->willThrowException(new NotFoundException());
		$this->storage->expects($this->once())
			->method('getUserFolder')
			->with('0')
			->willReturn($userFolder);

		$form = $this->formMapper->findByHash('abcdefg');

		$this->expectException(NotFoundException::class);
		$this->submissionService->writeFileToCloud($form, 'export', 'csv', '0');
	}

	public function testWriteFileToCloudThrowsExceptionOnInvalidFormat() {
		$form = $this->formMapper->findByHash('abcdefg');

		$this->expectException(\InvalidArgumentException::class);
		$this->submissionService->writeFileToCloud($form, '', 'invalid');
	}

	// Data for SubmissionCsv
	public static function dataGetSubmissionsData() {
		return [
			'two-basic-submissions' => [
				// Questions
				[
					['id' => 1, 'text' => 'Question 1'],
					['id' => 2, 'text' => 'Question 2'],
				],
				// Array of Submissions incl. Answers
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 1, 'text' => 'Q1A1'],
							['questionId' => 2, 'text' => 'Q2A1']
						]
					],
					[
						'id' => 2,
						'userId' => 'user2',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 1, 'text' => 'Q1A2'],
							['questionId' => 2, 'text' => 'Q2A2']
						]
					],
				],
				// Expected CSV-Result
				'
				"Submission ID","User ID","User display name","Timestamp","Question 1","Question 2"
				"submission_id","user_id","user_display_name","timestamp","question-id-1","question-id-2"
				"2","user2","User 2","1973-11-29T22:33:09+01:00","Q1A2","Q2A2"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","Q1A1","Q2A1"
				'
			],
			'checkbox-multi-answers' => [
				// Questions
				[
					['id' => 1, 'type' => 'multiple', 'text' => 'Question 1']
				],
				// Array of Submissions incl. Answers
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 1, 'text' => 'Q1A1'],
							['questionId' => 1, 'text' => 'Q1A2'],
							['questionId' => 1, 'text' => 'Q1A3'],
						]
					],
				],
				// Expected CSV-Result
				'
				"Submission ID","User ID","User display name","Timestamp","Question 1"
				"submission_id","user_id","user_display_name","timestamp","question-id-1"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","Q1A1; Q1A2; Q1A3"
				'
			],
			'grid-checkbox-multi-answers' => [
				// Questions
				[
					['id' => 1, 'type' => 'grid', 'text' => 'Question 1', 'extraSettings' => ['questionType' => 'checkbox'],  'options' => [
						['id' => 2, 'text' => 'Option 2', 'optionType' => 'row'],
						['id' => 3, 'text' => 'Option 3', 'optionType' => 'row'],
						['id' => 55, 'text' => 'Option 55', 'optionType' => 'column'],
						['id' => 56, 'text' => 'Option 56', 'optionType' => 'column'],
					]]
				],
				// Array of Submissions incl. Answers
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 1, 'text' => '{"2":["55"],"3":["56"]}'],
						]
					],
				],
				// Expected CSV-Result
				'
				"Submission ID","User ID","User display name","Timestamp","Question 1 (Option 2)","Question 1 (Option 3)"
				"submission_id","user_id","user_display_name","timestamp","question-id-1-2","question-id-1-3"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","Option 55","Option 56"
				'
			],
			'grid-number-empty-row' => [
				// Questions
				[
					['id' => 1, 'type' => 'grid', 'text' => 'Question 1', 'extraSettings' => ['questionType' => 'number'], 'options' => [
						['id' => 2, 'text' => 'A1', 'optionType' => 'row'],
						['id' => 3, 'text' => 'A2', 'optionType' => 'row'],
						['id' => 4, 'text' => 'A3', 'optionType' => 'row'],
						['id' => 55, 'text' => 'N0', 'optionType' => 'column'],
						['id' => 56, 'text' => 'N1', 'optionType' => 'column'],
						['id' => 57, 'text' => 'N2', 'optionType' => 'column'],
					]],
					['id' => 9, 'type' => 'short', 'text' => 'Question 2'],
				],
				// Array of Submissions incl. Answers
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 1, 'text' => '{"2":{"55":2,"57":1},"4":{"56":4}}'],
							['questionId' => 9, 'text' => 'after'],
						]
					],
				],
				// Expected CSV-Result
				'
				"Submission ID","User ID","User display name","Timestamp","Question 1 (A1 - N0)","Question 1 (A1 - N1)","Question 1 (A1 - N2)","Question 1 (A2 - N0)","Question 1 (A2 - N1)","Question 1 (A2 - N2)","Question 1 (A3 - N0)","Question 1 (A3 - N1)","Question 1 (A3 - N2)","Question 2"
				"submission_id","user_id","user_display_name","timestamp","question-id-1-2-55","question-id-1-2-56","question-id-1-2-57","question-id-1-3-55","question-id-1-3-56","question-id-1-3-57","question-id-1-4-55","question-id-1-4-56","question-id-1-4-57","question-id-9"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","2","","1","","","","","4","","after"
				'
			],
			'grid-number-zero' => [
				// Questions
				[
					['id' => 1, 'type' => 'grid', 'text' => 'Question 1', 'extraSettings' => ['questionType' => 'number'], 'options' => [
						['id' => 2, 'text' => 'A1', 'optionType' => 'row'],
						['id' => 3, 'text' => 'A2', 'optionType' => 'row'],
						['id' => 4, 'text' => 'A3', 'optionType' => 'row'],
						['id' => 55, 'text' => 'N0', 'optionType' => 'column'],
						['id' => 56, 'text' => 'N1', 'optionType' => 'column'],
						['id' => 57, 'text' => 'N2', 'optionType' => 'column'],
					]],
					['id' => 9, 'type' => 'short', 'text' => 'Question 2'],
				],
				// Array of Submissions incl. Answers
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 1, 'text' => '{"2":{"56":0},"3":{"55":5},"4":{"57":7}}'],
							['questionId' => 9, 'text' => 'after'],
						]
					],
				],
				// Expected CSV-Result
				'
				"Submission ID","User ID","User display name","Timestamp","Question 1 (A1 - N0)","Question 1 (A1 - N1)","Question 1 (A1 - N2)","Question 1 (A2 - N0)","Question 1 (A2 - N1)","Question 1 (A2 - N2)","Question 1 (A3 - N0)","Question 1 (A3 - N1)","Question 1 (A3 - N2)","Question 2"
				"submission_id","user_id","user_display_name","timestamp","question-id-1-2-55","question-id-1-2-56","question-id-1-2-57","question-id-1-3-55","question-id-1-3-56","question-id-1-3-57","question-id-1-4-55","question-id-1-4-56","question-id-1-4-57","question-id-9"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","","0","","5","","","","","7","after"
				'
			],
			'grid-unanswered' => [
				// Questions
				[
					['id' => 1, 'type' => 'grid', 'text' => 'Question 1', 'extraSettings' => ['questionType' => 'radio'], 'options' => [
						['id' => 2, 'text' => 'R1', 'optionType' => 'row'],
						['id' => 3, 'text' => 'R2', 'optionType' => 'row'],
						['id' => 4, 'text' => 'R3', 'optionType' => 'row'],
						['id' => 55, 'text' => 'C1', 'optionType' => 'column'],
						['id' => 56, 'text' => 'C2', 'optionType' => 'column'],
					]],
					['id' => 9, 'type' => 'short', 'text' => 'Question 2'],
				],
				// Array of Submissions incl. Answers
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 9, 'text' => 'after'],
						]
					],
				],
				// Expected CSV-Result
				'
				"Submission ID","User ID","User display name","Timestamp","Question 1 (R1)","Question 1 (R2)","Question 1 (R3)","Question 2"
				"submission_id","user_id","user_display_name","timestamp","question-id-1-2","question-id-1-3","question-id-1-4","question-id-9"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","","","","after"
				'
			],
			'grid-deleted-columns' => [
				// Questions
				[
					['id' => 1, 'type' => 'grid', 'text' => 'Question 1', 'extraSettings' => ['questionType' => 'radio'], 'options' => [
						['id' => 2, 'text' => 'R1', 'optionType' => 'row'],
						['id' => 3, 'text' => 'R2', 'optionType' => 'row'],
						['id' => 55, 'text' => 'C1', 'optionType' => 'column'],
					]],
					['id' => 5, 'type' => 'grid', 'text' => 'Question 2', 'extraSettings' => ['questionType' => 'checkbox'], 'options' => [
						['id' => 6, 'text' => 'R1', 'optionType' => 'row'],
						['id' => 65, 'text' => 'C1', 'optionType' => 'column'],
					]],
				],
				// Array of Submissions incl. Answers
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 1, 'text' => '{"2":55,"3":59}'],
							['questionId' => 5, 'text' => '{"6":[69,65]}'],
						]
					],
				],
				// Expected CSV-Result
				'
				"Submission ID","User ID","User display name","Timestamp","Question 1 (R1)","Question 1 (R2)","Question 2 (R1)"
				"submission_id","user_id","user_display_name","timestamp","question-id-1-2","question-id-1-3","question-id-5-6"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","C1","","C1"
				'
			],
			'ranking-unanswered-before-another-question' => [
				// Questions
				[
					['id' => 1, 'type' => 'ranking', 'text' => 'Question 1', 'options' => [
						['id' => 2, 'text' => 'First'],
						['id' => 3, 'text' => 'Second'],
						['id' => 4, 'text' => 'Third'],
					]],
					['id' => 9, 'type' => 'short', 'text' => 'Question 2'],
				],
				// Array of Submissions incl. Answers
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 9, 'text' => 'after'],
						]
					],
				],
				// Expected CSV-Result
				'
				"Submission ID","User ID","User display name","Timestamp","Question 1 (First)","Question 1 (Second)","Question 1 (Third)","Question 2"
				"submission_id","user_id","user_display_name","timestamp","question-id-1-2","question-id-1-3","question-id-1-4","question-id-9"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","","","","after"
				'
			],
			'file-multi-answers' => [
				// Questions
				[
					['id' => 1, 'type' => 'file', 'text' => 'Question 1']
				],
				// Array of Submissions incl. Answers
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 1, 'text' => 'file1.txt', 'fileId' => 1],
							['questionId' => 1, 'text' => 'file2.txt', 'fileId' => 2],
						]
					],
				],
				// Expected CSV-Result
				'
				"Submission ID","User ID","User display name","Timestamp","Question 1"
				"submission_id","user_id","user_display_name","timestamp","question-id-1"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","file1.txt; ' . '
file2.txt"
				'
			],
			'anonymous-user' => [
				// Questions
				[
					['id' => 1, 'text' => 'Question 1']
				],
				// Array of Submissions incl. Answers
				[
					[
						'id' => 1,
						'userId' => 'anon-user-xyz',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 1, 'text' => 'Q1A1'],
						]
					],
				],
				// Expected CSV-Result
				'
				"Submission ID","User ID","User display name","Timestamp","Question 1"
				"submission_id","user_id","user_display_name","timestamp","question-id-1"
				"1","","Anonymous user","1973-11-29T22:33:09+01:00","Q1A1"
				'
			],
			'questions-not-answered' => [
				// Questions
				[
					['id' => 1, 'text' => 'Question 1'],
					['id' => 2, 'text' => 'Question 2'],
					['id' => 3, 'text' => 'Question 3']
				],
				// Array of Submissions incl. Answers
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 2, 'text' => 'Q2A1']
						]
					],
				],
				// Expected CSV-Result
				'
				"Submission ID","User ID","User display name","Timestamp","Question 1","Question 2","Question 3"
				"submission_id","user_id","user_display_name","timestamp","question-id-1","question-id-2","question-id-3"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","","Q2A1",""
				'
			],
			/* No submissions, but request via api */
			'no-submission' => [
				// Questions
				[
					['id' => 1, 'text' => 'Question 1']
				],
				// Array of Submissions incl. Answers
				[],
				// Expected CSV-Result
				'
				"Submission ID","User ID","User display name","Timestamp","Question 1"
				"submission_id","user_id","user_display_name","timestamp","question-id-1"
				'
			],
			/* All Questions e.g. got deleted */
			'no-questions' => [
				// Questions
				[],
				// Array of Submissions incl. Answers
				[
					[
						'id' => 1,
						'userId' => 'anon-user-xyz',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 1, 'text' => 'Q1A1'],
						]
					],
				],
				// Expected CSV-Result
				'
				"Submission ID","User ID","User display name","Timestamp"
				"submission_id","user_id","user_display_name","timestamp"
				"1","","Anonymous user","1973-11-29T22:33:09+01:00"
				'
			],
			'ranking-submission' => [
				// Questions
				[
					['id' => 1, 'type' => 'ranking', 'text' => 'Rank these', 'options' => [
						['id' => 10, 'text' => 'Option A'],
						['id' => 11, 'text' => 'Option B'],
						['id' => 12, 'text' => 'Option C'],
					]]
				],
				// Array of Submissions incl. Answers
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 1, 'text' => '[11,10,12]'],
						]
					],
				],
				// Expected CSV-Result: one column per option with rank position
				'
				"Submission ID","User ID","User display name","Timestamp","Rank these (Option A)","Rank these (Option B)","Rank these (Option C)"
				"submission_id","user_id","user_display_name","timestamp","question-id-1-10","question-id-1-11","question-id-1-12"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","2","1","3"
				'
			],
			'datepoll-submission' => [
				// Questions
				[
					['id' => 1, 'type' => 'datepoll', 'text' => 'When', 'options' => [
						['id' => 10, 'text' => '1794906000'],
						['id' => 11, 'text' => '1794920400'],
					]],
					['id' => 2, 'type' => 'short', 'text' => 'Name'],
				],
				// Array of Submissions incl. Answers
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 1, 'text' => '{"11":"maybe","10":"yes","99":"no"}'],
							['questionId' => 2, 'text' => 'Ada'],
						]
					],
				],
				// Expected CSV-Result: one column per slot, in slot order. Unknown slots are dropped.
				'
				"Submission ID","User ID","User display name","Timestamp","When (2026-11-17 10:00 Europe/Berlin)","When (2026-11-17 14:00 Europe/Berlin)","Name"
				"submission_id","user_id","user_display_name","timestamp","question-id-1-10","question-id-1-11","question-id-2"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","yes","maybe","Ada"
				'
			],
			'datepoll-unanswered' => [
				// Questions
				[
					['id' => 1, 'type' => 'datepoll', 'text' => 'When', 'options' => [
						['id' => 10, 'text' => '1794906000'],
						['id' => 11, 'text' => '1794920400'],
					]]
				],
				// Submission with no datepoll answer
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 1, 'text' => '{"10":"later"}'],
						],
					],
				],
				// A vote that is not yes, no, or maybe stays empty
				'
				"Submission ID","User ID","User display name","Timestamp","When (2026-11-17 10:00 Europe/Berlin)","When (2026-11-17 14:00 Europe/Berlin)"
				"submission_id","user_id","user_display_name","timestamp","question-id-1-10","question-id-1-11"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","",""
				'
			],
			'datepoll-unanswered-before-short' => [
				[
					['id' => 1, 'type' => 'datepoll', 'text' => 'When', 'options' => [
						['id' => 10, 'text' => '1794906000'],
						['id' => 11, 'text' => '1794920400'],
					]],
					['id' => 2, 'type' => 'short', 'text' => 'Name'],
				],
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 2, 'text' => 'Ada'],
						],
					],
				],
				'
				"Submission ID","User ID","User display name","Timestamp","When (2026-11-17 10:00 Europe/Berlin)","When (2026-11-17 14:00 Europe/Berlin)","Name"
				"submission_id","user_id","user_display_name","timestamp","question-id-1-10","question-id-1-11","question-id-2"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","","","Ada"
				'
			],
			'ranking-unanswered-before-short' => [
				[
					['id' => 1, 'type' => 'ranking', 'text' => 'Rank these', 'options' => [
						['id' => 10, 'text' => 'Option A'],
						['id' => 11, 'text' => 'Option B'],
					]],
					['id' => 2, 'type' => 'short', 'text' => 'Name'],
				],
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 2, 'text' => 'Ada'],
						],
					],
				],
				'
				"Submission ID","User ID","User display name","Timestamp","Rank these (Option A)","Rank these (Option B)","Name"
				"submission_id","user_id","user_display_name","timestamp","question-id-1-10","question-id-1-11","question-id-2"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","","","Ada"
				'
			],
			'grid-unanswered-before-short' => [
				[
					['id' => 1, 'type' => 'grid', 'text' => 'Grid', 'extraSettings' => ['questionType' => 'radio'], 'options' => [
						['id' => 2, 'text' => 'R1', 'optionType' => 'row'],
						['id' => 3, 'text' => 'R2', 'optionType' => 'row'],
						['id' => 4, 'text' => 'Yes', 'optionType' => 'column'],
					]],
					['id' => 2, 'type' => 'short', 'text' => 'Name'],
				],
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [
							['questionId' => 2, 'text' => 'Ada'],
						],
					],
				],
				'
				"Submission ID","User ID","User display name","Timestamp","Grid (R1)","Grid (R2)","Name"
				"submission_id","user_id","user_display_name","timestamp","question-id-1-2","question-id-1-3","question-id-2"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","","","Ada"
				'
			],
			'ranking-unanswered' => [
				// Questions
				[
					['id' => 1, 'type' => 'ranking', 'text' => 'Rank these', 'options' => [
						['id' => 10, 'text' => 'Option A'],
						['id' => 11, 'text' => 'Option B'],
					]]
				],
				// Submission with no ranking answer
				[
					[
						'id' => 1,
						'userId' => 'user1',
						'timestamp' => 123456789,
						'answers' => [],
					],
				],
				// Expected CSV-Result: columns exist but values are empty
				'
				"Submission ID","User ID","User display name","Timestamp","Rank these (Option A)","Rank these (Option B)"
				"submission_id","user_id","user_display_name","timestamp","question-id-1-10","question-id-1-11"
				"1","user1","User 1","1973-11-29T22:33:09+01:00","",""
				'
			],
		];
	}
	/**
	 * @dataProvider dataGetSubmissionsData
	 *
	 * @param array $questions
	 * @param array $submissions
	 * @param string $csvText
	 */
	public function testGetSubmissionsData(array $questions, array $submissions, string $csvText) {
		$dataExpectation = $this->setUpCsvTest($questions, $submissions, $csvText, 'Some nice Form Title');
		$form = $this->formMapper->findByHash('abcdefg');

		$this->tempManager->expects($this->once())
			->method('getTemporaryFile')
			->willReturn('/tmp/abcdefg.csv');

		$this->assertEquals($dataExpectation, $this->submissionService->getSubmissionsData($form, 'csv'));
	}

	public function testGetSubmissionsDataThrowsExceptionOnInvalidFormat() {
		$form = $this->formMapper->findByHash('abcdefg');

		$this->expectException(\InvalidArgumentException::class);
		$this->submissionService->getSubmissionsData($form, 'invalid');
	}

	public static function dataSetCellValueType(): array {
		return [
			// Radio (and similar choice) answers are always strings, even when the option
			// labels are pure numbers. For spreadsheet formats they must be stored as numbers
			// so they can be aggregated (e.g. averaged) in the spreadsheet application.
			'radio-numeric-label-xlsx' => ['xlsx', '3', DataType::TYPE_NUMERIC, 3],
			'radio-numeric-label-ods' => ['ods', '5', DataType::TYPE_NUMERIC, 5],
			'numeric-zero' => ['xlsx', '0', DataType::TYPE_NUMERIC, 0],
			'numeric-decimal' => ['xlsx', '3.5', DataType::TYPE_NUMERIC, 3.5],
			// Values starting with a formula-trigger character keep the string typing so they
			// are never interpreted as formulas.
			'formula' => ['xlsx', '=SUM(A1:A2)', DataType::TYPE_STRING, '=SUM(A1:A2)'],
			'negative-number' => ['xlsx', '-5', DataType::TYPE_STRING, '-5'],
			'plus-prefixed' => ['xlsx', '+5', DataType::TYPE_STRING, '+5'],
			'at-prefixed' => ['xlsx', '@foo', DataType::TYPE_STRING, '@foo'],
			// Strings whose canonical numeric form would differ must stay text to avoid data
			// loss (leading-zero phone numbers, scientific notation, trailing decimal zeros, …).
			'leading-zero' => ['xlsx', '0123456789', DataType::TYPE_STRING, '0123456789'],
			'scientific' => ['xlsx', '1e5', DataType::TYPE_STRING, '1e5'],
			'not-finite' => ['xlsx', '1e999', DataType::TYPE_STRING, '1e999'],
			'trailing-decimal-zero' => ['xlsx', '3.50', DataType::TYPE_STRING, '3.50'],
			'text' => ['xlsx', 'Option A', DataType::TYPE_STRING, 'Option A'],
			// CSV is always escaped and kept as string, even for pure numbers.
			'csv-number' => ['csv', '3', DataType::TYPE_STRING, '3'],
			'csv-formula' => ['csv', '=danger', DataType::TYPE_STRING, "'=danger"],
			// Typed values (numbers, dates, times) keep their numeric type for
			// spreadsheet formats but fall back to their text form for CSV.
			'typed-number-xlsx' => ['xlsx', ['typedValue' => 3.5, 'numberFormat' => null, 'stringValue' => '3.5'], DataType::TYPE_NUMERIC, 3.5],
			'typed-number-ods' => ['ods', ['typedValue' => 3.5, 'numberFormat' => null, 'stringValue' => '3.5'], DataType::TYPE_NUMERIC, 3.5],
			'typed-date-xlsx' => ['xlsx', ['typedValue' => 45356.0, 'numberFormat' => 14, 'stringValue' => '2024-03-05'], DataType::TYPE_NUMERIC, 45356.0],
			'typed-number-csv' => ['csv', ['typedValue' => 3.5, 'numberFormat' => null, 'stringValue' => '3.5'], DataType::TYPE_STRING, '3.5'],
			'typed-number-csv-escaped' => ['csv', ['typedValue' => -5, 'numberFormat' => null, 'stringValue' => '-5'], DataType::TYPE_STRING, "'-5"],
		];
	}

	/**
	 * @dataProvider dataSetCellValueType
	 */
	public function testSetCellValueDataType(string $fileFormat, mixed $value, string $expectedType, mixed $expectedValue): void {
		$spreadsheet = new Spreadsheet();
		$worksheet = $spreadsheet->getActiveSheet();

		TestCase::invokePrivate($this->submissionService, 'setCellValue', [$worksheet, 1, 1, $value, $fileFormat]);

		$cell = $worksheet->getCell([1, 1]);

		$this->assertSame($expectedType, $cell->getDataType());
		if ($expectedType === DataType::TYPE_NUMERIC) {
			$this->assertEquals($expectedValue, $cell->getValue());
		} else {
			// assertSame guards against a numeric-looking string being silently coerced.
			$this->assertSame($expectedValue, $cell->getValue());
		}
	}

	public function testSetCellValueTypedNumberFormat(): void {
		$spreadsheet = new Spreadsheet();
		$worksheet = $spreadsheet->getActiveSheet();

		TestCase::invokePrivate($this->submissionService, 'setCellValue', [$worksheet, 1, 1, ['typedValue' => 45356.0, 'numberFormat' => NumberFormat::SHORT_DATE_INDEX, 'stringValue' => '2024-03-05'], 'xlsx']);

		$cell = $worksheet->getCell([1, 1]);
		$this->assertSame(DataType::TYPE_NUMERIC, $cell->getDataType());
		$this->assertSame(14, $cell->getStyle()->getNumberFormat()->getBuiltInFormatCode());
		$this->assertTrue(ExcelDate::isDateTimeFormatCode($cell->getStyle()->getNumberFormat()->getFormatCode()));
	}

	public function testExportDataEscapesHeaderTitlesInCsv(): void {
		$exportFile = tempnam(sys_get_temp_dir(), 'forms-test') . '.csv';
		$this->tempManager->expects($this->once())
			->method('getTemporaryFile')
			->willReturn($exportFile);

		$csv = TestCase::invokePrivate($this->submissionService, 'exportData', [
			[['id' => 'submission_id', 'title' => '=1+1'], ['id' => 'question-id-1', 'title' => '@SUM(1,2)']],
			[[1, 'answer']],
			'csv',
		]);
		unlink($exportFile);

		$this->assertStringContainsString('"\'=1+1","\'@SUM(1,2)"', $csv);
	}

	public static function dataExportDataWritesHeaderTitlesAsText(): array {
		return [
			'xlsx' => ['xlsx'],
			'ods' => ['ods'],
		];
	}

	/**
	 * @dataProvider dataExportDataWritesHeaderTitlesAsText
	 */
	public function testExportDataWritesHeaderTitlesAsText(string $fileFormat): void {
		$exportFile = tempnam(sys_get_temp_dir(), 'forms-test') . '.' . $fileFormat;
		$this->tempManager->expects($this->once())
			->method('getTemporaryFile')
			->willReturn($exportFile);

		TestCase::invokePrivate($this->submissionService, 'exportData', [
			[['id' => 'submission_id', 'title' => 'Submission ID'], ['id' => 'question-id-1', 'title' => '=1+1']],
			[[1, 'answer']],
			$fileFormat,
		]);
		$cell = IOFactory::load($exportFile)->getSheet(0)->getCell([2, 1]);
		unlink($exportFile);

		$this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
		$this->assertSame('=1+1', $cell->getValue());
	}

	public static function dataAnswerExportValue(): array {
		return [
			// A short answer with number validation becomes a numeric cell, even for
			// values that the generic text check would preserve (leading zeros, …).
			'number-short' => [['type' => 'short', 'extraSettings' => ['validationType' => 'number']], '100.45', ['typedValue' => 100.45, 'numberFormat' => null, 'stringValue' => '100.45']],
			'number-short-leading-zero' => [['type' => 'short', 'extraSettings' => ['validationType' => 'number']], '007', ['typedValue' => 7, 'numberFormat' => null, 'stringValue' => '007']],
			'number-short-not-numeric' => [['type' => 'short', 'extraSettings' => ['validationType' => 'number']], 'abc', 'abc'],
			'short-without-validation' => [['type' => 'short'], '42', '42'],
			'short-with-email-validation' => [['type' => 'short', 'extraSettings' => ['validationType' => 'email']], '42', '42'],
			'date' => [['type' => 'date'], '2024-03-05', ['typedValue' => 45356.0, 'numberFormat' => NumberFormat::SHORT_DATE_INDEX, 'stringValue' => '2024-03-05']],
			// Date ranges are stored as two dates joined by '; ' and stay text.
			'date-range' => [['type' => 'date'], '2024-03-05; 2024-03-08', '2024-03-05; 2024-03-08'],
			'invalid-date' => [['type' => 'date'], '05.03.2024', '05.03.2024'],
			'time' => [['type' => 'time'], '17:45', ['typedValue' => 63900 / 86400, 'numberFormat' => 20, 'stringValue' => '17:45']],
			'time-range' => [['type' => 'time'], '12:33; 12:34', '12:33; 12:34'],
			// The deprecated datetime type is intentionally not converted.
			'datetime-deprecated' => [['type' => 'datetime'], '2021-04-30 04:40', '2021-04-30 04:40'],
			'long' => [['type' => 'long'], '2024-03-05', '2024-03-05'],
			'empty-answer' => [['type' => 'date'], '', ''],
			'null-answer' => [['type' => 'date'], null, null],
		];
	}

	/**
	 * @dataProvider dataAnswerExportValue
	 */
	public function testAnswerExportValue(array $questionParams, mixed $answer, mixed $expected): void {
		$question = Question::fromParams($questionParams);
		$this->assertEquals($expected, TestCase::invokePrivate($this->submissionService, 'answerExportValue', [$question, $answer]));
	}

	public function testGetExistingCellValueDoesNotCreateCells(): void {
		$worksheet = (new Spreadsheet())->getSheet(0);
		$worksheet->setCellValue([1, 3], 'value');

		$this->assertSame('value', TestCase::invokePrivate($this->submissionService, 'getExistingCellValue', [$worksheet, 1, 3]));
		$this->assertNull(TestCase::invokePrivate($this->submissionService, 'getExistingCellValue', [$worksheet, 1, 4]));
		$this->assertFalse($worksheet->cellExists([1, 4]));
	}

	public function testExportDataEscapesFileNamesInCsv(): void {
		$exportFile = tempnam(sys_get_temp_dir(), 'forms-test') . '.csv';
		$this->tempManager->expects($this->once())
			->method('getTemporaryFile')
			->willReturn($exportFile);

		$csv = TestCase::invokePrivate($this->submissionService, 'exportData', [
			[['id' => 'submission_id', 'title' => 'Submission ID'], ['id' => 'question-id-1', 'title' => 'File']],
			[[1, ['label' => '=SUM(1+2)*cmd.txt', 'url' => 'https://example.com/f/1']]],
			'csv',
		]);
		unlink($exportFile);

		$this->assertStringContainsString('"1","\'=SUM(1+2)*cmd.txt"', $csv);
	}

	public function testGetSubmissionsDataUpdatesLinkedFile(): void {
		$this->setUpCsvTest(
			[['id' => 1, 'type' => 'short', 'text' => 'Question']],
			[[
				'id' => 1,
				'userId' => 'user1',
				'timestamp' => 123456789,
				'answers' => [['questionId' => 1, 'text' => 'New answer']],
			]],
			'',
			'Some nice Form Title',
		);
		$form = $this->formMapper->findByHash('abcdefg');

		$linked = new Spreadsheet();
		$linked->getSheet(0)->fromArray([
			['Submission ID', 'User ID', 'User display name', 'Timestamp', 'Question'],
			['submission_id', 'user_id', 'user_display_name', 'timestamp', 'question-id-1'],
			[1, 'user1', 'User 1', '', 'Old answer'],
		]);
		$linked->getSheet(0)->setCellValue([10, 50], 'stray');
		$linkedFile = tempnam(sys_get_temp_dir(), 'forms-test') . '.xlsx';
		IOFactory::createWriter($linked, 'Xlsx')->save($linkedFile);
		$file = $this->createMock(File::class);
		$file->method('getContent')->willReturn(file_get_contents($linkedFile));

		$exportFile = tempnam(sys_get_temp_dir(), 'forms-test') . '.xlsx';
		$this->tempManager->expects($this->exactly(2))
			->method('getTemporaryFile')
			->willReturnOnConsecutiveCalls($linkedFile, $exportFile);

		$this->submissionService->getSubmissionsData($form, 'xlsx', $file);

		$worksheet = IOFactory::load($exportFile)->getSheet(0);
		unlink($linkedFile);
		unlink($exportFile);

		$this->assertSame('New answer', $worksheet->getCell([5, 3])->getValue());
		$this->assertSame('stray', $worksheet->getCell([10, 50])->getValue());
		$this->assertSame(50, $worksheet->getHighestRow());
	}

	public function testGetSubmissionsDataXlsxTypedCells(): void {
		$this->setUpCsvTest(
			[
				['id' => 1, 'type' => 'short', 'text' => 'Number', 'extraSettings' => ['validationType' => 'number']],
				['id' => 2, 'type' => 'date', 'text' => 'Date'],
				['id' => 3, 'type' => 'time', 'text' => 'Time'],
			],
			[
				[
					'id' => 1,
					'userId' => 'user1',
					'timestamp' => 123456789,
					'answers' => [
						['questionId' => 1, 'text' => '100.45'],
						['questionId' => 2, 'text' => '2024-03-05'],
						['questionId' => 3, 'text' => '17:45'],
					]
				]
			],
			'',
			'Some nice Form Title',
		);
		$form = $this->formMapper->findByHash('abcdefg');

		$exportFile = tempnam(sys_get_temp_dir(), 'forms-test') . '.xlsx';
		$this->tempManager->expects($this->once())
			->method('getTemporaryFile')
			->willReturn($exportFile);

		$this->submissionService->getSubmissionsData($form, 'xlsx');

		$spreadsheet = IOFactory::load($exportFile);
		$worksheet = $spreadsheet->getSheet(0);
		unlink($exportFile);

		// Timestamp column
		$cell = $worksheet->getCell([4, 3]);
		$this->assertSame(DataType::TYPE_NUMERIC, $cell->getDataType());
		$this->assertSame(22, $cell->getStyle()->getNumberFormat()->getBuiltInFormatCode());
		$this->assertSame(ExcelDate::dateTimeToExcel(new \DateTime('1973-11-29T22:33:09+01:00')), $cell->getValue());

		// Number answer
		$cell = $worksheet->getCell([5, 3]);
		$this->assertSame(DataType::TYPE_NUMERIC, $cell->getDataType());
		$this->assertSame(100.45, $cell->getValue());

		// Date answer
		$cell = $worksheet->getCell([6, 3]);
		$this->assertSame(DataType::TYPE_NUMERIC, $cell->getDataType());
		$this->assertSame(14, $cell->getStyle()->getNumberFormat()->getBuiltInFormatCode());
		$this->assertSame(45356.0, $cell->getValue());

		// Time answer
		$cell = $worksheet->getCell([7, 3]);
		$this->assertSame(DataType::TYPE_NUMERIC, $cell->getDataType());
		$this->assertSame(20, $cell->getStyle()->getNumberFormat()->getBuiltInFormatCode());
		$this->assertEqualsWithDelta(63900 / 86400, $cell->getValue(), 1e-9);
	}

	public function testGetSubmissionsDataXlsxUnansweredGridBeforeDate(): void {
		$this->setUpCsvTest(
			[
				['id' => 1, 'type' => 'grid', 'text' => 'Grid', 'extraSettings' => ['questionType' => 'radio'], 'options' => [
					['id' => 2, 'text' => 'R1', 'optionType' => 'row'],
					['id' => 3, 'text' => 'R2', 'optionType' => 'row'],
					['id' => 55, 'text' => 'C1', 'optionType' => 'column'],
				]],
				['id' => 9, 'type' => 'date', 'text' => 'Date'],
			],
			[
				[
					'id' => 1,
					'userId' => 'user1',
					'timestamp' => 123456789,
					'answers' => [
						['questionId' => 9, 'text' => '2024-03-05'],
					]
				]
			],
			'',
			'Some nice Form Title',
		);
		$form = $this->formMapper->findByHash('abcdefg');

		$exportFile = tempnam(sys_get_temp_dir(), 'forms-test') . '.xlsx';
		$this->tempManager->expects($this->once())
			->method('getTemporaryFile')
			->willReturn($exportFile);

		$this->submissionService->getSubmissionsData($form, 'xlsx');

		$spreadsheet = IOFactory::load($exportFile);
		$worksheet = $spreadsheet->getSheet(0);
		unlink($exportFile);

		$this->assertSame('question-id-1-2', $worksheet->getCell([5, 2])->getValue());
		$this->assertSame('question-id-1-3', $worksheet->getCell([6, 2])->getValue());
		$this->assertSame('question-id-9', $worksheet->getCell([7, 2])->getValue());

		// Unanswered grid rows
		$this->assertContains($worksheet->getCell([5, 3])->getValue(), [null, '']);
		$this->assertContains($worksheet->getCell([6, 3])->getValue(), [null, '']);

		// Date answer
		$cell = $worksheet->getCell([7, 3]);
		$this->assertSame(DataType::TYPE_NUMERIC, $cell->getDataType());
		$this->assertSame(14, $cell->getStyle()->getNumberFormat()->getBuiltInFormatCode());
		$this->assertSame(45356.0, $cell->getValue());
	}

	/**
	 * Setting up a very simple default CsvTest
	 */
	private function setUpSimpleCsvTest(string $formTitle = 'Some nice Form Title'): string {
		return $this->setUpCsvTest(
			[
				// Single Question
				['id' => 1, 'text' => 'Question 1']
			],
			[
				//Single Submission
				[
					'id' => 1,
					'userId' => 'user1',
					'timestamp' => 123456789,
					'answers' => [
						['questionId' => 1, 'text' => 'Q1A1']
					]
				]
			],
			// Expected CSV-Result
			'
			"Submission ID","User ID","User display name","Timestamp","Question 1"
			"submission_id","user_id","user_display_name","timestamp","question-id-1"
			"1","user1","User 1","1973-11-29T22:33:09+01:00","Q1A1"
			',
			// Form title
			$formTitle
		);
	}

	/**
	 * Setting up all the mock-data for a full Form incl. Submissions
	 */
	private function setUpCsvTest(array $questions, array $submissions, string $csvText, string $formTitle): string {
		$form = new Form();
		$form->setId(5);
		$form->setHash('abcdefg');
		$form->setTitle($formTitle);
		$this->formMapper->expects($this->any())
			->method('findByHash')
			->with('abcdefg')
			->willReturn($form);

		// FormsService is mocked here. formatDatePollSlot() itself is covered in FormsServiceTest.
		$this->formsService->method('formatDatePollSlot')
			->willReturnCallback(static fn (string $text, string $timeZone): string => (new \DateTimeImmutable('@' . $text))
				->setTimezone(new \DateTimeZone($timeZone))
				->format('Y-m-d H:i') . ' ' . $timeZone);

		$this->submissionMapper->expects($this->once())
			->method('findByForm')
			->with(5)
			// Return SubmissionObjects for given Submissions
			->will($this->returnCallback(function (int $formId) use ($submissions) {
				$submissionEntities = array_map(function ($submission) {
					unset($submission['answers']);
					return Submission::fromParams($submission);
				}, $submissions);

				return $submissionEntities;
			}));

		$this->questionMapper->expects($this->once())
			->method('findByForm')
			->with(5)
		// Return QuestionObjects for given Questions
			->will($this->returnCallback(function (int $formId) use ($questions) {
				$questionEntities = array_map(function ($question) {
					unset($question['options']);
					return Question::fromParams($question);
				}, $questions);

				return $questionEntities;
			}));

		$this->optionMapper->expects($this->any())
			->method('findByQuestions')
			->willReturnCallback(function (array $questionIds) use ($questions) {
				$optionsEntities = [];
				foreach ($questions as $question) {
					if (!in_array($question['id'], $questionIds, true)) {
						continue;
					}
					foreach ($question['options'] ?? [] as $option) {
						$optionsEntities[] = Option::fromParams(array_merge($option, ['questionId' => $question['id']]));
					}
				}

				return $optionsEntities;
			});

		$this->config->expects($this->once())
			->method('getSystemValueString')
			->with('default_timezone', 'UTC')
			->willReturn('Europe/Berlin');

		$this->userConfig->expects($this->once())
			->method('getValueString')
			->with('currentUser', 'core', 'timezone', 'Europe/Berlin')
			->willReturn('Europe/Berlin');

		$this->userManager->expects($this->any())
			->method('getDisplayName')
			->willReturnMap([
				['user1', 'User 1'],
				['user2', 'User 2'],
				['unknown', null]
			]);

		$this->answerMapper->expects($this->any())
			->method('findBySubmissions')
		// Return AnswerObjects for corresponding submissions
			->will($this->returnCallback(function (array $submissionIds) use ($submissions) {
				$answerEntities = [];
				foreach ($submissions as $submission) {
					if (!in_array($submission['id'], $submissionIds, true)) {
						continue;
					}
					foreach ($submission['answers'] as $answer) {
						$answerEntities[] = Answer::fromParams(array_merge($answer, ['submissionId' => $submission['id']]));
					}
				}

				return $answerEntities;
			}));

		// Prepend BOM-Sequence as Writer does and remove formatting-artefacts of dataProvider.
		$dataExpectation = chr(239) . chr(187) . chr(191) . ltrim((string)preg_replace('/\t+/', '', $csvText));

		return $dataExpectation;
	}

	// Data for validation of Submissions
	public static function dataValidateSubmission() {
		return [
			'required-without-title-is-not-shown' => [
				[
					['id' => 1, 'type' => 'short', 'text' => '  ', 'isRequired' => true]
				],
				[],
				null,
			],
			'required-with-unicode-space-title-is-not-shown' => [
				[
					['id' => 1, 'type' => 'short', 'text' => "\u{00A0}\u{3000}\u{FEFF}", 'isRequired' => true]
				],
				[],
				null,
			],
			'required-with-next-line-title-is-shown' => [
				[
					['id' => 1, 'type' => 'short', 'text' => "\u{0085}\u{180E}", 'isRequired' => true]
				],
				[],
				"Question \"\u{0085}\u{180E}\" is required.",
			],
			'required-choice-without-options-is-not-shown' => [
				[
					['id' => 1, 'type' => 'multiple_unique', 'text' => 'q1', 'isRequired' => true, 'options' => []]
				],
				[],
				null,
			],
			'required-datepoll-without-options-is-not-shown' => [
				[
					['id' => 1, 'type' => 'datepoll', 'text' => 'Pick a date', 'isRequired' => true, 'options' => []],
					['id' => 2, 'type' => 'short', 'text' => 'Name', 'isRequired' => true],
				],
				[
					'2' => ['Ada'],
				],
				null,
			],
			'required-datepoll-with-options' => [
				[
					['id' => 1, 'type' => 'datepoll', 'text' => 'Pick a date', 'isRequired' => true, 'options' => [
						['id' => 10, 'text' => '2026-11-17 10:00'],
					]],
				],
				[],
				'Question "Pick a date" is required.',
			],
			'required-grid-without-columns-is-not-shown' => [
				[
					['id' => 1, 'type' => 'grid', 'text' => 'q1', 'isRequired' => true, 'options' => [
						['id' => 3, 'optionType' => 'row']
					]]
				],
				[],
				null,
			],
			'required-grid-with-rows-and-columns' => [
				[
					['id' => 1, 'type' => 'grid', 'text' => 'q1', 'isRequired' => true, 'options' => [
						['id' => 3, 'optionType' => 'row'],
						['id' => 4, 'optionType' => 'column']
					]]
				],
				[],
				'Question "q1" is required.',
			],
			'rating-within-configured-top' => [
				// Questions
				[
					['id' => 1, 'type' => 'linearscale', 'text' => 'r', 'isRequired' => false, 'extraSettings' => ['questionType' => 'rating', 'optionsHighest' => 10]],
				],
				// Answers
				[
					'1' => ['7'],
				],
				// Expected Result
				null,
			],
			'required-not-answered' => [
				// Questions
				[
					['id' => 1, 'type' => 'short', 'text' => 'q1', 'isRequired' => true]
				],
				// Answers
				[],
				// Expected Result
				'Question "q1" is required.',
			],
			'required-not-answered-string' => [
				// Questions
				[
					['id' => 1, 'type' => 'short', 'text' => 'q1', 'isRequired' => true]
				],
				// Answers
				[
					'1' => ['']
				],
				// Expected Result
				'Question "q1" is required.',
			],
			'required-empty-other-answer' => [
				// Questions
				[
					['id' => 1, 'type' => 'multiple_unique', 'text' => 'q1', 'isRequired' => true, 'extraSettings' => ['allowOtherAnswer' => true], 'options' => [
						['id' => 3]
					]]
				],
				// Answers
				[
					'1' => [Constants::QUESTION_EXTRASETTINGS_OTHER_PREFIX]
				],
				// Expected Result
				'Question "q1" is required.',
			],
			'more-than-allowed' => [
				// Questions
				[
					['id' => 1, 'type' => 'multiple_unique', 'text' => 'q1', 'isRequired' => false, 'options' => [
						['id' => 3],
						['id' => 5]
					]]
				],
				// Answers
				[
					'1' => [3,5]
				],
				// Expected Result
				'Question "q1" can only have one answer.'
			],
			'option-not-known' => [
				// Questions
				[
					['id' => 1, 'type' => 'multiple', 'text' => 'q1', 'isRequired' => false, 'options' => [
						['id' => 3],
						['id' => 5]
					]],
				],
				// Answers
				[
					'1' => [3,10]
				],
				// Expected Result
				'Answer "10" for question "q1" is not a valid option.',
			],
			'other-answer-not-allowed' => [
				// Questions
				[
					['id' => 1, 'type' => 'multiple', 'text' => 'q1', 'isRequired' => false, 'options' => [
						['id' => 3],
						['id' => 5]
					]],
				],
				// Answers
				[
					'1' => [3, Constants::QUESTION_EXTRASETTINGS_OTHER_PREFIX . 'other answer']
				],
				// Expected Result
				'Answer "system-other-answer:other answer" for question "q1" is not a valid option.',
			],
			'question-not-known' => [
				// Questions
				[
					['id' => 1, 'type' => 'short', 'text' => 'q1', 'isRequired' => false]
				],
				// Answers
				[
					'2' => ['answer']
				],
				// Expected Result
				'Answer for non-existent question with ID 2.',
			],
			'question-id-in-other-notation' => [
				[
					['id' => 1, 'type' => 'short', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['validationType' => 'email']]
				],
				[
					'1.0' => ['not an email']
				],
				'Answer for non-existent question with ID 1.0.',
			],
			'option-id-in-other-notation' => [
				[
					['id' => 1, 'type' => 'multiple_unique', 'text' => 'q1', 'isRequired' => false, 'options' => [
						['id' => 3],
						['id' => 5]
					]],
				],
				[
					'1' => ['03']
				],
				'Answer "03" for question "q1" is not a valid option.',
			],
			'option-id-in-other-notation-with-other-answer' => [
				[
					['id' => 1, 'type' => 'multiple_unique', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['allowOtherAnswer' => true], 'options' => [
						['id' => 3],
						['id' => 5]
					]],
				],
				[
					'1' => ['05']
				],
				'Answer "05" for question "q1" is not a valid option.',
			],
			'unknown-option-with-other-answer' => [
				[
					['id' => 1, 'type' => 'multiple_unique', 'text' => 'q1', 'isRequired' => true, 'extraSettings' => ['allowOtherAnswer' => true], 'options' => [
						['id' => 3]
					]],
				],
				[
					'1' => ['not an option']
				],
				'Answer "not an option" for question "q1" is not a valid option.',
			],
			'invalid-multiple-too-many-answers' => [
				// Questions
				[
					['id' => 1, 'type' => 'multiple', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['optionsLimitMax' => 2], 'options' => [
						['id' => 3],
						['id' => 5],
						['id' => 7],
						['id' => 9],
					]]
				],
				// Answers
				[
					'1' => [3, 5, 7]
				],
				// Expected Result
				'Question "q1" requires at most 2 answers.',
			],
			'invalid-multiple-too-few-answers' => [
				// Questions
				[
					['id' => 1, 'type' => 'multiple', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['optionsLimitMin' => 2], 'options' => [
						['id' => 3],
						['id' => 5],
						['id' => 7],
						['id' => 9],
					]]
				],
				// Answers
				[
					'1' => [3]
				],
				// Expected Result
				'Question "q1" requires at least 2 answers.',
			],
			'valid-multiple-with-limits' => [
				// Questions
				[
					['id' => 1, 'type' => 'multiple', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['optionsLimitMin' => 2, 'optionsLimitMax' => 3], 'options' => [
						['id' => 3],
						['id' => 5],
						['id' => 7],
						['id' => 9],
					]]
				],
				// Answers
				[
					'1' => [3,9]
				],
				// Expected Result
				null,
			],
			'empty-answers-to-optional-questions' => [
				[
					['id' => 1, 'type' => 'short', 'text' => 'q1', 'isRequired' => false],
					['id' => 2, 'type' => 'multiple', 'text' => 'q2', 'isRequired' => false, 'extraSettings' => ['optionsLimitMin' => 2], 'options' => [
						['id' => 3],
						['id' => 5],
					]],
				],
				['1' => [], '2' => []],
				null,
			],
			'empty-answer-to-required-question' => [
				[
					['id' => 1, 'type' => 'short', 'text' => 'q1', 'isRequired' => true],
				],
				['1' => []],
				'Question "q1" is required.',
			],
			'answer-that-is-no-list' => [
				[
					['id' => 1, 'type' => 'short', 'text' => 'q1', 'isRequired' => false],
				],
				['1' => ['first' => 'text']],
				'Invalid answer for question "q1".',
			],
			'answer-with-a-value-that-is-no-text' => [
				[
					['id' => 1, 'type' => 'short', 'text' => 'q1', 'isRequired' => false],
				],
				['1' => [null]],
				'Invalid answer for question "q1".',
			],
			'answer-that-is-no-array' => [
				[
					['id' => 1, 'type' => 'multiple_unique', 'text' => 'q1', 'isRequired' => false, 'options' => [
						['id' => 3],
					]],
				],
				['1' => '3'],
				'Invalid answer for question "q1".',
			],
			'invalid-short-phone' => [
				// Questions
				[
					['id' => 1, 'type' => 'short', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['validationType' => 'phone']]
				],
				// Answers
				[
					'1' => ['0800 NEXTCLOUD']
				],
				// Expected Result
				'Invalid input for question "q1".',
			],
			'empty-short-email-not-required' => [
				// Questions
				[
					['id' => 1, 'type' => 'short', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['validationType' => 'email']]
				],
				// Answers
				[
					'1' => ['']
				],
				// Expected Result
				null,
			],
			'empty-short-email-required' => [
				// Questions
				[
					['id' => 1, 'type' => 'short', 'text' => 'q1', 'isRequired' => true, 'extraSettings' => ['validationType' => 'email']]
				],
				// Answers
				[
					'1' => ['']
				],
				// Expected Result
				'Question "q1" is required.',
			],
			'invalid-short-regex-not-matching' => [
				// Questions
				[
					['id' => 1, 'type' => 'short', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['validationType' => 'regex', 'validationRegex' => '/[a-z]{4}/']]
				],
				// Answers
				[
					'1' => ['abc']
				],
				// Expected Result
				'Invalid input for question "q1".',
			],
			'invalid-short-number' => [
				// Questions
				[
					['id' => 1, 'type' => 'short', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['validationType' => 'number']]
				],
				// Answers
				[
					'1' => ['11i']
				],
				// Expected Result
				'Invalid input for question "q1".',
			],
			'invalid-short-number-not-finite' => [
				[['id' => 1, 'type' => 'short', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['validationType' => 'number']]],
				['1' => ['1e999']],
				'Invalid input for question "q1".',
			],
			'invalid-multiple-duplicate-answers' => [
				[['id' => 1, 'type' => 'multiple', 'text' => 'q1', 'isRequired' => false, 'options' => [
					['id' => 3],
					['id' => 5],
				]]],
				['1' => [3, '5', '3']],
				'Question "q1" can only have each answer once.',
			],
			'invalid-multiple-duplicate-answers-within-limit' => [
				[['id' => 1, 'type' => 'multiple', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['optionsLimitMax' => 2], 'options' => [
					['id' => 3],
					['id' => 5],
				]]],
				['1' => ['3', '3']],
				'Question "q1" can only have each answer once.',
			],
			'invalid-multiple-two-other-answers' => [
				[['id' => 1, 'type' => 'multiple', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['allowOtherAnswer' => true], 'options' => [
					['id' => 3],
				]]],
				['1' => [Constants::QUESTION_EXTRASETTINGS_OTHER_PREFIX . 'a', Constants::QUESTION_EXTRASETTINGS_OTHER_PREFIX . 'b']],
				'Question "q1" can only have each answer once.',
			],
			'invalid-date-question' => [
				// Questions
				[
					['id' => 1, 'type' => 'date', 'text' => 'q1', 'isRequired' => false]
				],
				// Answers
				[
					'1' => ['31.12.2022']
				],
				// Expected Result
				'Invalid date/time format for question "q1".',
			],
			'date-out-of-range-question' => [
				// Questions
				[
					['id' => 1, 'type' => 'date', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['dateMin' => 1742860800]]
				],
				// Answers
				[
					'1' => ['2025-03-24']
				],
				// Expected Result
				'Date/time is not in the allowed range for question "q1".',
			],
			'date-exact-limits-question-string' => [
				// Questions
				[
					['id' => 1, 'type' => 'date', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['dateMin' => '2026-08-20', 'dateMax' => '2026-08-24']]
				],
				// Answers
				[
					'1' => ['2026-08-24']
				],
				// Expected Result
				null,
			],
			'date-below-min-question-string' => [
				// Questions
				[
					['id' => 1, 'type' => 'date', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['dateMin' => '2026-08-20', 'dateMax' => '2026-08-24']]
				],
				// Answers
				[
					'1' => ['2026-08-19']
				],
				// Expected Result
				'Date/time is not in the allowed range for question "q1".',
			],
			'date-above-max-question-string' => [
				// Questions
				[
					['id' => 1, 'type' => 'date', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['dateMin' => '2026-08-20', 'dateMax' => '2026-08-24']]
				],
				// Answers
				[
					'1' => ['2026-08-25']
				],
				// Expected Result
				'Date/time is not in the allowed range for question "q1".',
			],
			'valid-date-range' => [
				// Questions
				[
					['id' => 1, 'type' => 'date', 'text' => 'q1', 'isRequired' => true, 'extraSettings' => ['dateRange' => true]]
				],
				// Answers
				[
					'1' => ['2023-01-01', '2023-12-31']
				],
				// Expected Result
				null,
			],
			'invalid-date-range-single-date' => [
				// Questions
				[
					['id' => 1, 'type' => 'date', 'text' => 'q1', 'isRequired' => true, 'extraSettings' => ['dateRange' => true]]
				],
				// Answers
				[
					'1' => ['2023-01-01']
				],
				// Expected Result
				'Question "q1" can only have two answers.',
			],
			'invalid-date-range-wrong-order' => [
				// Questions
				[
					['id' => 1, 'type' => 'date', 'text' => 'q1', 'isRequired' => true, 'extraSettings' => ['dateRange' => true]]
				],
				// Answers
				[
					'1' => ['2023-12-31', '2023-01-01']
				],
				// Expected Result
				'Date/time values for question "q1" must be in ascending order.',
			],
			'valid-single-date' => [
				// Questions
				[
					['id' => 1, 'type' => 'date', 'text' => 'q1', 'isRequired' => true]
				],
				// Answers
				[
					'1' => ['2023-01-01']
				],
				// Expected Result
				null,
			],
			'invalid-single-date-multiple-dates' => [
				// Questions
				[
					['id' => 1, 'type' => 'date', 'text' => 'q1', 'isRequired' => true]
				],
				// Answers
				[
					'1' => ['2023-01-01', '2023-12-31']
				],
				// Expected Result
				'Question "q1" can only have one answer.',
			],
			'invalid-time-question' => [
				// Questions
				[
					['id' => 1, 'type' => 'time', 'text' => 'q1', 'isRequired' => false]
				],
				// Answers
				[
					'1' => ['12:34am']
				],
				// Expected Result
				'Invalid date/time format for question "q1".',
			],
			'time-out-of-range-question' => [
				// Questions
				[
					['id' => 1, 'type' => 'time', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['timeMin' => '12:34']]
				],
				// Answers
				[
					'1' => ['12:33']
				],
				// Expected Result
				'Date/time is not in the allowed range for question "q1".',
			],
			'invalid-time-range-single-time' => [
				// Questions
				[
					['id' => 1, 'type' => 'time', 'text' => 'q1', 'isRequired' => true, 'extraSettings' => ['timeRange' => true]]
				],
				// Answers
				[
					'1' => ['12:34']
				],
				// Expected Result
				'Question "q1" can only have two answers.',
			],
			'invalid-time-range-wrong-order' => [
				// Questions
				[
					['id' => 1, 'type' => 'time', 'text' => 'q1', 'isRequired' => true, 'extraSettings' => ['timeRange' => true]]
				],
				// Answers
				[
					'1' => ['12:34', '12:33']
				],
				// Expected Result
				'Date/time values for question "q1" must be in ascending order.',
			],
			'invalid-single-time-multiple-times' => [
				// Questions
				[
					['id' => 1, 'type' => 'time', 'text' => 'q1', 'isRequired' => true]
				],
				// Answers
				[
					'1' => ['12:33', '12:34']
				],
				// Expected Result
				'Question "q1" can only have one answer.',
			],
			'invalid-linearcale-question' => [
				// Questions
				[
					['id' => 1, 'type' => 'linearscale', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['optionsLowest' => 0]]
				],
				// Answers
				[
					'1' => ['6']
				],
				// Expected Result
				'The answer for question "q1" must be a whole number from 0 to 5, written without leading zeros or a decimal point.',
			],
			'boolean-linearscale-answer' => [
				[
					['id' => 1, 'type' => 'linearscale', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['optionsLowest' => 0]]
				],
				[
					'1' => [true]
				],
				'The answer for question "q1" must be a whole number from 0 to 5, written without leading zeros or a decimal point.',
			],
			'list-linearscale-answer' => [
				[
					['id' => 1, 'type' => 'linearscale', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['optionsLowest' => 0]]
				],
				[
					'1' => [['3']]
				],
				'Invalid answer for question "q1".',
			],
			'rating-above-configured-top' => [
				[
					['id' => 1, 'type' => 'linearscale', 'text' => 'r', 'isRequired' => false, 'extraSettings' => ['questionType' => 'rating', 'optionsHighest' => 3]]
				],
				[
					'1' => ['4']
				],
				'The answer for question "r" must be a whole number from 1 to 3, written without leading zeros or a decimal point.',
			],
			'rating-zero' => [
				[
					['id' => 1, 'type' => 'linearscale', 'text' => 'r', 'isRequired' => false, 'extraSettings' => ['questionType' => 'rating']]
				],
				[
					'1' => ['0']
				],
				'The answer for question "r" must be a whole number from 1 to 5, written without leading zeros or a decimal point.',
			],
			'valid-linearscale-answers' => [
				[
					['id' => 1, 'type' => 'linearscale', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['optionsLowest' => 0]],
					['id' => 2, 'type' => 'linearscale', 'text' => 'q2', 'isRequired' => false, 'extraSettings' => ['optionsLowest' => 0]],
					['id' => 3, 'type' => 'linearscale', 'text' => 'q3', 'isRequired' => false, 'extraSettings' => ['optionsHighest' => 10]],
					['id' => 4, 'type' => 'linearscale', 'text' => 'q4', 'isRequired' => false],
				],
				[
					'1' => ['0'],
					'2' => [0],
					'3' => ['10'],
					'4' => [5],
				],
				null,
			],
			'zero-linearscale-answer-below-default-lowest' => [
				[
					['id' => 1, 'type' => 'linearscale', 'text' => 'q1', 'isRequired' => false]
				],
				[
					'1' => ['0']
				],
				'The answer for question "q1" must be a whole number from 1 to 5, written without leading zeros or a decimal point.',
			],
			'leading-zero-linearscale-answer' => [
				[
					['id' => 1, 'type' => 'linearscale', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['optionsLowest' => 0]]
				],
				[
					'1' => ['05']
				],
				'The answer for question "q1" must be a whole number from 0 to 5, written without leading zeros or a decimal point.',
			],
			'float-linearscale-answer' => [
				[
					['id' => 1, 'type' => 'linearscale', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['optionsLowest' => 0]]
				],
				[
					'1' => [4.0]
				],
				'The answer for question "q1" must be a whole number from 0 to 5, written without leading zeros or a decimal point.',
			],
			'invalid-color-question' => [
				// Questions
				[
					['id' => 1, 'type' => 'color', 'text' => 'q1', 'isRequired' => false]
				],
				// Answers
				[
					'1' => ['red']
				],
				// Expected Result
				'Invalid color string for question "q1".',
			],
			'full-good-submission' => [
				// Questions
				[
					['id' => 1, 'type' => 'short', 'isRequired' => false],
					['id' => 2, 'type' => 'long', 'isRequired' => true],
					['id' => 3, 'type' => 'date', 'isRequired' => true],
					['id' => 4, 'type' => 'datetime', 'isRequired' => false],
					['id' => 5, 'type' => 'multiple', 'isRequired' => false, 'options' => [
						['id' => 1],
						['id' => 2]
					]],
					['id' => 6, 'type' => 'multiple_unique', 'isRequired' => false, 'options' => [
						['id' => 3],
						['id' => 4]
					]],
					['id' => 7, 'type' => 'dropdown', 'isRequired' => true, 'options' => [
						['id' => 5],
						['id' => 6]
					]],
					['id' => 8, 'type' => 'time', 'isRequired' => false],
					['id' => 9, 'type' => 'multiple_unique', 'isRequired' => true, 'extraSettings' => [
						'allowOtherAnswer' => true,
					], 'options' => [
						['id' => 3]
					]],
					['id' => 10, 'type' => 'short', 'isRequired' => false, 'extraSettings' => ['validationType' => 'email']],
					['id' => 11, 'type' => 'short', 'isRequired' => false, 'extraSettings' => ['validationType' => 'number']],
					['id' => 12, 'type' => 'short', 'isRequired' => false, 'extraSettings' => ['validationType' => 'phone']],
					['id' => 13, 'type' => 'short', 'isRequired' => false, 'extraSettings' => ['validationType' => 'regex', 'validationRegex' => '/[a-z]{3}[0-9]{3}/']],
					['id' => 14, 'type' => 'linearscale', 'isRequired' => false, 'extraSettings' => ['optionsLowest' => 0]],
					['id' => 15, 'type' => 'date', 'isRequired' => false, 'extraSettings' => [
						'dateMin' => 1742860800,
						'dateMax' => 1743033600]
					],
					// time limits
					['id' => 17, 'type' => 'time', 'isRequired' => false, 'extraSettings' => [
						'timeMin' => '12:30',
						'timeMax' => '12:34']
					],
					// time range
					['id' => 18, 'type' => 'time', 'text' => 'q1', 'isRequired' => true, 'extraSettings' => ['timeRange' => true]],
					['id' => 19, 'type' => 'color', 'isRequired' => false],
					['id' => 20, 'type' => 'ranking', 'text' => 'Rank these', 'isRequired' => false, 'options' => [
						['id' => 30],
						['id' => 31],
						['id' => 32]
					]],
				],
				// Answers
				[
					'1' => ['answer'],
					'2' => ['answerABitLonger'],
					'3' => ['2021-04-28'],
					'4' => ['2021-04-30 04:40'],
					'5' => [1,2],
					'6' => [4],
					'7' => [5],
					'8' => ['17:45'],
					'9' => [Constants::QUESTION_EXTRASETTINGS_OTHER_PREFIX . 'other answer'],
					'10' => ['some.name+context@example.com'],
					'11' => ['100.45'],
					'12' => ['+49 711 25 24 28 90'],
					'13' => ['abc123'],
					'14' => ['3'],
					'15' => ['2025-03-26'],
					// valid time in limits
					'17' => ['12:33'],
					// valid time range
					'18' => ['12:33', '12:34'],
					'19' => ['#FF0000'],
					'20' => [31, 30, 32],
				],
				// Expected Result
				null,
			],
			'long-default-length' => [
				[['id' => 1, 'type' => 'long', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => []]],
				['1' => [str_repeat('ä', 4096)]],
				null,
			],
			'long-default-length-too-long' => [
				[['id' => 1, 'type' => 'long', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => []]],
				['1' => [str_repeat('ä', 4097)]],
				'The answer for question "q1" must be from 1 to 4096 characters long.',
			],
			'short-default-length-too-long' => [
				[['id' => 1, 'type' => 'short', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => []]],
				['1' => [str_repeat('a', 4097)]],
				'The answer for question "q1" must be from 1 to 4096 characters long.',
			],
			'other-answer-default-length-too-long' => [
				[['id' => 1, 'type' => 'multiple', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['allowOtherAnswer' => true], 'options' => [
					['id' => 3]
				]]],
				['1' => [Constants::QUESTION_EXTRASETTINGS_OTHER_PREFIX . str_repeat('a', 4097)]],
				'The answer for question "q1" must be from 1 to 4096 characters long.',
			],
			'number-grid-default-length-too-long' => [
				[
					['id' => 1, 'type' => 'grid', 'text' => 'q1', 'isRequired' => false, 'extraSettings' => ['questionType' => Constants::ANSWER_GRID_TYPE_NUMBER], 'options' => [
						['id' => 10, 'optionType' => 'row'],
						['id' => 20, 'optionType' => 'column'],
					]],
				],
				['1' => ['10' => ['20' => str_repeat('0', 4097)]]],
				'The answer for question "q1" must be from 1 to 4096 characters long.',
			],
			'valid-ranking-submission' => [
				// Questions
				[
					['id' => 1, 'type' => 'ranking', 'text' => 'Rank these', 'isRequired' => false, 'options' => [
						['id' => 10],
						['id' => 11],
						['id' => 12]
					]]
				],
				// Answers
				[
					'1' => [12, 10, 11]
				],
				// Expected Result
				null,
			],
			'valid-number-grid' => [
				[
					['id' => 458, 'type' => 'grid', 'text' => 'Number grid', 'isRequired' => false, 'extraSettings' => ['questionType' => Constants::ANSWER_GRID_TYPE_NUMBER], 'options' => [
						['id' => 2433, 'optionType' => 'column'],
						['id' => 2434, 'optionType' => 'column'],
						['id' => 2435, 'optionType' => 'column'],
						['id' => 2436, 'optionType' => 'row'],
						['id' => 2437, 'optionType' => 'row'],
						['id' => 2438, 'optionType' => 'row'],
					]],
				],
				[
					'458' => [
						'2436' => ['2433' => '1', '2434' => '', '2435' => ''],
						'2437' => ['2433' => '', '2434' => '1', '2435' => ''],
						'2438' => ['2433' => '', '2434' => '', '2435' => '1'],
					],
				],
				null,
			],
			'invalid-number-grid-value' => [
				[
					['id' => 1, 'type' => 'grid', 'text' => 'Number grid', 'isRequired' => false, 'extraSettings' => ['questionType' => Constants::ANSWER_GRID_TYPE_NUMBER], 'options' => [
						['id' => 10, 'optionType' => 'row'],
						['id' => 20, 'optionType' => 'column'],
					]],
				],
				['1' => ['10' => ['20' => 'not a number']]],
				'Answer "not a number" for question "Number grid" must be a number.',
			],
			'invalid-number-grid-value-not-finite' => [
				[
					['id' => 1, 'type' => 'grid', 'text' => 'Number grid', 'isRequired' => false, 'extraSettings' => ['questionType' => Constants::ANSWER_GRID_TYPE_NUMBER], 'options' => [
						['id' => 10, 'optionType' => 'row'],
						['id' => 20, 'optionType' => 'column'],
					]],
				],
				['1' => ['10' => ['20' => '-1e999']]],
				'Answer "-1e999" for question "Number grid" must be a number.',
			],
			'invalid-number-grid-column' => [
				[
					['id' => 1, 'type' => 'grid', 'text' => 'Number grid', 'isRequired' => false, 'extraSettings' => ['questionType' => Constants::ANSWER_GRID_TYPE_NUMBER], 'options' => [
						['id' => 10, 'optionType' => 'row'],
						['id' => 20, 'optionType' => 'column'],
					]],
				],
				['1' => ['10' => ['21' => '1']]],
				'Column "21" for question "Number grid" is not a valid option.',
			],
			'invalid-number-grid-row-in-other-notation' => [
				[
					['id' => 1, 'type' => 'grid', 'text' => 'Number grid', 'isRequired' => false, 'extraSettings' => ['questionType' => Constants::ANSWER_GRID_TYPE_NUMBER], 'options' => [
						['id' => 10, 'optionType' => 'row'],
						['id' => 20, 'optionType' => 'column'],
					]],
				],
				['1' => ['010' => ['20' => '1']]],
				'Row "010" for question "Number grid" is not a valid option.',
			],
			'valid-radio-grid' => [
				[
					['id' => 1, 'type' => 'grid', 'text' => 'Radio grid', 'isRequired' => false, 'extraSettings' => ['questionType' => Constants::ANSWER_GRID_TYPE_RADIO], 'options' => [
						['id' => 10, 'optionType' => 'row'],
						['id' => 20, 'optionType' => 'column'],
					]],
				],
				['1' => ['10' => '20']],
				null,
			],
			'invalid-radio-grid-column-in-other-notation' => [
				[
					['id' => 1, 'type' => 'grid', 'text' => 'Radio grid', 'isRequired' => false, 'extraSettings' => ['questionType' => Constants::ANSWER_GRID_TYPE_RADIO], 'options' => [
						['id' => 10, 'optionType' => 'row'],
						['id' => 20, 'optionType' => 'column'],
					]],
				],
				['1' => ['10' => '020']],
				'Column "020" for question "Radio grid" is not a valid option.',
			],
			'invalid-checkbox-grid-column-in-other-notation' => [
				[
					['id' => 1, 'type' => 'grid', 'text' => 'Checkbox grid', 'isRequired' => false, 'extraSettings' => ['questionType' => Constants::ANSWER_GRID_TYPE_CHECKBOX], 'options' => [
						['id' => 10, 'optionType' => 'row'],
						['id' => 20, 'optionType' => 'column'],
					]],
				],
				['1' => ['10' => ['20', '020']]],
				'Column "020" for question "Checkbox grid" is not a valid option.',
			],
			'invalid-ranking-missing-option' => [
				// Questions
				[
					['id' => 1, 'type' => 'ranking', 'text' => 'Rank these', 'isRequired' => false, 'options' => [
						['id' => 10],
						['id' => 11],
						['id' => 12]
					]]
				],
				// Answers
				[
					'1' => [10, 11]
				],
				// Expected Result
				'Ranking for question "Rank these" must include all options exactly once.',
			],
			'invalid-ranking-unknown-option' => [
				// Questions
				[
					['id' => 1, 'type' => 'ranking', 'text' => 'Rank these', 'isRequired' => false, 'options' => [
						['id' => 10],
						['id' => 11]
					]]
				],
				// Answers
				[
					'1' => [10, 99]
				],
				// Expected Result – caught by generic predefined-options check before ranking check
				'Answer "99" for question "Rank these" is not a valid option.',
			],
			'invalid-ranking-duplicate-option' => [
				// Questions
				[
					['id' => 1, 'type' => 'ranking', 'text' => 'Rank these', 'isRequired' => false, 'options' => [
						['id' => 10],
						['id' => 11]
					]]
				],
				// Answers
				[
					'1' => [10, 10]
				],
				// Expected Result
				'Ranking for question "Rank these" must include all options exactly once.',
			],
			'valid-ranking-not-required-unanswered' => [
				// Questions
				[
					['id' => 1, 'type' => 'ranking', 'text' => 'Rank these', 'isRequired' => false, 'options' => [
						['id' => 10],
						['id' => 11],
						['id' => 12]
					]]
				],
				// Answers – user did not rank anything
				[],
				// Expected Result – no error
				null,
			],
			'invalid-ranking-required-unanswered' => [
				// Questions
				[
					['id' => 1, 'type' => 'ranking', 'text' => 'Rank these', 'isRequired' => true, 'options' => [
						['id' => 10],
						['id' => 11],
						['id' => 12]
					]]
				],
				// Answers – user did not rank anything
				[],
				// Expected Result – required question must be answered
				'Question "Rank these" is required.',
			],
			'valid-datepoll-votes' => [
				[
					['id' => 1, 'type' => 'datepoll', 'text' => 'When can you meet?', 'isRequired' => false, 'extraSettings' => ['allowMaybe' => true], 'options' => [
						['id' => 10],
						['id' => 11],
					]]
				],
				[
					'1' => [
						10 => 'yes',
						11 => 'maybe',
					],
				],
				null,
			],
			'invalid-datepoll-maybe-disabled' => [
				[
					['id' => 1, 'type' => 'datepoll', 'text' => 'When can you meet?', 'isRequired' => false, 'extraSettings' => [], 'options' => [
						['id' => 10],
					]]
				],
				[
					'1' => [
						10 => 'maybe',
					],
				],
				'Question "When can you meet?" does not allow maybe.',
			],
			'invalid-datepoll-vote' => [
				[
					['id' => 1, 'type' => 'datepoll', 'text' => 'When can you meet?', 'isRequired' => false, 'extraSettings' => ['allowMaybe' => true], 'options' => [
						['id' => 10],
					]]
				],
				[
					'1' => [
						10 => 'perhaps',
					],
				],
				'Answer for question "When can you meet?" must be yes, no, or maybe.',
			],
			'invalid-datepoll-slot' => [
				[
					['id' => 1, 'type' => 'datepoll', 'text' => 'When can you meet?', 'isRequired' => false, 'extraSettings' => ['allowMaybe' => true], 'options' => [
						['id' => 10],
					]]
				],
				[
					'1' => [
						99 => 'yes',
					],
				],
				'One of the options for question "When can you meet?" was removed. Refresh the page before submitting your answer.',
			],
			'valid-datepoll-yes-within-person-limit' => [
				[
					['id' => 1, 'type' => 'datepoll', 'text' => 'When can you meet?', 'isRequired' => false, 'extraSettings' => ['allowMaybe' => true, 'yesLimitPerPerson' => 1], 'options' => [
						['id' => 10],
						['id' => 11],
					]]
				],
				[
					'1' => [
						10 => 'yes',
						11 => 'no',
					],
				],
				null,
			],
			'invalid-datepoll-too-many-yes' => [
				[
					['id' => 1, 'type' => 'datepoll', 'text' => 'When can you meet?', 'isRequired' => false, 'extraSettings' => ['allowMaybe' => true, 'yesLimitPerPerson' => 1], 'options' => [
						['id' => 10],
						['id' => 11],
					]]
				],
				[
					'1' => [
						10 => 'yes',
						11 => 'yes',
					],
				],
				'Question "When can you meet?" allows at most 1 yes.',
			],
			'valid-datepoll-unlimited-yes' => [
				[
					['id' => 1, 'type' => 'datepoll', 'text' => 'When can you meet?', 'isRequired' => false, 'extraSettings' => ['allowMaybe' => true, 'yesLimitPerPerson' => null], 'options' => [
						['id' => 10],
						['id' => 11],
					]]
				],
				[
					'1' => [
						10 => 'yes',
						11 => 'yes',
					],
				],
				null,
			],
		];
	}

	/**
	 * @dataProvider dataValidateSubmission
	 *
	 * @param array $questions
	 * @param array $answers
	 * @param null|string $expected
	 */
	public function testValidateSubmission(array $questions, array $answers, ?string $expected) {
		$this->emailValidator->method('isValid')->willReturnCallback(fn ($mail) => $mail === 'some.name+context@example.com');

		if ($expected !== null) {
			$this->expectException(\InvalidArgumentException::class);
			$this->expectExceptionMessage($expected);
		}

		$this->submissionService->validateSubmission($questions, $answers, 'admin', 1);
		$this->assertTrue(true);
	}

	public function testValidateSubmissionNormalizesLegacyDateLimitAsUtcDate(): void {
		$previousTimezone = date_default_timezone_get();
		date_default_timezone_set('America/Los_Angeles');

		try {
			$questions = [[
				'id' => 1,
				'type' => 'date',
				'text' => 'q1',
				'isRequired' => false,
				'extraSettings' => ['dateMin' => 1742860800],
			]];

			$this->submissionService->validateSubmission($questions, ['1' => ['2025-03-25']], 'admin', 1);
			$this->assertTrue(true);
		} finally {
			date_default_timezone_set($previousTimezone);
		}
	}

	public function testValidateSubmission_rejectsForeignUploadToken(): void {
		$questions = [[
			'id' => 8,
			'type' => Constants::ANSWER_TYPE_FILE,
			'text' => 'File question',
			'isRequired' => false,
			'extraSettings' => [],
		]];
		$answers = [
			8 => [[
				'uploadedFileId' => 10,
				'fileName' => 'victim.rtf',
				'uploadToken' => 'attacker-token',
			]],
		];

		$this->uploadedFileMapper->expects($this->once())
			->method('getForSubmission')
			->with(10, 7, 8, 'attacker-token')
			->willThrowException(new DoesNotExistException('Upload not found'));

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('File "victim.rtf" for question "File question" not exists anymore. Please delete and re-upload the file.');

		$this->submissionService->validateSubmission($questions, $answers, 'alice', 7);
	}

	public function testDatePollSlotRejectsYesWhenFull(): void {
		$this->answerMapper->method('findByQuestion')->with(1)->willReturn($this->datePollYesAnswers(10, 3));

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Option "2026-11-17 10:00" already has 3 yes.');

		$this->submissionService->validateSubmission($this->datePollQuestion(3), [
			'1' => [10 => 'yes'],
		], 'admin', 1);
	}

	public function testDatePollSlotAllowsYesOnAnotherSlot(): void {
		$this->answerMapper->method('findByQuestion')->with(1)->willReturn($this->datePollYesAnswers(10, 3));

		$this->submissionService->validateSubmission($this->datePollQuestion(3), [
			'1' => [11 => 'yes'],
		], 'admin', 1);
		$this->assertTrue(true);
	}

	public function testDatePollSlotIgnoresNoAndMaybe(): void {
		$no = new Answer();
		$no->setSubmissionId(2);
		$no->setText(json_encode([10 => 'no']));
		$maybe = new Answer();
		$maybe->setSubmissionId(3);
		$maybe->setText(json_encode([10 => 'maybe']));
		$this->answerMapper->method('findByQuestion')->with(1)->willReturn([$no, $maybe]);

		$this->submissionService->validateSubmission($this->datePollQuestion(1), [
			'1' => [10 => 'yes'],
		], 'admin', 1);
		$this->assertTrue(true);
	}

	public function testDatePollSlotAllowsTheSavedYesAtTheLimit(): void {
		$this->answerMapper->method('findByQuestion')->with(1)->willReturn($this->datePollYesAnswers(10, 1));

		$this->submissionService->enforceDatePollSlotLimit($this->datePollQuestion(1), 1);
		$this->assertTrue(true);
	}

	public function testDatePollSlotRejectsTheSavedYesOverTheLimit(): void {
		$answers = $this->datePollYesAnswers(10, 2);
		$this->answerMapper->method('findByQuestion')->with(1)->willReturn($answers);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Option "2026-11-17 10:00" already has 1 yes.');

		$this->submissionService->enforceDatePollSlotLimit($this->datePollQuestion(1), 2);
	}

	public function testDatePollSlotIgnoresAFullSlotThisSubmissionDidNotTake(): void {
		$full = $this->datePollYesAnswers(10, 2);
		$own = new Answer();
		$own->setSubmissionId(8);
		$own->setText(json_encode([11 => 'yes']));
		$this->answerMapper->method('findByQuestion')->with(1)->willReturn([...$full, $own]);

		$this->submissionService->enforceDatePollSlotLimit($this->datePollQuestion(1), 8);
		$this->assertTrue(true);
	}

	public function testDatePollSlotKeepsTheEditedYes(): void {
		$ownYes = new Answer();
		$ownYes->setSubmissionId(9);
		$ownYes->setText(json_encode([10 => 'yes']));
		$this->answerMapper->method('findByQuestion')->with(1)->willReturn([$ownYes]);

		$this->submissionService->validateSubmission($this->datePollQuestion(1), [
			'1' => [10 => 'yes'],
		], 'admin', 1, 9);
		$this->assertTrue(true);
	}

	public function testDatePollRejectsVotesWithoutSlots(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Question "When can you meet?" votes must name an option.');

		$this->submissionService->validateSubmission($this->datePollQuestion(1), [
			'1' => ['yes'],
		], 'admin', 1);
	}

	public function testDatePollAcceptsNoVotes(): void {
		$this->answerMapper->expects($this->never())->method('findByQuestion');

		$this->submissionService->validateSubmission($this->datePollQuestion(1), [
			'1' => [],
		], 'admin', 1);
	}

	public function testDatePollSlotLimitIsNotCheckedWithoutYes(): void {
		$this->answerMapper->expects($this->never())->method('findByQuestion');

		$this->submissionService->validateSubmission($this->datePollQuestion(1), [
			'1' => [10 => 'no', 11 => 'maybe'],
		], 'admin', 1);
	}

	public function testDatePollSlotSkipsUnreadableStoredVotes(): void {
		$broken = new Answer();
		$broken->setSubmissionId(2);
		$broken->setText('not json');
		$this->answerMapper->method('findByQuestion')->with(1)->willReturn([$broken]);

		$this->submissionService->validateSubmission($this->datePollQuestion(1), [
			'1' => [10 => 'yes'],
		], 'admin', 1);
		$this->addToAssertionCount(1);
	}

	public function testEnforceDatePollSlotLimitSkipsQuestionsWithoutSlotLimit(): void {
		$questions = $this->datePollQuestion(1);
		unset($questions[0]['extraSettings']['yesLimitPerSlot']);
		$questions[] = ['id' => 2, 'type' => 'short', 'text' => 'Name', 'extraSettings' => [], 'options' => []];
		$this->answerMapper->expects($this->never())->method('findByQuestion');

		$this->submissionService->enforceDatePollSlotLimit($questions, 1);
	}

	public function testEnforceDatePollSlotLimitCountsOnlyReadableYes(): void {
		$broken = new Answer();
		$broken->setSubmissionId(2);
		$broken->setText('not json');
		$no = new Answer();
		$no->setSubmissionId(3);
		$no->setText(json_encode([10 => 'no']));
		$own = new Answer();
		$own->setSubmissionId(4);
		$own->setText(json_encode([10 => 'yes']));
		$this->answerMapper->method('findByQuestion')->with(1)->willReturn([$broken, $no, $own]);

		$this->submissionService->enforceDatePollSlotLimit($this->datePollQuestion(1), 4);
		$this->addToAssertionCount(1);
	}

	public function testEnforceDatePollSlotLimitNamesARemovedSlotByItsId(): void {
		$this->answerMapper->method('findByQuestion')->with(1)->willReturn($this->datePollYesAnswers(12, 2));

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Option "12" already has 1 yes.');

		$this->submissionService->enforceDatePollSlotLimit($this->datePollQuestion(1), 2);
	}

	private function datePollQuestion(int $slotLimit): array {
		return [[
			'id' => 1,
			'type' => 'datepoll',
			'text' => 'When can you meet?',
			'isRequired' => false,
			'extraSettings' => [
				'allowMaybe' => true,
				'yesLimitPerPerson' => 1,
				'yesLimitPerSlot' => $slotLimit,
			],
			'options' => [
				['id' => 10, 'text' => '2026-11-17 10:00'],
				['id' => 11, 'text' => '2026-11-17 14:00'],
			],
		]];
	}

	/**
	 * @return list<Answer>
	 */
	private function datePollYesAnswers(int $optionId, int $count): array {
		$answers = [];
		for ($submissionId = 1; $submissionId <= $count; $submissionId++) {
			$answer = new Answer();
			$answer->setSubmissionId($submissionId);
			$answer->setText(json_encode([$optionId => 'yes']));
			$answers[] = $answer;
		}

		return $answers;
	}

	public static function dataValidateSubmissionAnswerKeys(): array {
		$choice = ['id' => 7, 'type' => 'multiple_unique', 'text' => 'q7', 'isRequired' => false, 'extraSettings' => [], 'options' => [['id' => 46], ['id' => 47]]];
		$checkbox = ['id' => 7, 'type' => 'multiple', 'text' => 'q7', 'isRequired' => false, 'extraSettings' => [], 'options' => [['id' => 46], ['id' => 47]]];
		$short = ['id' => 7, 'type' => 'short', 'text' => 'q7', 'isRequired' => false, 'extraSettings' => []];
		return [
			'leading zero key' => [[$choice], ['7' => ['46'], '07' => ['46']]],
			'decimal key' => [[$choice], ['7' => ['46'], '7.0' => ['47']]],
			'padded key' => [[$short], [' 7' => ['text']]],
			'same option twice' => [[$checkbox], ['7' => ['46', '46']]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataValidateSubmissionAnswerKeys')]
	public function testValidateSubmissionRejectsAmbiguousAnswers(array $questions, array $answers): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->submissionService->validateSubmission($questions, $answers, 'admin', 1);
	}
};
