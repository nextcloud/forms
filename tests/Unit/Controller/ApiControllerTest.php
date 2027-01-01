<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Controller;

/**
 * mock is_uploaded_file() function used in services
 * @param string|bool|null $filename the value that should be returned when called
 */
function is_uploaded_file(string|bool|null $filename) {
	static $value;
	if ($filename === false || $filename === true || $filename === null) {
		$value = $filename;

		return false;
	}

	if (is_null($value)) {
		return \is_uploaded_file($filename);
	}

	return $value;
}

namespace OCA\Forms\Tests\Unit\Controller;

use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
use OCA\Forms\BackgroundJob\SyncSubmissionsWithLinkedFileJob;
use OCA\Forms\Constants;
use OCA\Forms\Controller\ApiController;
use OCA\Forms\Db\Answer;
use OCA\Forms\Db\AnswerMapper;
use OCA\Forms\Db\FavoriteMapper;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Option;
use OCA\Forms\Db\OptionMapper;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Db\Share;
use OCA\Forms\Db\Submission;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Db\UploadedFile;
use OCA\Forms\Db\UploadedFileMapper;
use OCA\Forms\Exception\InvalidFormFileException;
use OCA\Forms\Exception\NoSuchFormException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\ConfirmationEmailService;
use OCA\Forms\Service\FormColorService;
use OCA\Forms\Service\FormFileService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\MediaService;
use OCA\Forms\Service\SubmissionService;
use OCA\Forms\Service\TeamFormsService;
use OCA\Forms\Service\TemplateService;
use OCA\Forms\Service\UploadedFilesShareService;
use OCA\Forms\Tests\Unit\AuditLog\AuditEvents;
use OCA\Forms\Tests\Unit\CorrelationIdsTrait;
use OCA\Forms\Tests\Unit\UserFolderMockTrait;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\IMapperException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IStorage;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ApiControllerTest extends TestCase {
	use CorrelationIdsTrait;
	use UserFolderMockTrait;

	private ApiController $apiController;
	private AnswerMapper|MockObject $answerMapper;
	private FormMapper|MockObject $formMapper;
	private OptionMapper|MockObject $optionMapper;
	private QuestionMapper|MockObject $questionMapper;
	private bool $inTransaction = false;
	private SubmissionMapper|MockObject $submissionMapper;
	private ConfirmationEmailService|MockObject $confirmationEmailService;
	private ConfigService|MockObject $configService;
	private FormsService|MockObject $formsService;
	private FilePathHelper|MockObject $filePathHelper;
	private SubmissionService|MockObject $submissionService;
	private LoggerInterface|MockObject $logger;
	private IRequest|MockObject $request;
	private IUserManager|MockObject $userManager;
	private MediaService|MockObject $mediaService;
	private FormColorService|MockObject $formColorService;
	private IL10N|MockObject $l10n;
	private IRootFolder|MockObject $storage;
	private UploadedFileMapper|MockObject $uploadedFileMapper;
	private IMimeTypeDetector|MockObject $mimeTypeDetector;
	private IJobList|MockObject $jobList;
	private FavoriteMapper|MockObject $favoriteMapper;
	private FormFileService|MockObject $formFileService;
	private TemplateService|MockObject $templateService;
	private ISecureRandom|MockObject $secureRandom;
	private IEventDispatcher|MockObject $eventDispatcher;
	/** @var list<object> */
	private array $dispatchedEvents = [];

	private TeamFormsService|MockObject $teamFormsService;
	private UploadedFilesShareService|MockObject $uploadedFilesShareService;
	private CirclesService|MockObject $circlesService;
	private bool $hasStorage = true;
	private bool $mediaAllowed = true;
	/** @var list<string> users with the rights of the owner of every form */
	private array $teamAdmins = [];

	public function setUp(): void {
		parent::setUp();

		$this->answerMapper = $this->createMock(AnswerMapper::class);
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->optionMapper = $this->createMock(OptionMapper::class);
		$this->questionMapper = $this->createMock(QuestionMapper::class);
		$this->questionMapper->method('findByIds')->willReturnCallback(function (array $ids): array {
			$questions = [];
			foreach (array_unique($ids) as $id) {
				try {
					$questions[] = $this->questionMapper->findById($id);
				} catch (IMapperException) {
				}
			}
			return $questions;
		});
		$this->questionMapper->method('inTransaction')->willReturnCallback(function (callable $fn): mixed {
			$this->inTransaction = true;
			try {
				return $fn();
			} finally {
				$this->inTransaction = false;
			}
		});
		$this->submissionMapper = $this->createMock(SubmissionMapper::class);
		$this->confirmationEmailService = $this->createMock(ConfirmationEmailService::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->formsService->method('isFormOwner')
			->willReturnCallback(fn (Form $form, ?string $userId = null): bool => $form->getOwnerId() === ($userId ?? 'currentUser') || in_array($userId, $this->teamAdmins, true));
		$this->formsService->method('withMediaShownToUser')->willReturnArgument(0);
		$this->teamFormsService = $this->createMock(TeamFormsService::class);
		$this->uploadedFilesShareService = $this->createMock(UploadedFilesShareService::class);
		$this->circlesService = $this->createMock(CirclesService::class);
		$this->filePathHelper = $this->createMock(FilePathHelper::class);
		$this->filePathHelper->method('getStorageFolder')
			->willReturnCallback(fn (Form $form): Folder => $this->storage->getUserFolder($form->getOwnerId()));
		$this->filePathHelper->method('hasStorage')->willReturnCallback(fn (): bool => $this->hasStorage);
		$this->mediaService = $this->createMock(MediaService::class);
		$this->formColorService = $this->createMock(FormColorService::class);
		$this->mediaService->method('withEditableShares')->willReturnArgument(0);
		$this->mediaService->method('isAllowedOnForm')->willReturnCallback(fn (): bool => $this->mediaAllowed);
		$this->submissionService = $this->createMock(SubmissionService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->request = $this->createMock(IRequest::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->expects($this->any())
			->method('t')
			->willReturnCallback(static fn (string $text, array $parameters = []): string => $parameters === [] ? $text : vsprintf($text, $parameters));
		$this->storage = $this->createMock(IRootFolder::class);
		$this->uploadedFileMapper = $this->createMock(UploadedFileMapper::class);
		$this->mimeTypeDetector = $this->createMock(IMimeTypeDetector::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->favoriteMapper = $this->createMock(FavoriteMapper::class);
		$this->formFileService = $this->createMock(FormFileService::class);
		$this->templateService = $this->createMock(TemplateService::class);
		$this->secureRandom = $this->createMock(ISecureRandom::class);
		$this->secureRandom->method('generate')->willReturn('abcdefghijklmnopqrstuvwxyz012345');
		$this->dispatchedEvents = [];
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (object $event): void {
				$this->dispatchedEvents[] = $event;
			});

		$this->apiController = new ApiController(
			'forms',
			$this->request,
			$this->createUserSession(),
			$this->answerMapper,
			$this->formMapper,
			$this->optionMapper,
			$this->questionMapper,
			$this->submissionMapper,
			$this->confirmationEmailService,
			$this->configService,
			$this->formsService,
			$this->formColorService,
			$this->mediaService,
			$this->submissionService,
			$this->l10n,
			$this->logger,
			$this->userManager,
			$this->storage,
			$this->uploadedFileMapper,
			$this->mimeTypeDetector,
			$this->jobList,
			$this->secureRandom,
			new AuditLogger($this->eventDispatcher),
			$this->filePathHelper,
			$this->favoriteMapper,
			$this->formFileService,
			$this->templateService,
			$this->teamFormsService,
			$this->uploadedFilesShareService,
			$this->circlesService,
		);
	}

	private function expectNoAuditLog(): void {
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');
	}

	/**
	 * @param list<array{Operation, string, array<string, mixed>}> $expected operation, message and parameters of each audit log entry, in order
	 */
	private function assertAuditLogged(array $expected): void {
		$events = array_values(array_filter($this->dispatchedEvents, static fn (object $event): bool => $event instanceof CriticalActionPerformedEvent));
		$this->assertSame(
			array_map(static fn (array $entry): array => [$entry[1], $entry[2]], $expected),
			array_map(static fn (CriticalActionPerformedEvent $event): array => [$event->getLogMessage(), $event->getParameters()], $events),
		);
		foreach ($events as $i => $event) {
			$this->assertTrue(AuditEvents::hasOperation($event, $expected[$i][0]->value));
		}
	}

	/**
	 * Helper factory to prevent duplicated code
	 */
	protected function createUserSession() {
		$userSession = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('currentUser');
		$userSession->expects($this->once())
			->method('getUser')
			->willReturn($user);
		return $userSession;
	}

	/**
	 * Factory to create a validator used to compare forms passed as parameters
	 * Required as the timestamps might differ
	 */
	public static function createFormValidator(array $expected) {
		return function ($form) use ($expected): bool {
			self::assertInstanceOf(Form::class, $form);
			$read = $form->read();
			unset($read['created']);
			self::assertEquals($expected, $read);
			return true;
		};
	}

	/**
	 * Helper function to throw exceptions
	 * Required as PHP 7 does not allow throwing in expressions (e.g. `fn(): foo => throw ...`)
	 */
	public function throwMockedException(string $class) {
		throw $this->createMock($class);
	}

	public function testGetSubmissions_invalidForm() {
		// Simulate the service throwing the correct exception type
		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willThrowException(new NoSuchFormException('Could not find form'));

		$this->expectException(NoSuchFormException::class);
		$this->apiController->getSubmissions(1);
	}

	public function testGetSubmissions_noPermissions() {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willThrowException(new NoSuchFormException('The current user has no permission to get the results for this form'));

		$this->expectException(NoSuchFormException::class);
		$this->apiController->getSubmissions(1);
	}

	public static function dataGetSubmissions() {
		return [
			'anon' => [
				'submissions' => [
					['userId' => 'anon-user-1']
				],
				'questions' => [['id' => 1, 'name' => 'questions', 'type' => Constants::ANSWER_TYPE_SHORT]],
				'expected' => [
					'submissions' => [
						[
							'userId' => 'anon-user-1',
							'userDisplayName' => 'Anonymous response',
						]
					],
					'questions' => [
						[
							'id' => 1,
							'name' => 'questions',
							'type' => Constants::ANSWER_TYPE_SHORT,
							'extraSettings' => new \stdClass(),
						],
					],
					'filteredSubmissionsCount' => 1,
				]
			],
			'user' => [
				'submissions' => [
					['userId' => 'jdoe']
				],
				'questions' => [['id' => 1, 'name' => 'questions', 'type' => Constants::ANSWER_TYPE_SHORT]],
				'expected' => [
					'submissions' => [
						[
							'userId' => 'jdoe',
							'userDisplayName' => 'jdoe',
						]
					],
					'questions' => [
						[
							'id' => 1,
							'name' => 'questions',
							'type' => Constants::ANSWER_TYPE_SHORT,
							'extraSettings' => new \stdClass(),
						],
					],
					'filteredSubmissionsCount' => 1,
				]
			],
			'display-only questions are filtered out' => [
				'submissions' => [
					['userId' => 'jdoe']
				],
				'questions' => [
					['id' => 1, 'name' => 'questions', 'type' => Constants::ANSWER_TYPE_SHORT],
					['id' => 2, 'name' => 'section', 'type' => Constants::ANSWER_TYPE_SECTION],
					['id' => 3, 'name' => 'content', 'type' => Constants::ANSWER_TYPE_CONTENT],
				],
				'expected' => [
					'submissions' => [
						[
							'userId' => 'jdoe',
							'userDisplayName' => 'jdoe',
						]
					],
					'questions' => [
						[
							'id' => 1,
							'name' => 'questions',
							'type' => Constants::ANSWER_TYPE_SHORT,
							'extraSettings' => new \stdClass(),
						],
					],
					'filteredSubmissionsCount' => 1,
				]
			]
		];
	}

	/**
	 * @dataProvider dataGetSubmissions
	 */
	public function testGetSubmissions(array $submissions, array $questions, array $expected) {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('otherUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willReturn($form);

		$this->submissionService->expects($this->once())
			->method('getSubmissions')
			->with(1)
			->willReturn($submissions);

		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with(1)
			->willReturn($questions);
		$this->formsService->expects($this->once())
			->method('withMediaShownToUser')
			->with($questions, false);

		$this->submissionMapper->expects($this->once())
			->method('countSubmissions')
			->with(1)
			->willReturn(1);

		$this->assertEquals(new DataResponse($expected), $this->apiController->getSubmissions(1));
	}

	public function testGetSummary_noPermissions(): void {
		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willThrowException(new NoSuchFormException('The current user has no permission to get the results for this form'));

		$this->submissionService->expects($this->never())
			->method('getSummary');

		$this->expectException(NoSuchFormException::class);
		$this->apiController->getSummary(1);
	}

	public static function dataGetSummary(): array {
		return [
			'results permission summarizes all submissions' => [[Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS], null],
			'respondent summarizes own submissions' => [[Constants::PERMISSION_SUBMIT], 'currentUser'],
		];
	}

	/**
	 * @dataProvider dataGetSummary
	 */
	public function testGetSummary(array $permissions, ?string $expectedUserId): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('otherUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willReturn($form);
		$this->formsService->method('getPermissions')
			->with($form)
			->willReturn($permissions);
		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with(1)
			->willReturn([
				['id' => 6, 'type' => Constants::ANSWER_TYPE_SECTION, 'name' => '', 'extraSettings' => []],
				['id' => 7, 'type' => Constants::ANSWER_TYPE_SHORT, 'name' => 'q', 'extraSettings' => []],
			]);
		$this->formsService->method('canEditForm')
			->with($form)
			->willReturn(false);
		$this->formsService->expects($this->once())
			->method('withMediaShownToUser')
			->with($this->anything(), false);

		$summaries = [['questionId' => 7, 'noResponse' => 0, 'answers' => [['text' => 'Hi']]]];
		$this->submissionService->expects($this->once())
			->method('getSummary')
			->with(1, $expectedUserId)
			->willReturn(['submissionsCount' => 1, 'summaries' => $summaries]);

		$this->assertEquals(new DataResponse([
			'questions' => [['id' => 7, 'type' => Constants::ANSWER_TYPE_SHORT, 'name' => 'q', 'extraSettings' => new \stdClass()]],
			'submissionsCount' => 1,
			'summaries' => $summaries,
		]), $this->apiController->getSummary(1));
	}

	public function testGetPublicSummary_withoutSummaryShare(): void {
		$this->formsService->expects($this->once())
			->method('getPublicResultsShare')
			->with(1, 'abcdefghijklmnop')
			->willThrowException(new NoSuchFormException('Could not find form'));
		$this->submissionService->expects($this->never())
			->method('getSummary');

		$response = $this->apiController->getPublicSummary(1, 'abcdefghijklmnop');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertTrue($response->isThrottled());
	}

	public static function dataGetPublicSummary(): array {
		return [
			'summary only: totals' => [[Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY], [7]],
			'with responses: totals and text answers, no files' => [[Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY, Constants::PERMISSION_RESULTS_RESPONSES], [7, 8]],
		];
	}

	/**
	 * @dataProvider dataGetPublicSummary
	 */
	public function testGetPublicSummary(array $permissions, array $expectedQuestionIds): void {
		$share = new Share();
		$share->setFormId(1);
		$share->setPermissions($permissions);
		$questions = [
			['id' => 7, 'type' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE, 'extraSettings' => ['shuffleOptions' => false]],
			['id' => 8, 'type' => Constants::ANSWER_TYPE_SHORT, 'extraSettings' => ['shuffleOptions' => false]],
			['id' => 9, 'type' => Constants::ANSWER_TYPE_FILE, 'extraSettings' => ['shuffleOptions' => false]],
		];
		$summaries = [
			7 => ['questionId' => 7, 'noResponse' => 0, 'counts' => [['text' => 'A', 'count' => 2]]],
			8 => ['questionId' => 8, 'noResponse' => 1, 'answers' => [['text' => 'My name is Jane']]],
			9 => ['questionId' => 9, 'noResponse' => 1, 'answers' => [['text' => 'cv.pdf', 'fileId' => 12]]],
		];

		$this->formsService->expects($this->once())
			->method('getPublicResultsShare')
			->with(1, 'abcdefghijklmnop')
			->willReturn($share);
		$this->formsService->method('getQuestions')
			->with(1)
			->willReturn($questions);
		$this->formsService->expects($this->once())
			->method('withMediaShownToUser')
			->with($questions, false);
		$this->submissionService->expects($this->once())
			->method('getSummary')
			->with(1, null, $expectedQuestionIds, true)
			->willReturn(['submissionsCount' => 2, 'summaries' => array_map(static fn (int $id) => $summaries[$id], $expectedQuestionIds)]);

		$this->assertEquals(new DataResponse([
			'questions' => $questions,
			'submissionsCount' => 2,
			'summaries' => array_map(static fn (int $id) => $summaries[$id], $expectedQuestionIds),
		]), $this->apiController->getPublicSummary(1, 'abcdefghijklmnop'));
	}

	public function testGetPublicSummary_hidesVoterUserIds(): void {
		$share = new Share();
		$share->setFormId(1);
		$share->setPermissions([Constants::PERMISSION_RESULTS_SUMMARY, Constants::PERMISSION_RESULTS_RESPONSES]);
		$questions = [['id' => 7, 'type' => Constants::ANSWER_TYPE_DATEPOLL, 'extraSettings' => []]];

		$this->formsService->method('getPublicResultsShare')->willReturn($share);
		$this->formsService->method('getQuestions')->willReturn($questions);
		$this->userManager->method('getDisplayName')->willReturnMap([['jdoe', 'Jane Doe'], ['deleted.user@example.com', null]]);
		$this->submissionService->method('getSummary')
			->willReturn(['submissionsCount' => 3, 'summaries' => [
				['questionId' => 7, 'noResponse' => 0, 'votes' => [
					['submissionId' => 1, 'userId' => 'jdoe', 'userDisplayName' => 'Jane Doe', 'text' => '{"1":"yes"}'],
					['submissionId' => 2, 'userId' => 'deleted.user@example.com', 'userDisplayName' => 'deleted.user@example.com', 'text' => '{"1":"no"}'],
					['submissionId' => 3, 'userId' => 'anon-user-1', 'userDisplayName' => 'Anonymous response', 'text' => '{"1":"yes"}'],
				]],
			]]);

		$this->assertSame([
			['submissionId' => 1, 'userId' => '', 'userDisplayName' => 'Jane Doe', 'text' => '{"1":"yes"}'],
			['submissionId' => 2, 'userId' => '', 'userDisplayName' => 'Anonymous response', 'text' => '{"1":"no"}'],
			['submissionId' => 3, 'userId' => '', 'userDisplayName' => 'Anonymous response', 'text' => '{"1":"yes"}'],
		], $this->apiController->getPublicSummary(1, 'abcdefghijklmnop')->getData()['summaries'][0]['votes']);
	}

	public function testGetPublicSubmissions_withoutResponsesPermission(): void {
		$share = new Share();
		$share->setFormId(1);
		$share->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY]);
		$this->formsService->expects($this->once())
			->method('getPublicResultsShare')
			->with(1, 'abcdefghijklmnop')
			->willReturn($share);
		$this->submissionService->expects($this->never())
			->method('getSubmissions');

		$response = $this->apiController->getPublicSubmissions(1, 'abcdefghijklmnop');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertTrue($response->isThrottled());
	}

	public function testGetPublicSubmissions(): void {
		$share = new Share();
		$share->setFormId(1);
		$share->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY, Constants::PERMISSION_RESULTS_RESPONSES]);
		$this->formsService->method('getPublicResultsShare')->willReturn($share);
		$this->formsService->method('getQuestions')
			->with(1)
			->willReturn([
				['id' => 8, 'name' => 'name', 'type' => Constants::ANSWER_TYPE_SHORT, 'extraSettings' => ['shuffleOptions' => false]],
				['id' => 9, 'name' => 'cv', 'type' => Constants::ANSWER_TYPE_FILE, 'extraSettings' => ['shuffleOptions' => false]],
			]);
		$this->formsService->expects($this->once())
			->method('withMediaShownToUser')
			->with($this->anything(), false);
		$this->submissionService->expects($this->once())
			->method('getSubmissions')
			->with(1, null, null, 1000, 40)
			->willReturn([
				['id' => 3, 'formId' => 1, 'userId' => 'jdoe', 'timestamp' => 123, 'answers' => [
					['id' => 1, 'submissionId' => 3, 'fileId' => null, 'questionId' => 8, 'text' => 'Jane'],
					['id' => 2, 'submissionId' => 3, 'fileId' => 12, 'questionId' => 9, 'text' => 'cv.pdf'],
				]],
				['id' => 4, 'formId' => 1, 'userId' => 'anon-user-abc', 'timestamp' => 456, 'answers' => []],
				['id' => 5, 'formId' => 1, 'userId' => 'deleted.user@example.com', 'timestamp' => 789, 'answers' => []],
			]);
		$this->submissionMapper->method('countSubmissions')->with(1)->willReturn(42);
		$this->userManager->method('getDisplayName')->willReturnMap([['jdoe', 'Jane Doe'], ['deleted.user@example.com', null]]);

		$data = $this->apiController->getPublicSubmissions(1, 'abcdefghijklmnop', 5000, 40)->getData();

		$this->assertSame(42, $data['filteredSubmissionsCount']);
		$this->assertSame([
			['id' => 3, 'formId' => 1, 'timestamp' => 123, 'answers' => [
				['id' => 1, 'submissionId' => 3, 'fileId' => null, 'questionId' => 8, 'text' => 'Jane', 'questionName' => 'name'],
			], 'userDisplayName' => 'Jane Doe'],
			['id' => 4, 'formId' => 1, 'timestamp' => 456, 'answers' => [], 'userDisplayName' => 'Anonymous response'],
			['id' => 5, 'formId' => 1, 'timestamp' => 789, 'answers' => [], 'userDisplayName' => 'Anonymous response'],
		], $data['submissions']);
	}

	public function testGetSubmissions_limitIsCapped(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('otherUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willReturn($form);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_RESULTS, Constants::PERMISSION_EDIT]);
		$this->formsService->expects($this->once())
			->method('withMediaShownToUser')
			->with($this->anything(), true);

		// An overly large limit must be clamped to SUBMISSIONS_LIMIT_MAX
		$this->submissionService->expects($this->once())
			->method('getSubmissions')
			->with(1, null, null, Constants::SUBMISSIONS_LIMIT_MAX, 0)
			->willReturn([]);

		$this->submissionMapper->expects($this->once())
			->method('countSubmissions')
			->with(1)
			->willReturn(0);

		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with(1)
			->willReturn([]);

		$this->apiController->getSubmissions(1, limit: 100000);
	}

	public function testGetSubmissions_limitFloorIsOne(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('otherUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willReturn($form);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_RESULTS]);

		// A non-positive limit must be floored to 1
		$this->submissionService->expects($this->once())
			->method('getSubmissions')
			->with(1, null, null, 1, 0)
			->willReturn([]);

		$this->submissionMapper->expects($this->once())
			->method('countSubmissions')
			->with(1)
			->willReturn(0);

		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with(1)
			->willReturn([]);

		$this->apiController->getSubmissions(1, limit: 0);
	}

	public function testGetSubmissions_nullLimitStaysNull(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('otherUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willReturn($form);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_RESULTS]);

		// null limit is preserved so the summary view can load all submissions
		$this->submissionService->expects($this->once())
			->method('getSubmissions')
			->with(1, null, null, null, 0)
			->willReturn([]);

		$this->submissionMapper->expects($this->once())
			->method('countSubmissions')
			->with(1)
			->willReturn(0);

		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with(1)
			->willReturn([]);

		$this->apiController->getSubmissions(1);
	}

	public static function dataGetSubmissions_dateFilters(): array {
		return [
			'all submissions' => [[Constants::PERMISSION_RESULTS], null],
			'own submissions' => [[Constants::PERMISSION_SUBMIT], 'currentUser'],
		];
	}

	/**
	 * @dataProvider dataGetSubmissions_dateFilters
	 */
	public function testGetSubmissions_dateFilters(array $permissions, ?string $userId): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('otherUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willReturn($form);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn($permissions);

		$this->submissionService->expects($this->once())
			->method('getSubmissions')
			->with(1, $userId, null, null, 0, 2000, 1000)
			->willReturn([]);

		$this->submissionMapper->expects($this->once())
			->method('countSubmissions')
			->with(1, $userId, null, 2000, 1000)
			->willReturn(0);

		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with(1)
			->willReturn([]);

		$this->apiController->getSubmissions(1, before: 2000, after: 1000);
	}

	public function testGetSubmissions_dateFiltersRejectedForFileDownload(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('otherUser');

		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('getPermissions')->willReturn([Constants::PERMISSION_RESULTS]);
		$this->submissionService->expects($this->never())->method('getSubmissionsData');
		$this->expectNoAuditLog();

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->getSubmissions(1, fileFormat: 'csv', after: 1000);
	}

	public static function dataGetSubmissionsRejectsTimestampsOutOfRange(): array {
		return [
			'milliseconds after' => [null, 1700000000000],
			'milliseconds before' => [1700000000000, null],
			'negative before' => [-1, null],
			'negative after' => [null, -1],
		];
	}

	/**
	 * @dataProvider dataGetSubmissionsRejectsTimestampsOutOfRange
	 */
	public function testGetSubmissions_rejectsTimestampsOutOfRange(?int $before, ?int $after): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('getPermissions')->willReturn([Constants::PERMISSION_RESULTS]);
		$this->submissionService->expects($this->never())->method('getSubmissions');
		$this->submissionMapper->expects($this->never())->method('countSubmissions');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->getSubmissions(1, before: $before, after: $after);
	}

	public function testGetSubmissions_fileDownloadChecksPermissionBeforeDateFilters(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('otherUser');

		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('getPermissions')->willReturn([Constants::PERMISSION_SUBMIT]);
		$this->submissionService->expects($this->never())->method('getSubmissionsData');

		$this->expectException(NoSuchFormException::class);
		$this->expectExceptionCode(Http::STATUS_FORBIDDEN);
		$this->apiController->getSubmissions(1, fileFormat: 'csv', after: 1000);
	}

	public function testExportSubmissions_invalidForm() {
		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(99, Constants::PERMISSION_RESULTS)
			->willThrowException(new NoSuchFormException('Could not find form'));

		$this->expectException(NoSuchFormException::class);
		$this->apiController->getSubmissions(99, fileFormat: 'csv');
	}

	public function testExportSubmissions_noPermissions() {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willThrowException(new NoSuchFormException('The current user has no permission to get the results for this form'));

		$this->expectException(NoSuchFormException::class);
		$this->apiController->getSubmissions(1, fileFormat: 'csv');
	}

	public function testExportSubmissions_noExportPermissions() {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willReturn($form);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_SUBMIT]);

		$this->expectNoAuditLog();
		$this->expectException(NoSuchFormException::class);
		$this->apiController->getSubmissions(1, fileFormat: 'csv');
	}

	public function testExportSubmissions() {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willReturn($form);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]);

		$csv = 'foo,bar';
		$this->submissionService->expects($this->once())
			->method('getSubmissionsData')
			->with($form, 'csv')
			->willReturn($csv);

		$fileName = 'foo.csv';
		$this->formsService->expects($this->once())
			->method('getFileName')
			->with($form, 'csv')
			->willReturn($fileName);

		$this->assertEquals(new DataDownloadResponse($csv, $fileName, 'text/csv'), $this->apiController->getSubmissions(1, fileFormat: 'csv'));
		$this->assertAuditLogged([
			[Operation::ResultsDownloaded, 'Results of form %s were downloaded as %s', ['formId' => 1, 'fileFormat' => 'csv']],
		]);
	}

	public function testExportSubmissionsToCloud_invalidForm() {
		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willThrowException(new NoSuchFormException('Could not find form'));
		$this->expectException(NoSuchFormException::class);
		$this->apiController->exportSubmissionsToCloud(1, '');
	}

	public function testExportSubmissionsToCloud_noExportPermissions() {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('someoneElse');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willReturn($form);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_SUBMIT]);

		$this->submissionService->expects($this->never())
			->method('writeFileToCloud');
		$this->expectNoAuditLog();

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->exportSubmissionsToCloud(1, '/', 'csv');
	}

	#[DataProvider('dataExportToLinkedFile')]
	public function testExportSubmissionsToTheLinkedFile(bool $exists): void {
		$form = Form::fromParams(['id' => 1, 'ownerId' => 'someoneElse', 'fileId' => 42, 'fileFormat' => 'ods']);
		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_RESULTS)->willReturn($form);
		$this->formsService->method('getPermissions')->willReturn([Constants::PERMISSION_RESULTS]);
		$this->submissionService->expects($this->never())->method('writeFileToCloud');
		$writing = $this->submissionService->expects($this->once())->method('writeLinkedFile')->with($form);
		if ($exists) {
			$file = $this->createMock(File::class);
			$file->method('getId')->willReturn(42);
			$file->method('getName')->willReturn('Survey.ods');
			$writing->willReturn($file);
		} else {
			$writing->willThrowException(new NotFoundException());
			$this->expectNoAuditLog();
			$this->expectException(OCSNotFoundException::class);
		}

		$this->assertEquals(new DataResponse('Survey.ods'), $this->apiController->exportSubmissionsToCloud(1));
		$this->assertAuditLogged([
			[Operation::ResultsExported, 'Results of form %s were exported to file %s', ['formId' => 1, 'fileId' => 42, 'fileName' => 'Survey.ods', 'fileFormat' => 'ods']],
		]);
	}

	public static function dataExportToLinkedFile(): array {
		return ['linked' => [true], 'missing' => [false]];
	}

	public function testExportSubmissionsToCloud(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willReturn($form);
		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]);

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$file->method('getName')->willReturn('Form 1 (responses).xlsx');
		$this->submissionService->expects($this->once())
			->method('writeFileToCloud')
			->with($form, '/Exports', 'xlsx')
			->willReturn($file);

		$this->assertEquals(new DataResponse('Form 1 (responses).xlsx'), $this->apiController->exportSubmissionsToCloud(1, '/Exports', 'xlsx'));
		$this->assertAuditLogged([
			[Operation::ResultsExported, 'Results of form %s were exported to file %s', [
				'formId' => 1,
				'fileId' => 42,
				'fileName' => 'Form 1 (responses).xlsx',
				'fileFormat' => 'xlsx',
			]],
		]);
	}

	public function testCreateNewForm_notAllowed() {
		$this->configService->expects($this->once())
			->method('canCreateForms')
			->willReturn(false);

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->newForm();
	}

	public static function dataTestCreateNewForm() {
		return [
			'forms' => ['expectedForm' => [
				'id' => 7,
				'state' => 0,
				'hash' => 'formHash',
				'title' => '',
				'description' => '',
				'ownerId' => 'currentUser',
				'teamId' => null,
				'access' => [
					'permitAllUsers' => false,
					'showToAllUsers' => false,
				],
				'expires' => 0,
				'opens' => 0,
				'isAnonymous' => false,
				'submitMultiple' => false,
				'showExpiration' => false,
				'lastUpdated' => 123456789,
				'submissionMessage' => null,
				'fileId' => null,
				'fileFormat' => null,
				'fileTechnicalKeys' => false,
				'allowEditSubmissions' => false,
				'lockedBy' => null,
				'lockedUntil' => null,
				'maxSubmissions' => null,
				'confirmationEmailEnabled' => false,
				'confirmationEmailSubject' => null,
				'confirmationEmailBody' => null,
				'confirmationEmailQuestionId' => null,
				'allowComments' => false,
				'shuffleQuestions' => false,
				'showProgressBar' => false,
				'headerImage' => null,
				'deletedAt' => null,
				'color' => null,
			]]
		];
	}

	/**
	 * @dataProvider dataTestCreateNewForm()
	 */
	public function testCreateNewForm($expectedForm) {
		$this->configService->expects($this->once())
			->method('canCreateForms')
			->willReturn(true);
		$this->formsService->expects($this->once())
			->method('generateFormHash')
			->willReturn('formHash');
		$expected = $expectedForm;
		$expected['id'] = null;
		// TODO fix test, currently unset because behaviour has changed
		$expected['state'] = null;
		$expected['lastUpdated'] = 0;
		$this->formMapper->expects($this->once())
			->method('insert')
			->with(self::callback(self::createFormValidator($expected)))
			->willReturnCallback(function ($form) {
				$form->setId(7);
				return $form;
			});
		$this->assertEquals(new DataResponse([], Http::STATUS_CREATED), $this->apiController->newForm());
		$this->assertAuditLogged([
			[Operation::FormCreated, 'Form %s was created by "%s"', ['formId' => 7, 'ownerId' => 'currentUser']],
		]);
	}

	public static function dataCloneForm_exceptions() {
		return [
			'disabled' => [
				'canCreate' => false,
				'callback' => fn ($id): Form => new Form(),
				'exception' => OCSForbiddenException::class
			],
			'not found' => [
				'canCreate' => true,
				'callback' => fn ($id): Form => throw new NoSuchFormException('Could not find form'),
				'exception' => NoSuchFormException::class
			],
			'not owned' => [
				'canCreate' => true,
				'callback' => fn ($id): Form => throw new NoSuchFormException('This form is not owned by the current user and user has no `edit` permission'),
				'exception' => NoSuchFormException::class
			]
		];
	}

	/**
	 * @dataProvider dataCloneForm_exceptions()
	 */
	public function testCloneForm_exceptions(bool $canCreate, $callback, string $exception) {
		$this->configService->expects($this->once())
			->method('canCreateForms')
			->willReturn($canCreate);
		$this->formsService->expects($canCreate ? $this->once() : $this->never())
			->method('getFormIfAllowed')
			->with(7, Constants::PERMISSION_EDIT)
			->willReturnCallback($callback);
		$this->expectNoAuditLog();
		$this->expectException($exception);
		$this->apiController->newForm(7);
	}

	public static function dataCloneForm() {
		return [
			'works' => [
				'old' => [
					'id' => 7,
					'title' => '',
					'hash' => 'old hash',
					'created' => null,
					'access' => [
						'permitAllUsers' => false,
						'showToAllUsers' => false,
					],
					'ownerId' => 'currentUser',
					'description' => '',
					'expires' => 0,
					'opens' => 1700000000,
					'isAnonymous' => false,
					'submitMultiple' => false,
					'showExpiration' => false
				],
				'new' => [
					'id' => 14,
					'title' => ' - Copy',
					'hash' => 'new hash',
					'access' => [
						'permitAllUsers' => false,
						'showToAllUsers' => false,
					],
					'ownerId' => 'currentUser',
					'description' => '',
					'expires' => 0,
					'opens' => 0,
					'isAnonymous' => false,
					'submitMultiple' => false,
					'showExpiration' => false
				]
			]
		];
	}

	/**
	 * @dataProvider dataCloneForm()
	 */
	public function testCloneForm($old, $new) {
		$this->configService->expects($this->once())
			->method('canCreateForms')
			->willReturn(true);

		$oldForm = Form::fromParams($old);
		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(7)
			->willReturn($oldForm);

		$this->formsService->expects($this->once())
			->method('generateFormHash')
			->willReturn('new hash');

		$read = $oldForm->read();
		unset($read['id']);
		$this->formMapper->expects($this->once())
			->method('insert')
			->with(self::callback(function ($form) {
				self::assertInstanceOf(Form::class, $form);
				self::assertNull($form->getId());
				self::assertEquals($form->getHash(), 'new hash');
				self::assertSame(0, $form->getOpens());
				$form->setId(14);
				return true;
			}));

		$this->questionMapper->expects($this->once())
			->method('findByForm')
			->with(7)
			->willReturn([]);

		$this->assertEquals(new DataResponse([], Http::STATUS_CREATED), $this->apiController->newForm(7));
		$this->assertAuditLogged([
			[Operation::FormCreated, 'Form %s was created by "%s" as a copy of form %s', ['formId' => 14, 'ownerId' => 'currentUser', 'sourceFormId' => 7]],
		]);
	}

	private function formAccess(bool $hasUserAccess = true, bool $hasFormExpired = false, bool $canSubmit = true) {
		$this->formsService
			->method('hasUserAccess')
			->willReturn($hasUserAccess);

		$this->formsService
			->method('hasFormExpired')
			->willReturn($hasFormExpired);

		$this->formsService
			->method('canSubmit')
			->willReturn($canSubmit);
	}

	public static function dataUploadFiles(): array {
		return [
			'stored' => [false],
			'files cannot be stored' => [true],
		];
	}

	/**
	 * @dataProvider dataUploadFiles
	 */
	public function testUploadFiles(bool $refused) {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId('currentUser');
		$question = Question::fromParams(['formId' => 1, 'type' => Constants::ANSWER_TYPE_FILE]);

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		$this->questionMapper->expects($this->once())
			->method('findById')
			->with(10)
			->willReturn($question);

		$this->request->expects($this->once())
			->method('getUploadedFile')
			->with('files')
			->willReturn([
				'size' => [100],
				'tmp_name' => [tempnam('/tmp', 'test')],
				'name' => ['file.txt'],
				'error' => [0],
			]);

		$this->formsService->expects($this->once())
			->method('canSubmit')
			->with($form)
			->willReturn(true);

		\OCA\Forms\Controller\is_uploaded_file(true);

		$file = $this->createMock(File::class);
		$file->expects($refused ? $this->never() : $this->once())
			->method('getId')
			->willReturn(100);

		$folder = $this->createMock(Folder::class);
		$folder->method('getFreeSpace')->willReturn(-3);
		$folder->method('getStorage')->willReturn($this->createMock(IStorage::class));
		$folder->method('getNonExistingName')->willReturnArgument(0);
		$folder->expects($refused ? $this->never() : $this->once())
			->method('newFile')
			->willReturn($file);

		$uploadFolder = $this->filePathHelper->expects($this->once())
			->method('getUploadFolder')
			->with($form, '');
		if ($refused) {
			$uploadFolder->willThrowException(new NotPermittedException());
			$this->logger->expects($this->once())->method('warning');
			$this->uploadedFileMapper->expects($this->never())->method('insert');
			$this->expectException(OCSBadRequestException::class);
		} else {
			$uploadFolder->willReturn($folder);
		}

		$this->apiController->uploadFiles(1, 10, '');
	}

	public static function dataUploadFilesNoFileQuestion(): array {
		return [
			'short question' => [Constants::ANSWER_TYPE_SHORT, false, OCSBadRequestException::class],
			'deleted file question' => [Constants::ANSWER_TYPE_FILE, true, OCSNotFoundException::class],
		];
	}

	/**
	 * @dataProvider dataUploadFilesNoFileQuestion
	 */
	public function testUploadFilesNoFileQuestion(string $type, bool $deleted, string $exception): void {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId('currentUser');

		$this->formsService->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);
		$this->formsService->method('canSubmit')
			->willReturn(true);
		$lookup = $this->questionMapper->method('findById')->with(10);
		if ($deleted) {
			$lookup->willThrowException(new DoesNotExistException('Question is deleted'));
		} else {
			$lookup->willReturn(Question::fromParams(['formId' => 1, 'type' => $type]));
		}
		$this->request->method('getUploadedFile')
			->with('files')
			->willReturn([
				'size' => [100],
				'tmp_name' => [tempnam('/tmp', 'test')],
				'name' => ['file.txt'],
				'error' => [0],
			]);
		$this->storage->expects($this->never())
			->method('getUserFolder');

		$this->expectException($exception);
		$this->apiController->uploadFiles(1, 10, '');
	}

	public function testNewSubmission_answers() {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId('admin');
		$form->setFileId(100);
		$form->setFileFormat('xlsx');

		$questions = [
			[
				'id' => 2,
				'type' => Constants::ANSWER_TYPE_MULTIPLE,
				'extraSettings' => ['allowOtherAnswer' => true],
				'options' => [
					['id' => 1, 'text' => 'test id 1'],
					['id' => 2, 'text' => 'test id 2'],
				],
			],
			[
				'id' => 3,
				'type' => Constants::ANSWER_TYPE_SHORT,
			],
			[
				'id' => 1,
				'type' => Constants::ANSWER_TYPE_MULTIPLE,
				'options' => [
					['id' => 3, 'text' => 'test id 3'],
					['id' => 4, 'text' => 'test id 4'],
				],
			],
			[
				'id' => 4,
				'name' => null,
				'text' => 'Dummy file question',
				'type' => Constants::ANSWER_TYPE_FILE,
				'options' => [],
				'extraSettings' => ['maxAllowedFilesCount' => 2],
			],
		];

		$answers = [
			1 => ['3'],
			2 => ['2', '5', Constants::QUESTION_EXTRASETTINGS_OTHER_PREFIX . 'other answer ' . Constants::QUESTION_EXTRASETTINGS_OTHER_PREFIX],
			3 => ['short anwer'],
			4 => [['uploadedFileId' => 100, 'uploadToken' => 'valid-upload-token']],
			5 => ['ignore unknown question'],
		];

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with(1)
			->willReturn($questions);

		$this->submissionService->expects($this->once())
			->method('validateSubmission')
			->with($questions, $answers, $this->callback(static fn (Form $form): bool => $form->getOwnerId() === 'admin'))
			->willReturnArgument(1);

		$this->formAccess();

		$this->submissionMapper->expects($this->once())
			->method('insert')
			->with($this->callback(function ($submission) {
				$submission->setId(12);
				return true;
			}));

		$this->answerMapper->expects($this->exactly(5))
			->method('insert')
			->with($this->callback(function ($answer) {
				if ($answer->getSubmissionId() !== 12) {
					return false;
				}

				switch ($answer->getQuestionId()) {
					case 1:
						if ($answer->getText() !== 'test id 3' || $answer->getOptionId() !== 3) {
							return false;
						}
						break;
					case 2:
						if (!in_array([$answer->getText(), $answer->getOptionId()], [['other answer ' . Constants::QUESTION_EXTRASETTINGS_OTHER_PREFIX, null], ['test id 2', 2]], true)) {
							return false;
						}
						break;
					case 3:
						if ($answer->getText() !== 'short anwer' || $answer->getOptionId() !== null) {
							return false;
						}
						break;
				}

				return true;
			}));

		$this->formsService->expects($this->once())
			->method('notifyNewSubmission');

		$this->jobList->expects($this->once())
			->method('add')
			->with(SyncSubmissionsWithLinkedFileJob::class, ['form_id' => 1]);

		$file = $this->createMock(File::class);

		$uploadedFile = new UploadedFile();
		$uploadedFile->setFileId(100);
		$this->uploadedFileMapper->expects($this->once())
			->method('getForSubmission')
			->with(100, 1, 4, 'valid-upload-token')
			->willReturn($uploadedFile);

		$this->filePathHelper->expects($this->once())
			->method('findUploadedFile')
			->with($form, 100)
			->willReturn($file);
		$file->expects($this->once())->method('move');

		$folder = $this->createMock(Folder::class);

		$this->filePathHelper->expects($this->once())
			->method('getUploadFolder')
			->with($form)
			->willReturn($folder);

		$this->apiController->newSubmission(1, $answers, '');
	}

	public function testNewSubmission_storesNoAnswersWhenAnOptionalQuestionWithJumpsIsLeftEmpty() {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId('admin');

		$this->formsService->method('loadFormForSubmission')->willReturn($form);
		$this->formsService->method('getQuestions')->willReturn([
			['id' => 1, 'correlationId' => self::q(1), 'type' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE, 'text' => 'q1', 'isRequired' => false, 'options' => [['id' => 10, 'correlationId' => self::o(10), 'text' => 'A'], ['id' => 11, 'correlationId' => self::o(11), 'text' => 'B']], 'extraSettings' => ['goTo' => [['option' => self::o(10), 'target' => self::q(3)], ['option' => self::o(11), 'target' => 'submit']]]],
			['id' => 2, 'correlationId' => self::q(2), 'type' => Constants::ANSWER_TYPE_SHORT, 'text' => 'q2', 'isRequired' => true, 'options' => [], 'extraSettings' => []],
			['id' => 3, 'correlationId' => self::q(3), 'type' => Constants::ANSWER_TYPE_SHORT, 'text' => 'q3', 'isRequired' => true, 'options' => [], 'extraSettings' => []],
		]);
		$this->formAccess();
		$this->submissionMapper->expects($this->once())->method('insert')
			->willReturnCallback(function ($submission) {
				$submission->setId(12);
				return $submission;
			});
		$this->answerMapper->expects($this->never())->method('insert');

		$response = $this->apiController->newSubmission(1, [2 => ['Rex']], '');
		$this->assertSame(201, $response->getStatus());
	}

	public function testNewSubmission_readOnlyAnswersReplaceSubmittedOnes(): void {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId('admin');
		$questions = [
			['id' => 1, 'type' => Constants::ANSWER_TYPE_SHORT, 'text' => 'fixed'],
			['id' => 2, 'type' => Constants::ANSWER_TYPE_SHORT, 'text' => 'free'],
		];
		$this->formsService->method('getReadOnlyAnswers')->with(1, 'token')->willReturn([1 => ['fixed'], 9 => ['of a deleted question']]);
		$this->formsService->method('loadFormForSubmission')->willReturn($form);
		$this->formsService->method('getQuestions')->willReturn($questions);
		$this->formAccess();
		$this->submissionMapper->method('insert')
			->willReturnCallback(function ($submission) {
				$submission->setId(12);
				return $submission;
			});
		$this->submissionService->method('getInvalidReadOnlyAnswers')->willReturn([]);
		$this->submissionService->expects($this->once())
			->method('validateSubmission')
			->with($questions, [1 => ['fixed'], 2 => ['mine']], $this->callback(static fn (Form $form): bool => $form->getOwnerId() === 'admin'))
			->willReturn([]);

		$response = $this->apiController->newSubmission(1, [1 => ['changed'], 2 => ['mine']], 'token');
		$this->assertSame(201, $response->getStatus());
	}

	public function testNewSubmission_invalidReadOnlyAnswer(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('admin');
		$this->formsService->method('getReadOnlyAnswers')->willReturn([1 => ['gone']]);
		$this->formsService->method('loadFormForSubmission')->willReturn($form);
		$this->formsService->method('getQuestions')->willReturn([['id' => 1]]);
		$this->submissionService->method('getInvalidReadOnlyAnswers')->with([['id' => 1]], [1 => ['gone']], 1)->willReturn([1]);
		$this->submissionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->newSubmission(1, [], 'token');
	}

	public function testNewSubmission_formNotFound() {
		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willThrowException(new NoSuchFormException('Could not find form'));
		$this->expectException(NoSuchFormException::class);
		$this->apiController->newSubmission(1, [], '');
	}

	/**
	 * Values for the formsService mock object for the following methods: hasUserAccess, hasFormExpired, canSubmit.
	 */
	public static function dataForCheckForbiddenException() {
		return [
			'user_dont_have_access_to_form' => [false, true, true, NoSuchFormException::class],
			'form_expired' => [true, true, true, OCSForbiddenException::class],
			'not_allowed_to_submit' => [true, false, false, OCSForbiddenException::class],
		];
	}

	/**
	 * @dataProvider dataForCheckForbiddenException()
	 */
	public function testNewSubmission_forbiddenException($hasUserAccess, $hasFormExpired, $canSubmit, $exception) {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('admin');

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willThrowException(new $exception);

		$this->formAccess($hasUserAccess, $hasFormExpired, $canSubmit);

		$this->expectException($exception);

		$this->apiController->newSubmission(1, [], '');
	}

	public static function dataNewSubmissionMaxSubmissionsAfterInsert(): array {
		return [
			'last free slot is kept' => [1, false],
			'a parallel submission took the last slot' => [2, true],
		];
	}

	public function testNewSubmissionRejectsReachedLimitBeforeInsert(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('admin');
		$form->setMaxSubmissions(1);
		$this->formsService->method('loadFormForSubmission')->willReturn($form);
		$this->formsService->method('getQuestions')->willReturn([]);
		$this->formsService->expects($this->once())->method('hasReachedMaxSubmissions')->with($form, 1)->willReturn(true);
		$this->submissionService->method('validateSubmission')->willReturn([]);
		$this->formAccess();
		$this->submissionMapper->method('countSubmissions')->with(1)->willReturn(1);
		$this->submissionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('Maximum number of submissions reached');
		$this->apiController->newSubmission(1, [], '');
	}

	/**
	 * @dataProvider dataNewSubmissionMaxSubmissionsAfterInsert
	 */
	public function testNewSubmission_maxSubmissionsCheckedAgainAfterInsert(int $countUpToOwnId, bool $rejected) {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId('admin');
		$form->setMaxSubmissions(1);

		$this->formsService->method('loadFormForSubmission')->willReturn($form);
		$this->formsService->method('getQuestions')->willReturn([
			['id' => 2, 'type' => Constants::ANSWER_TYPE_SHORT, 'text' => 'q2', 'isRequired' => false, 'options' => [], 'extraSettings' => []],
		]);
		$this->submissionService->method('validateSubmission')->willReturnArgument(1);
		$this->formAccess();

		$this->submissionMapper->method('countSubmissions')->with(1)->willReturn(0);
		$this->submissionMapper->expects($this->once())->method('insert')
			->willReturnCallback(function ($submission) {
				$submission->setId(12);
				return $submission;
			});
		$this->submissionMapper->expects($this->once())
			->method('countSubmissionsUpTo')
			->with(1, 12)
			->willReturn($countUpToOwnId);
		$this->submissionMapper->expects($rejected ? $this->once() : $this->never())
			->method('delete')
			->with($this->callback(fn ($submission) => $submission->getId() === 12));
		$this->answerMapper->expects($rejected ? $this->never() : $this->once())->method('insert');
		$this->formsService->expects($rejected ? $this->never() : $this->once())->method('notifyNewSubmission');

		if ($rejected) {
			$this->expectException(OCSForbiddenException::class);
			$this->expectExceptionMessage('Maximum number of submissions reached');
		}

		$response = $this->apiController->newSubmission(1, [2 => ['Rex']], '');
		$this->assertSame(201, $response->getStatus());
	}

	public function testNewSubmission_validateSubmission() {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('admin');

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with(1)
			->willReturn([]);

		$this->formAccess();

		$this->submissionService
			->method('validateSubmission')
			->willThrowException(new \InvalidArgumentException('error message'));

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('error message');

		$this->apiController->newSubmission(1, [], '');
	}

	public function testNewSubmission_datePollSlotOverLimitDeletesSubmission() {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId('admin');

		$questions = [[
			'id' => 7,
			'type' => Constants::ANSWER_TYPE_DATEPOLL,
			'text' => 'When',
			'extraSettings' => ['yesLimitPerSlot' => 1],
			'options' => [['id' => 10, 'text' => '1800000000']],
		]];
		$answers = [7 => ['10' => 'yes']];

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);
		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with(1)
			->willReturn($questions);
		$this->submissionService->method('validateSubmission')->willReturnArgument(1);
		$this->formAccess();

		$this->submissionMapper->expects($this->once())
			->method('insert')
			->with($this->callback(function ($submission) {
				$submission->setId(12);
				return true;
			}));
		$this->answerMapper->expects($this->once())
			->method('insert');

		$this->submissionService->expects($this->once())
			->method('enforceDatePollSlotLimit')
			->with($questions, 12)
			->willThrowException(new \InvalidArgumentException('Option "1800000000" already has 1 yes.'));

		$this->submissionMapper->expects($this->once())
			->method('deleteById')
			->with($form, 12);
		$this->formsService->expects($this->never())
			->method('notifyNewSubmission');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Option "1800000000" already has 1 yes.');

		$this->apiController->newSubmission(1, $answers, '');
	}

	public function testNewSubmission_failedAnswerInsertDeletesSubmission(): void {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId('admin');

		$questions = [['id' => 7, 'type' => Constants::ANSWER_TYPE_SHORT, 'text' => 'Name', 'options' => []]];

		$this->formsService->method('loadFormForSubmission')->willReturn($form);
		$this->formsService->method('getQuestions')->willReturn($questions);
		$this->submissionService->method('validateSubmission')->willReturnArgument(1);
		$this->formAccess();

		$this->submissionMapper->expects($this->once())
			->method('insert')
			->with($this->callback(function ($submission) {
				$submission->setId(12);
				return true;
			}));
		$exception = new \RuntimeException('Insert failed');
		$this->answerMapper->expects($this->once())
			->method('insert')
			->willThrowException($exception);

		$this->submissionMapper->expects($this->once())
			->method('deleteById')
			->with($form, 12);
		$this->formsService->expects($this->never())
			->method('notifyNewSubmission');

		try {
			$this->apiController->newSubmission(1, [7 => ['Jane']], '');
			$this->fail('Expected the insert exception');
		} catch (\RuntimeException $e) {
			$this->assertSame($exception, $e);
		}
	}

	public function testDeleteSubmissionNotFound() {
		$exception = $this->createMock(MapperException::class);

		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->expects(self::once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS_DELETE)
			->willReturn($form);

		$this->submissionMapper
			->expects($this->once())
			->method('findById')
			->with(42)
			->willThrowException($exception);

		// Not found as this is about the submission, not the form
		$this->expectException(OCSNotFoundException::class);
		$this->apiController->deleteSubmission(1, 42);
	}

	/**
	 * @dataProvider dataTestDeletePermission
	 */
	public function testDeleteSubmissionNoPermission($submissionData, $formData) {
		$submission = Submission::fromParams($submissionData);
		$form = Form::fromParams($formData);

		$this->submissionMapper
			->method('findById')
			->with(42)
			->willReturn($submission);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS_DELETE)
			->willReturn($form);

		$this->submissionMapper->expects($this->never())
			->method('deleteById');
		$this->expectNoAuditLog();

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->deleteSubmission(1, 42);
	}

	/**
	 * @dataProvider dataTestDeletePermission
	 */
	public function testDeleteSubmission($submissionData, $formData) {
		$submission = Submission::fromParams($submissionData);
		$form = Form::fromParams($formData);

		$this->submissionMapper
			->method('findById')
			->with(42)
			->willReturn($submission);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS_DELETE)
			->willReturn($form);

		$this->formsService
			->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn(Constants::PERMISSION_ALL);

		$this->submissionMapper
			->expects($this->once())
			->method('deleteById')
			->with($form, 42);

		$this->jobList->expects($this->once())
			->method('add')
			->with(SyncSubmissionsWithLinkedFileJob::class, ['form_id' => 1]);

		$this->assertEquals(new DataResponse(42), $this->apiController->deleteSubmission(1, 42));
		$this->assertAuditLogged([
			[Operation::SubmissionDeleted, 'Submission %s of form %s by "%s" was deleted', ['submissionId' => 42, 'formId' => 1, 'submissionUserId' => 'respondent']],
		]);
	}

	public static function dataTestDeletePermission() {
		return [
			[
				[
					'id' => 42,
					'formId' => 1,
					'userId' => 'respondent',
				],
				[
					'id' => 1,
					'title' => 'Name',
					'hash' => 'hash',
					'access' => [
						'permitAllUsers' => false,
						'showToAllUsers' => false,
					],
					'ownerId' => 'currentUser',
					'description' => '',
					'expires' => 0,
					'isAnonymous' => false,
					'submitMultiple' => false,
					'showExpiration' => false,
					'fileId' => 100,
				],
			]
		];
	}

	/**
	 * Test that a submitter with allowEditSubmissions but without
	 * PERMISSION_RESULTS_DELETE cannot bulk-delete all submissions.
	 */
	public function testDeleteAllSubmissionsNoPermission(): void {
		$form = Form::fromParams([
			'id' => 1,
			'title' => 'Test Form',
			'hash' => 'hash',
			'access' => [
				'permitAllUsers' => false,
				'showToAllUsers' => false,
			],
			'ownerId' => 'otherUser',
			'description' => '',
			'expires' => 0,
			'isAnonymous' => false,
			'submitMultiple' => false,
			'showExpiration' => false,
		]);

		// getFormIfAllowed passes (canDeleteResults returns true due to allowEditSubmissions)
		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS_DELETE)
			->willReturn($form);

		// But user only has submit permission, not results_delete
		$this->formsService
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_SUBMIT]);

		// Bulk delete must NOT be called
		$this->submissionMapper
			->expects($this->never())
			->method('deleteByForm');
		$this->expectNoAuditLog();

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->deleteAllSubmissions(1);
	}

	/**
	 * Test that the form owner can bulk-delete all submissions.
	 */
	public function testDeleteAllSubmissionsAsOwner(): void {
		$form = Form::fromParams([
			'id' => 1,
			'title' => 'Test Form',
			'hash' => 'hash',
			'access' => [
				'permitAllUsers' => false,
				'showToAllUsers' => false,
			],
			'ownerId' => 'currentUser',
			'description' => '',
			'expires' => 0,
			'isAnonymous' => false,
			'submitMultiple' => false,
			'showExpiration' => false,
			'fileId' => 100,
		]);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS_DELETE)
			->willReturn($form);

		$this->formsService
			->method('getPermissions')
			->with($form)
			->willReturn(Constants::PERMISSION_ALL);

		$this->submissionMapper
			->expects($this->once())
			->method('deleteByForm')
			->with($form)
			->willReturn(3);

		$this->jobList->expects($this->once())
			->method('add')
			->with(SyncSubmissionsWithLinkedFileJob::class, ['form_id' => 1]);

		$this->assertEquals(new DataResponse(1), $this->apiController->deleteAllSubmissions(1));
		$this->assertAuditLogged([
			[Operation::SubmissionsDeletedAll, 'All submissions of form %s were deleted', ['formId' => 1]],
		]);
	}

	/**
	 * Test that a collaborator with PERMISSION_RESULTS_DELETE can bulk-delete.
	 */
	public function testDeleteAllSubmissionsWithResultsDeletePermission(): void {
		$form = Form::fromParams([
			'id' => 1,
			'title' => 'Test Form',
			'hash' => 'hash',
			'access' => [
				'permitAllUsers' => false,
				'showToAllUsers' => false,
			],
			'ownerId' => 'otherUser',
			'description' => '',
			'expires' => 0,
			'isAnonymous' => false,
			'submitMultiple' => false,
			'showExpiration' => false,
		]);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS_DELETE)
			->willReturn($form);

		$this->formsService
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_RESULTS_DELETE, Constants::PERMISSION_SUBMIT]);

		$this->submissionMapper
			->expects($this->once())
			->method('deleteByForm')
			->with($form)
			->willReturn(3);

		// Form is not linked to a file, so no sync job should be queued
		$this->jobList->expects($this->never())
			->method('add');

		$this->assertEquals(new DataResponse(1), $this->apiController->deleteAllSubmissions(1));
		$this->assertAuditLogged([
			[Operation::SubmissionsDeletedAll, 'All submissions of form %s were deleted', ['formId' => 1]],
		]);
	}

	public function testDeleteAllSubmissionsBefore(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS_DELETE)
			->willReturn($form);

		$this->formsService
			->method('getPermissions')
			->with($form)
			->willReturn(Constants::PERMISSION_ALL);

		$this->submissionMapper
			->expects($this->once())
			->method('deleteByForm')
			->with($form, 1700000000)
			->willReturn(2);
		$this->formMapper->expects($this->once())->method('update')->with($form);

		$this->assertEquals(new DataResponse(1), $this->apiController->deleteAllSubmissions(1, 1700000000));
		$this->assertAuditLogged([
			[Operation::SubmissionsDeletedBefore, 'Submissions of form %s older than %s were deleted: %s', ['formId' => 1, 'before' => 1700000000, 'count' => 2]],
		]);
	}

	public function testDeleteAllSubmissionsBeforeWithoutMatchesLeavesFormUntouched(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');
		$form->setFileId(100);

		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$this->submissionMapper->expects($this->once())
			->method('deleteByForm')
			->with($form, 1700000000)
			->willReturn(0);
		$this->formMapper->expects($this->never())->method('update');
		$this->jobList->expects($this->never())->method('add');

		$this->assertEquals(new DataResponse(1), $this->apiController->deleteAllSubmissions(1, 1700000000));
		$this->assertAuditLogged([
			[Operation::SubmissionsDeletedBefore, 'Submissions of form %s older than %s were deleted: %s', ['formId' => 1, 'before' => 1700000000, 'count' => 0]],
		]);
	}

	public function testDeleteAllSubmissionsWithoutSubmissionsStillUpdatesForm(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');
		$form->setFileId(100);

		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$this->submissionMapper->expects($this->once())
			->method('deleteByForm')
			->with($form, null)
			->willReturn(0);
		$this->formMapper->expects($this->once())->method('update')->with($form);
		$this->jobList->expects($this->once())
			->method('add')
			->with(SyncSubmissionsWithLinkedFileJob::class, ['form_id' => 1]);

		$this->assertEquals(new DataResponse(1), $this->apiController->deleteAllSubmissions(1));
	}

	public function testDeleteAllSubmissionsRejectsAfter(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$this->submissionMapper->expects($this->never())->method('deleteByForm');
		$this->expectNoAuditLog();

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->deleteAllSubmissions(1, after: 1700000000);
	}

	public function testDeleteAllSubmissionsNegativeBefore(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$this->submissionMapper->expects($this->never())->method('deleteByForm');
		$this->expectNoAuditLog();

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->deleteAllSubmissions(1, -1);
	}

	public function testDeleteAllSubmissionsBeforeInTheFuture(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$this->submissionMapper->expects($this->never())->method('deleteByForm');
		$this->expectNoAuditLog();

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->deleteAllSubmissions(1, time() + 3600);
	}

	public function testDeleteAllSubmissionsBeforeInMilliseconds(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$this->submissionMapper->expects($this->never())->method('deleteByForm');
		$this->expectNoAuditLog();

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->deleteAllSubmissions(1, 1700000000000);
	}

	public function testUpdateFormAllowsValidConfirmationEmailQuestionId(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);

		$this->confirmationEmailService->expects($this->once())
			->method('validateRecipientQuestionId')
			->with($form, 7);

		$this->formMapper->expects($this->once())
			->method('update')
			->with($form);

		$this->assertEquals(new DataResponse(1), $this->apiController->updateForm(1, ['confirmationEmailQuestionId' => 7]));
		$this->assertSame(7, $form->getConfirmationEmailQuestionId());
		$this->assertAuditLogged([]);
	}

	public function testUpdateFormStoresAValidHeaderImage(): void {
		$stored = ['url' => 'https://cloud.example.com/s/Ab12Cd34', 'alt' => null];
		$headerImage = ['url' => 'https://cloud.example.com/s/Ef56Gh78', 'alt' => 'Our team'];
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');
		$form->setHeaderImage($stored);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->mediaService->expects($this->once())
			->method('isHeaderImageValid')
			->with($headerImage, $stored)
			->willReturn(true);
		$this->formMapper->expects($this->once())->method('update')->with($form);
		$this->formColorService->expects($this->once())->method('updateColor')->with($form);

		$this->assertEquals(new DataResponse(1), $this->apiController->updateForm(1, ['headerImage' => [...$headerImage, 'editable' => true]]));
		$this->assertSame($headerImage, $form->getHeaderImage());
		$this->assertSame($headerImage, $form->read()['headerImage']);
	}

	public static function dataUpdateFormColorFollowsTheTitleWithoutHeaderImage(): array {
		return [
			'title without header image' => [null, ['title' => 'New title'], 1],
			'title with header image' => [['url' => 'https://cloud.example.com/s/Ab12Cd34', 'alt' => null], ['title' => 'New title'], 0],
			'other key' => [null, ['description' => 'New description'], 0],
		];
	}

	/**
	 * @dataProvider dataUpdateFormColorFollowsTheTitleWithoutHeaderImage
	 */
	public function testUpdateFormColorFollowsTheTitleWithoutHeaderImage(?array $headerImage, array $keyValuePairs, int $updates): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');
		$form->setHeaderImage($headerImage);
		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formColorService->expects($this->exactly($updates))->method('updateColor')->with($form);

		$this->apiController->updateForm(1, $keyValuePairs);
	}

	public function testUpdateFormRejectsAnInvalidHeaderImage(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('getPermissions')->willReturn([Constants::PERMISSION_EDIT, Constants::PERMISSION_RESULTS]);
		$this->mediaService->method('isHeaderImageValid')->willReturn(false);
		$this->submissionService->expects($this->never())->method('writeFileToCloud');
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->updateForm(1, [
			'headerImage' => ['url' => 'https://example.com/photo.png'],
			'path' => '/Exports',
			'fileFormat' => 'csv',
		]);
	}

	public static function dataUpdateFormRejectsForbiddenKeys(): array {
		return [
			'id' => [['id' => 2]],
			'hash' => [['hash' => 'new-hash']],
			'created' => [['created' => 123456]],
			'lastUpdated' => [['lastUpdated' => 123456]],
			'lockedBy' => [['lockedBy' => 'anotherUser']],
			'lockedUntil' => [['lockedUntil' => 123456]],
			'accessEnum' => [['accessEnum' => 2]],
			'unknown key' => [['foo' => 'bar']],
			'numeric key' => [[0 => 'x']],
			'TITLE' => [['TITLE' => 'x']],
			'isanonymous' => [['isanonymous' => true]],
		];
	}

	/**
	 * @dataProvider dataUpdateFormRejectsForbiddenKeys
	 */
	public function testUpdateFormRejectsForbiddenKeys(array $keyValuePairs): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');
		$form->setHash('hash');

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);

		$this->formMapper->expects($this->never())->method('update');
		$this->expectNoAuditLog();

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->updateForm(1, $keyValuePairs);
	}

	public static function dataUpdateFormAcceptsAllowedKeys(): array {
		return [
			'Title' => [['Title' => 'New title'], fn (Form $form) => $form->getTitle() === 'New title'],
			'ACCESS' => [['ACCESS' => ['permitAllUsers' => true, 'showToAllUsers' => false]], fn (Form $form) => $form->getAccess() === ['permitAllUsers' => true, 'showToAllUsers' => false]],
			'IsAnonymous' => [['IsAnonymous' => true], fn (Form $form) => $form->getIsAnonymous() === true],
			'maxSubmissions' => [['maxSubmissions' => 2147483647], fn (Form $form) => $form->getMaxSubmissions() === 2147483647],
			'maxSubmissions of a form encoded request' => [['maxSubmissions' => '5'], fn (Form $form) => $form->getMaxSubmissions() === 5],
			'maxSubmissions as a whole float' => [['maxSubmissions' => 5.0], fn (Form $form) => $form->getMaxSubmissions() === 5],
			'maxSubmissions removed' => [['maxSubmissions' => null], fn (Form $form) => $form->getMaxSubmissions() === null],
			'title at its maximum length' => [['title' => str_repeat('a', 256)], fn (Form $form) => mb_strlen($form->getTitle()) === 256],
		];
	}

	/**
	 * @dataProvider dataUpdateFormAcceptsAllowedKeys
	 */
	public function testUpdateFormAcceptsAllowedKeys(array $keyValuePairs, callable $check): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');
		$form->setHash('hash');
		$form->setTitle('Old title');
		$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);
		$form->setIsAnonymous(false);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);
		$this->configService
			->method('getAllowPermitAll')
			->willReturn(true);

		$this->formMapper->expects($this->once())
			->method('update')
			->with($form);

		$this->assertEquals(new DataResponse(1), $this->apiController->updateForm(1, $keyValuePairs));
		$this->assertTrue($check($form));
	}

	public static function dataUpdateFormRejectsTooLongStrings(): array {
		return [
			'title' => ['title', 257, 'title exceeds maximum length of 256 characters.'],
			'description' => ['description', 8193, 'description exceeds maximum length of 8192 characters.'],
			'submissionMessage' => ['submissionMessage', 2049, 'submissionMessage exceeds maximum length of 2048 characters.'],
			'confirmationEmailSubject' => ['confirmationEmailSubject', 256, 'confirmationEmailSubject exceeds maximum length of 255 characters.'],
		];
	}

	/**
	 * @dataProvider dataUpdateFormRejectsTooLongStrings
	 */
	public function testUpdateFormRejectsTooLongStrings(string $key, int $length, string $message): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage($message);
		$this->apiController->updateForm(1, [$key => str_repeat('a', $length)]);
	}

	public function testUpdateFormRejectsDuplicateKeys(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);

		$this->formMapper->expects($this->never())->method('update');
		$this->expectNoAuditLog();

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->updateForm(1, ['title' => 'a', 'Title' => 'b']);
	}

	private function createFormForStateChange(string $ownerId, int $state): Form {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId($ownerId);
		$form->setState($state);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);
		$this->formsService
			->method('isFormArchived')
			->willReturn($state === Constants::FORM_STATE_ARCHIVED);

		return $form;
	}

	public static function dataUpdateFormRejectsInvalidState(): array {
		return [
			'numeric string' => ['2'],
			'bool' => [true],
			'float' => [2.0],
			'unknown state' => [3],
			'null' => [null],
		];
	}

	/**
	 * @dataProvider dataUpdateFormRejectsInvalidState
	 */
	public function testUpdateFormRejectsInvalidState(mixed $state): void {
		$this->createFormForStateChange('currentUser', Constants::FORM_STATE_ACTIVE);
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->updateForm(1, ['state' => $state]);
	}

	public static function dataUpdateFormStateOfArchivedFormNeedsOwner(): array {
		return [
			'active' => [Constants::FORM_STATE_ACTIVE],
			'closed' => [Constants::FORM_STATE_CLOSED],
			'archived' => [Constants::FORM_STATE_ARCHIVED],
		];
	}

	/**
	 * @dataProvider dataUpdateFormStateOfArchivedFormNeedsOwner
	 */
	public function testUpdateFormStateOfArchivedFormNeedsOwner(int $state): void {
		$form = $this->createFormForStateChange('otherUser', Constants::FORM_STATE_ARCHIVED);
		$this->formMapper->expects($this->never())->method('update');

		try {
			$this->apiController->updateForm(1, ['state' => $state]);
			$this->fail('State of an archived form was changed by a user who is not the owner');
		} catch (OCSForbiddenException) {
		}
		$this->assertSame(Constants::FORM_STATE_ARCHIVED, $form->getState());
	}

	public function testUpdateFormRejectsChangesToArchivedForm(): void {
		$this->createFormForStateChange('currentUser', Constants::FORM_STATE_ARCHIVED);
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('This form is archived and can not be modified');
		$this->apiController->updateForm(1, ['title' => 'New title']);
	}

	public function testUpdateFormUnlinksFileOfArchivedForm(): void {
		$form = $this->createFormForStateChange('currentUser', Constants::FORM_STATE_ARCHIVED);
		$form->setFileId(5);
		$form->setFileFormat('csv');
		$this->formMapper->expects($this->once())->method('update')->with($form);

		$form->setFileTechnicalKeys(true);

		$this->assertEquals(new DataResponse(1), $this->apiController->updateForm(1, ['fileId' => null, 'fileFormat' => null]));
		$this->assertNull($form->getFileId());
		$this->assertFalse($form->getFileTechnicalKeys());
	}

	public static function dataUpdateFormRejectsInvalidConfirmationEmailQuestionId(): array {
		return [
			'invalid-question-id' => ['Invalid question ID'],
			'question-from-another-form' => ['Question belongs to a different form'],
			'deleted-question' => ['Question has been deleted'],
		];
	}

	/**
	 * @dataProvider dataUpdateFormRejectsInvalidConfirmationEmailQuestionId
	 */
	public function testUpdateFormRejectsInvalidConfirmationEmailQuestionId(string $reason): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);

		$this->confirmationEmailService->expects($this->once())
			->method('validateRecipientQuestionId')
			->with($form, 7)
			->willThrowException(new \InvalidArgumentException($reason));

		$this->formMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->updateForm(1, ['confirmationEmailQuestionId' => 7]);
	}

	public static function dataChangeDeletedQuestion(): array {
		return [
			'update question' => ['updateQuestion', [1, 7, ['text' => 'New text']], OCSNotFoundException::class],
			'new option' => ['newOption', [1, 7, ['New option']], OCSNotFoundException::class],
			'update option' => ['updateOption', [1, 7, 3, ['text' => 'New text']], OCSNotFoundException::class],
			'delete option' => ['deleteOption', [1, 7, 3], OCSNotFoundException::class],
			'reorder options' => ['reorderOptions', [1, 7, [3]], OCSNotFoundException::class],
		];
	}

	/**
	 * @dataProvider dataChangeDeletedQuestion
	 */
	public function testChangeDeletedQuestion(string $method, array $arguments, string $exception): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);
		$this->formsService
			->method('isFormArchived')
			->with($form)
			->willReturn(false);
		$this->questionMapper
			->method('findById')
			->with(7)
			->willThrowException(new DoesNotExistException('Question not found'));
		$this->optionMapper
			->method('findById')
			->with(3)
			->willReturn(\OCA\Forms\Db\Option::fromParams(['id' => 3, 'questionId' => 7]));
		$this->questionMapper->expects($this->never())->method('update');
		$this->optionMapper->expects($this->never())->method('insert');
		$this->optionMapper->expects($this->never())->method('update');
		$this->optionMapper->expects($this->never())->method('delete');
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException($exception);
		$this->apiController->$method(...$arguments);
	}

	public static function dataNewOptionOptionType(): array {
		return [
			'short text' => [Constants::ANSWER_TYPE_SHORT, 'choice', false],
			'long text' => [Constants::ANSWER_TYPE_LONG, 'choice', false],
			'date' => [Constants::ANSWER_TYPE_DATE, 'choice', false],
			'file' => [Constants::ANSWER_TYPE_FILE, 'choice', false],
			'linear scale' => [Constants::ANSWER_TYPE_LINEARSCALE, 'choice', false],
			'dropdown with a row' => [Constants::ANSWER_TYPE_DROPDOWN, 'row', false],
			'grid with a choice' => [Constants::ANSWER_TYPE_GRID, 'choice', false],
			'grid without option type' => [Constants::ANSWER_TYPE_GRID, null, false],
			'dropdown' => [Constants::ANSWER_TYPE_DROPDOWN, 'choice', true],
			'dropdown without option type' => [Constants::ANSWER_TYPE_DROPDOWN, null, true],
			'checkboxes' => [Constants::ANSWER_TYPE_MULTIPLE, 'choice', true],
			'radio buttons' => [Constants::ANSWER_TYPE_MULTIPLEUNIQUE, 'choice', true],
			'ranking' => [Constants::ANSWER_TYPE_RANKING, 'choice', true],
			'grid row' => [Constants::ANSWER_TYPE_GRID, 'row', true],
			'grid column' => [Constants::ANSWER_TYPE_GRID, 'column', true],
		];
	}

	/**
	 * @dataProvider dataNewOptionOptionType
	 */
	public function testNewOptionOptionType(string $questionType, ?string $optionType, bool $allowed): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setOrder(1);
		$question->setType($questionType);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->optionMapper->method('findByQuestion')->willReturn([]);

		if (!$allowed) {
			$this->optionMapper->expects($this->never())->method('insert');
			$this->expectException(OCSBadRequestException::class);
		} else {
			$this->optionMapper->expects($this->once())
				->method('insert')
				->with($this->callback(fn (Option $option): bool => $option->getOptionType() === ($optionType ?? Constants::OPTION_TYPE_CHOICE)))
				->willReturnArgument(0);
		}

		$response = $this->apiController->newOption(1, 7, ['Coffee'], $optionType);
		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
	}

	/**
	 * @param list<Option> $stored
	 */
	private function datePollOptionSetup(array &$stored, array $extraSettings = []): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setType(Constants::ANSWER_TYPE_DATEPOLL);
		$question->setExtraSettings($extraSettings);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->formsService->method('isDatePollSlot')->willReturnCallback(
			fn (string $text, bool $allDay = false): bool => $allDay ? preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1 : ctype_digit($text)
		);
		$this->formsService->method('compareDatePollSlots')
			->willReturnCallback(fn (string $leftText, int $leftId, string $rightText, int $rightId): int => [(int)$leftText, $leftId] <=> [(int)$rightText, $rightId]);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->optionMapper->method('findByQuestion')->willReturnCallback(function () use (&$stored): array {
			return $stored;
		});
		$this->optionMapper->method('findById')->willReturnCallback(function (int $id) use (&$stored): Option {
			foreach ($stored as $option) {
				if ($option->getId() === $id) {
					return $option;
				}
			}
			throw new DoesNotExistException('');
		});
	}

	private static function datePollSlot(int $id, string $text, int $order): Option {
		$option = new Option();
		$option->setId($id);
		$option->setQuestionId(7);
		$option->setText($text);
		$option->setOrder($order);
		$option->setOptionType(Constants::OPTION_TYPE_CHOICE);
		return $option;
	}

	public static function dataNewOptionRejectsDatePollSlot(): array {
		return [
			'not a timestamp' => [['tomorrow'], 'A datepoll option must be a Unix timestamp in seconds'],
			'already an option' => [['1800003600'], 'This date and time is already an option'],
			'twice in one request' => [['1800000000', '1800000000'], 'This date and time is already an option'],
		];
	}

	/**
	 * @dataProvider dataNewOptionRejectsDatePollSlot
	 */
	public function testNewOptionRejectsDatePollSlot(array $texts, string $message): void {
		$stored = [self::datePollSlot(1, '1800003600', 1)];
		$this->datePollOptionSetup($stored);
		$this->optionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage($message);

		$this->apiController->newOption(1, 7, $texts);
	}

	public static function dataNewOptionInAPollOfWholeDays(): array {
		return [
			'a timestamp' => [['1800000000'], 'A datepoll option must be a Unix timestamp in seconds, or a date YYYY-MM-DD in a poll of whole days'],
			'already an option' => [['2027-03-25'], 'This date is already an option'],
		];
	}

	/**
	 * @dataProvider dataNewOptionInAPollOfWholeDays
	 */
	public function testNewOptionRejectsDatePollDay(array $texts, string $message): void {
		$stored = [self::datePollSlot(1, '2027-03-25', 1)];
		$this->datePollOptionSetup($stored, ['allDay' => true]);
		$this->optionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage($message);

		$this->apiController->newOption(1, 7, $texts);
	}

	public function testNewOptionStoresADayInAPollOfWholeDays(): void {
		$stored = [self::datePollSlot(1, '2027-03-25', 1)];
		$this->datePollOptionSetup($stored, ['allDay' => true]);
		$this->optionMapper->expects($this->once())->method('insert')->willReturnCallback(function (Option $option) use (&$stored): Option {
			$option->setId(2);
			$stored[] = $option;
			return $option;
		});

		$response = $this->apiController->newOption(1, 7, ['2027-03-24']);

		$this->assertSame('2027-03-24', $response->getData()[0]['text']);
	}

	public function testNewOptionStoresDatePollSlotsByTime(): void {
		$stored = [self::datePollSlot(1, '1800003600', 1)];
		$this->datePollOptionSetup($stored);
		$this->optionMapper->method('insert')->willReturnCallback(function (Option $option) use (&$stored): Option {
			$option->setId(2);
			$stored[] = $option;
			return $option;
		});
		$updated = [];
		$this->optionMapper->method('update')->willReturnCallback(function (Option $option) use (&$updated): Option {
			$updated[$option->getId()] = $option->getOrder();
			return $option;
		});

		$response = $this->apiController->newOption(1, 7, ['1800000000']);

		$this->assertSame([2 => 1, 1 => 2], $updated);
		$this->assertSame(2, $response->getData()[0]['id']);
		$this->assertSame(1, $response->getData()[0]['order']);
	}

	public static function dataUpdateOptionRejectsDatePollSlot(): array {
		return [
			'not a timestamp' => ['tomorrow', 'A datepoll option must be a Unix timestamp in seconds'],
			'another option' => ['1800003600', 'This date and time is already an option'],
		];
	}

	/**
	 * @dataProvider dataUpdateOptionRejectsDatePollSlot
	 */
	public function testUpdateOptionRejectsDatePollSlot(string $text, string $message): void {
		$stored = [self::datePollSlot(1, '1800000000', 1), self::datePollSlot(2, '1800003600', 2)];
		$this->datePollOptionSetup($stored);
		$this->optionMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage($message);

		$this->apiController->updateOption(1, 7, 1, ['text' => $text]);
	}

	public function testUpdateOptionKeepsDatePollSlotsByTime(): void {
		$stored = [self::datePollSlot(1, '1800000000', 1), self::datePollSlot(2, '1800003600', 2)];
		$this->datePollOptionSetup($stored);
		$updated = [];
		$this->optionMapper->method('update')->willReturnCallback(function (Option $option) use (&$stored, &$updated): Option {
			if (!in_array($option, $stored, true)) {
				$stored[0]->setText('1800007200');
				return $option;
			}
			$updated[$option->getId()] = $option->getOrder();
			return $option;
		});

		$this->apiController->updateOption(1, 7, 1, ['text' => '1800007200']);

		$this->assertSame([2 => 1, 1 => 2], $updated);
	}

	public function testDeleteOptionKeepsDatePollSlotsByTime(): void {
		$stored = [self::datePollSlot(1, '1800000000', 1), self::datePollSlot(2, '1800007200', 2), self::datePollSlot(3, '1800003600', 3)];
		$this->datePollOptionSetup($stored);
		$this->optionMapper->expects($this->once())->method('delete')->willReturnCallback(function (Option $option) use (&$stored): Option {
			$stored = array_values(array_filter($stored, fn (Option $slot): bool => $slot->getId() !== $option->getId()));
			return $option;
		});
		$updated = [];
		$this->optionMapper->method('update')->willReturnCallback(function (Option $option) use (&$updated): Option {
			$updated[$option->getId()] = $option->getOrder();
			return $option;
		});

		$this->apiController->deleteOption(1, 7, 1);

		$this->assertSame([3 => 1], $updated);
	}

	public function testDeleteOptionRenumbersTheRemainingOptions(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setType(Constants::ANSWER_TYPE_DROPDOWN);

		$deleted = self::datePollSlot(1, 'Tea', 1);
		$remaining = [self::datePollSlot(2, 'Coffee', 2), self::datePollSlot(3, 'Water', 3)];

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->optionMapper->method('findById')->with(1)->willReturn($deleted);
		$this->optionMapper->method('findByQuestion')->with(7)->willReturn($remaining);
		$updated = [];
		$this->optionMapper->method('update')->willReturnCallback(function (Option $option) use (&$updated): Option {
			$updated[$option->getId()] = $option->getOrder();
			return $option;
		});

		$this->apiController->deleteOption(1, 7, 1);

		$this->assertSame([2 => 1, 3 => 2], $updated);
	}

	public function testReorderOptionsRejectsDatePollSlots(): void {
		$stored = [self::datePollSlot(1, '1800000000', 1), self::datePollSlot(2, '1800003600', 2)];
		$this->datePollOptionSetup($stored);
		$this->optionMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Date poll slots are ordered by time');

		$this->apiController->reorderOptions(1, 7, [2, 1]);
	}

	public function testUpdateQuestionRejectsTypeChange(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setType(Constants::ANSWER_TYPE_SHORT);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);
		$this->formsService
			->method('isFormArchived')
			->with($form)
			->willReturn(false);

		$this->questionMapper->expects($this->once())
			->method('findById')
			->with(7)
			->willReturn($question);
		$this->questionMapper->expects($this->never())->method('update');
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->updateQuestion(1, 7, ['type' => Constants::ANSWER_TYPE_LONG]);
	}

	public function testNewQuestionRejectsATooLongText(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('text exceeds maximum length of 2048 characters.');
		$this->apiController->newQuestion(1, Constants::ANSWER_TYPE_SHORT, null, str_repeat('a', 2049));
	}

	public static function dataUpdateQuestionRejectsTooLongStrings(): array {
		return [
			'text' => ['text', 2049, 'text exceeds maximum length of 2048 characters.'],
			'description' => ['description', 4097, 'description exceeds maximum length of 4096 characters.'],
			'name' => ['name', 201, 'name exceeds maximum length of 200 characters.'],
		];
	}

	/**
	 * @dataProvider dataUpdateQuestionRejectsTooLongStrings
	 */
	public function testUpdateQuestionRejectsTooLongStrings(string $key, int $length, string $message): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setType(Constants::ANSWER_TYPE_SHORT);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->questionMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage($message);
		$this->apiController->updateQuestion(1, 7, [$key => str_repeat('a', $length)]);
	}

	public function testUpdateQuestionKeepsAStoredDescriptionOverTheLimit(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setType(Constants::ANSWER_TYPE_SHORT);
		$question->setDescription(str_repeat('a', 4097));

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->questionMapper->expects($this->once())->method('update');

		$this->apiController->updateQuestion(1, 7, ['text' => 'New', 'description' => str_repeat('a', 4097)]);
	}

	public function testNewOptionRejectsATooLongText(): void {
		$stored = [];
		$this->datePollOptionSetup($stored);
		$this->optionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('text exceeds maximum length of 1024 characters.');
		$this->apiController->newOption(1, 7, ['1800000000', str_repeat('1', 1025)]);
	}

	public function testUpdateOptionRejectsATooLongText(): void {
		$stored = [self::datePollSlot(1, '1800000000', 1)];
		$this->datePollOptionSetup($stored);
		$this->optionMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('text exceeds maximum length of 1024 characters.');
		$this->apiController->updateOption(1, 7, 1, ['text' => str_repeat('1', 1025)]);
	}

	public function testUpdateQuestionRemovesJumpsToTheQuestionItselfOrAnEarlierQuestion(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$first = new Question();
		$first->setId(6);
		$first->setCorrelationId(self::q(6));
		$first->setFormId(1);
		$first->setOrder(1);
		$first->setType(Constants::ANSWER_TYPE_SHORT);

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setOrder(2);
		$question->setType(Constants::ANSWER_TYPE_MULTIPLEUNIQUE);

		$deleted = new Question();
		$deleted->setId(5);
		$deleted->setCorrelationId(self::q(5));
		$deleted->setFormId(1);
		$deleted->setOrder(0);
		$deleted->setType(Constants::ANSWER_TYPE_SHORT);

		$extraSettings = ['goTo' => [['option' => self::o(1), 'target' => 'submit'], ['option' => self::o(2), 'target' => self::q(7)], ['option' => self::o(3), 'target' => self::q(6)], ['option' => self::o(4), 'target' => self::q(5)]]];
		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->formsService->method('areExtraSettingsValid')->willReturn(true);
		$this->formsService->expects($this->once())->method('areJumpsOfForm')->with($extraSettings, [$deleted, $first, $question])->willReturn(true);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->questionMapper->method('findByForm')->with(1, true)->willReturn([$deleted, $first, $question]);
		$this->questionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Question $updatedQuestion): bool => $updatedQuestion->getId() === 7
				&& $updatedQuestion->getExtraSettings() === ['goTo' => [['option' => self::o(1), 'target' => 'submit'], ['option' => self::o(4), 'target' => self::q(5)]]]));

		$response = $this->apiController->updateQuestion(1, 7, ['extraSettings' => $extraSettings]);

		$this->assertSame(7, $response->getData());
		$this->assertSame('removed-jumps=(7)', $response->getHeaders()['X-Forms-Adjusted']);
	}

	public static function dataUpdateQuestionDetectsTheMediaType(): array {
		return [
			'type detected' => [['url' => 'https://example.com/s/abc', 'type' => null], 'image', 'media-type=(7)'],
			'type changed' => [['url' => 'https://example.com/s/abc', 'type' => 'image'], 'audio', 'media-type=(7)'],
			'type unchanged' => [['url' => 'https://example.com/s/abc', 'type' => 'video'], 'video', null],
			'type removed' => [['url' => 'https://example.com/page', 'type' => 'image'], null, 'media-type=(7)'],
		];
	}

	/**
	 * @dataProvider dataUpdateQuestionDetectsTheMediaType
	 */
	public function testUpdateQuestionDetectsTheMediaType(array $media, ?string $detectedType, ?string $expectedHeader): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setType(Constants::ANSWER_TYPE_CONTENT);

		$stored = ['media' => ['url' => $media['url'], 'type' => $detectedType]];
		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->formsService->method('areExtraSettingsValid')->willReturn(true);
		$this->mediaService->expects($this->once())->method('withDetectedType')->with(['media' => $media], $question->getExtraSettings())->willReturn($stored);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->questionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Question $updatedQuestion): bool => $updatedQuestion->getExtraSettings() === $stored));

		$response = $this->apiController->updateQuestion(1, 7, ['extraSettings' => ['media' => $media]]);

		$this->assertSame($expectedHeader, $response->getHeaders()['X-Forms-Adjusted'] ?? null);
	}

	public function testUpdateQuestionReportsRemovedJumpsAndTheMediaType(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$first = new Question();
		$first->setId(6);
		$first->setCorrelationId(self::q(6));
		$first->setFormId(1);
		$first->setOrder(1);
		$first->setType(Constants::ANSWER_TYPE_SHORT);

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setOrder(2);
		$question->setType(Constants::ANSWER_TYPE_CONTENT);

		$media = ['url' => 'https://example.com/s/abc', 'type' => null];
		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->formsService->method('areExtraSettingsValid')->willReturn(true);
		$this->formsService->method('areJumpsOfForm')->willReturn(true);
		$this->mediaService->method('withDetectedType')->with(['media' => $media], $this->anything())->willReturn(['media' => ['url' => $media['url'], 'type' => 'image']]);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->questionMapper->method('findByForm')->with(1, true)->willReturn([$first, $question]);

		$response = $this->apiController->updateQuestion(1, 7, ['extraSettings' => ['media' => $media, 'next' => self::q(6)]]);

		$this->assertSame('removed-jumps=(7), media-type=(7)', $response->getHeaders()['X-Forms-Adjusted']);
		$this->assertSame('X-Forms-Adjusted', $response->getHeaders()['Access-Control-Expose-Headers']);
	}

	public static function dataUpdateQuestionRemovesJumpsOutsideTheScale(): array {
		return [
			'narrowed scale' => [
				['optionsLowest' => 1, 'optionsHighest' => 3, 'goTo' => [['value' => 0, 'target' => 'submit'], ['value' => 2, 'target' => 'submit'], ['value' => 4, 'target' => 'submit']]],
				['optionsLowest' => 1, 'optionsHighest' => 3, 'goTo' => [['value' => 2, 'target' => 'submit']]],
				'removed-jumps=(7)',
			],
			'default bounds' => [
				['goTo' => [['value' => 5, 'target' => 'submit'], ['value' => 6, 'target' => 'submit']]],
				['goTo' => [['value' => 5, 'target' => 'submit']]],
				'removed-jumps=(7)',
			],
			'within the scale' => [
				['optionsHighest' => 10, 'goTo' => [['value' => 10, 'target' => 'submit']]],
				['optionsHighest' => 10, 'goTo' => [['value' => 10, 'target' => 'submit']]],
				null,
			],
		];
	}

	/**
	 * @dataProvider dataUpdateQuestionRemovesJumpsOutsideTheScale
	 */
	public function testUpdateQuestionRemovesJumpsOutsideTheScale(array $extraSettings, array $expectedSettings, ?string $expectedHeader): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setOrder(1);
		$question->setType(Constants::ANSWER_TYPE_LINEARSCALE);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->formsService->method('areExtraSettingsValid')->willReturn(true);
		$this->formsService->method('areJumpsOfForm')->willReturn(true);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->questionMapper->method('findByForm')->with(1, true)->willReturn([$question]);
		$this->questionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Question $updatedQuestion): bool => $updatedQuestion->getExtraSettings() === $expectedSettings));

		$response = $this->apiController->updateQuestion(1, 7, ['extraSettings' => $extraSettings]);

		$this->assertSame($expectedHeader, $response->getHeaders()['X-Forms-Adjusted'] ?? null);
	}

	public function testDeleteOptionRemovesItsJumps(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setType(Constants::ANSWER_TYPE_MULTIPLEUNIQUE);
		$question->setExtraSettings(['goTo' => [['option' => self::o(3), 'target' => 'submit'], ['option' => self::o(4), 'target' => self::q(9)]]]);

		$option = new Option();
		$option->setId(3);
		$option->setQuestionId(7);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->optionMapper->method('findById')->with(3)->willReturn($option);
		$this->optionMapper->method('findByQuestion')->with(7)->willReturn([]);
		$this->optionMapper->expects($this->once())->method('delete')->with($option);
		$this->formsService->expects($this->once())
			->method('removeJumpsOfMissingOptions')
			->with($question)
			->willReturnCallback(function (Question $question): bool {
				$question->setExtraSettings(['goTo' => [['option' => self::o(4), 'target' => self::q(9)]]]);
				return true;
			});
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->questionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Question $updatedQuestion): bool => $updatedQuestion->getExtraSettings() === ['goTo' => [['option' => self::o(4), 'target' => self::q(9)]]]));

		$response = $this->apiController->deleteOption(1, 7, 3);

		$this->assertSame(3, $response->getData());
		$this->assertSame('removed-jumps=(7)', $response->getHeaders()['X-Forms-Adjusted']);
		$this->assertSame('X-Forms-Adjusted', $response->getHeaders()['Access-Control-Expose-Headers']);
	}

	public function testDeleteOptionWithoutJumpsKeepsTheQuestion(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setType(Constants::ANSWER_TYPE_MULTIPLEUNIQUE);
		$question->setExtraSettings(['goTo' => [['option' => self::o(4), 'target' => self::q(9)]]]);

		$option = new Option();
		$option->setId(3);
		$option->setQuestionId(7);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->optionMapper->method('findById')->with(3)->willReturn($option);
		$this->optionMapper->method('findByQuestion')->with(7)->willReturn([]);
		$this->formsService->expects($this->once())->method('removeJumpsOfMissingOptions')->with($question)->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->questionMapper->expects($this->never())->method('update');

		$response = $this->apiController->deleteOption(1, 7, 3);

		$this->assertArrayNotHasKey('X-Forms-Adjusted', $response->getHeaders());
	}

	public function testUpdateQuestionRejectsJumpsToQuestionsOfOtherForms(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setOrder(1);
		$question->setType(Constants::ANSWER_TYPE_SHORT);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->formsService->method('areExtraSettingsValid')->willReturn(true);
		$this->formsService->method('areJumpsOfForm')->with(['next' => self::q(99)], [$question])->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->questionMapper->method('findByForm')->with(1, true)->willReturn([$question]);
		$this->questionMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->updateQuestion(1, 7, ['extraSettings' => ['next' => self::q(99)]]);
	}

	public function testUpdateQuestionRemovesJumpsOfMissingOptions(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setOrder(1);
		$question->setType(Constants::ANSWER_TYPE_MULTIPLEUNIQUE);

		$extraSettings = ['goTo' => [['option' => self::o(1), 'target' => 'submit'], ['option' => self::o(2), 'target' => 'submit']]];
		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->formsService->method('areExtraSettingsValid')->willReturn(true);
		$this->formsService->method('areJumpsOfForm')->willReturn(true);
		$this->formsService->expects($this->once())
			->method('removeJumpsOfMissingOptions')
			->willReturnCallback(function (Question $updatedQuestion): bool {
				$updatedQuestion->setExtraSettings(['goTo' => [['option' => self::o(1), 'target' => 'submit']]]);
				return true;
			});
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->questionMapper->method('findByForm')->with(1, true)->willReturn([$question]);
		$this->questionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Question $updatedQuestion): bool => $updatedQuestion->getExtraSettings() === ['goTo' => [['option' => self::o(1), 'target' => 'submit']]]));

		$response = $this->apiController->updateQuestion(1, 7, ['extraSettings' => $extraSettings]);

		$this->assertSame('removed-jumps=(7)', $response->getHeaders()['X-Forms-Adjusted']);
	}

	public function testReorderQuestionsRemovesJumpsThatWouldGoBack(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$questions = [];
		foreach ([[6, 1, ['next' => self::q(7)]], [7, 2, []], [8, 3, ['next' => 'submit']]] as [$id, $order, $extraSettings]) {
			$question = new Question();
			$question->setId($id);
			$question->setCorrelationId(self::q($id));
			$question->setFormId(1);
			$question->setOrder($order);
			$question->setExtraSettings($extraSettings);
			$questions[$id] = $question;
		}

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->method('findByForm')->with(1)->willReturn(array_values($questions));
		$this->questionMapper->method('findById')->willReturnCallback(fn (int $id): Question => $questions[$id]);

		$response = $this->apiController->reorderQuestions(1, [7, 6, 8]);

		$this->assertEquals([
			'7' => ['order' => 1],
			'6' => ['order' => 2, 'extraSettings' => new \stdClass()],
			'8' => ['order' => 3],
		], $response->getData());
		$this->assertSame('removed-jumps=(6)', $response->getHeaders()['X-Forms-Adjusted']);
		$this->assertSame('X-Forms-Adjusted', $response->getHeaders()['Access-Control-Expose-Headers']);
	}

	public static function dataReorderQuestionsReportsQuestionsWithRemovedJumps(): array {
		return [
			'100 questions with their ids' => [100, 'removed-jumps=(' . implode(' ', range(1, 100)) . ')'],
			'more than 100 questions without their ids' => [101, 'removed-jumps'],
		];
	}

	/**
	 * @dataProvider dataReorderQuestionsReportsQuestionsWithRemovedJumps
	 */
	public function testReorderQuestionsReportsQuestionsWithRemovedJumps(int $changed, string $header): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$last = $changed + 1;
		$questions = [];
		for ($id = 1; $id <= $last; $id++) {
			$question = new Question();
			$question->setId($id);
			$question->setCorrelationId(self::q($id));
			$question->setFormId(1);
			$question->setOrder($id);
			$question->setExtraSettings($id < $last ? ['next' => self::q($last)] : []);
			$questions[$id] = $question;
		}

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->method('findByForm')->with(1)->willReturn(array_values($questions));
		$this->questionMapper->method('findById')->willReturnCallback(fn (int $id): Question => $questions[$id]);

		$response = $this->apiController->reorderQuestions(1, [$last, ...range(1, $changed)]);

		$this->assertSame($header, $response->getHeaders()['X-Forms-Adjusted']);
		$this->assertCount($changed, array_filter($response->getData(), static fn (array $order): bool => isset($order['extraSettings'])));
	}

	public function testCloneQuestionGivesTheNameAFreeSuffix(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$source = new Question();
		$source->setId(7);
		$source->setCorrelationId(self::q(7));
		$source->setFormId(1);
		$source->setOrder(1);
		$source->setType(Constants::ANSWER_TYPE_SHORT);
		$source->setName('email');

		$other = new Question();
		$other->setId(9);
		$other->setCorrelationId(self::q(9));
		$other->setFormId(1);
		$other->setOrder(2);
		$other->setType(Constants::ANSWER_TYPE_SHORT);
		$other->setName('email_2');

		$unnamed = new Question();
		$unnamed->setId(11);
		$unnamed->setFormId(1);
		$unnamed->setOrder(3);
		$unnamed->setType(Constants::ANSWER_TYPE_SHORT);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willReturn($source);
		$this->optionMapper->method('findByQuestions')->willReturn([]);
		$this->questionMapper->method('findByForm')->with(1)->willReturn([$source, $other, $unnamed]);
		$this->questionMapper->expects($this->once())->method('insert')->willReturnCallback(function (Question $question) {
			$question->setId(10);
			return $question;
		});

		$response = $this->apiController->newQuestion(1, null, null, '', 7);

		$this->assertSame('email_3', $response->getData()['name']);
	}

	public function testCloneQuestionGivesANameThatBreaksTheRuleAFreeSuffix(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$source = new Question();
		$source->setId(7);
		$source->setCorrelationId(self::q(7));
		$source->setFormId(1);
		$source->setOrder(1);
		$source->setType(Constants::ANSWER_TYPE_SHORT);
		$source->setName(str_repeat('E-Mail ', 36));

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willReturn($source);
		$this->optionMapper->method('findByQuestions')->willReturn([]);
		$this->questionMapper->method('findByForm')->with(1)->willReturn([$source]);
		$this->questionMapper->expects($this->once())->method('insert')->willReturnCallback(function (Question $question) {
			$question->setId(10);
			return $question;
		});

		$response = $this->apiController->newQuestion(1, null, null, '', 7);

		$this->assertSame(substr(str_repeat('E-Mail ', 36), 0, 198) . '_2', $response->getData()['name']);
	}

	public static function dataUpdateQuestionChecksTheTechnicalName(): array {
		return [
			'empty' => ['', null],
			'valid' => ['street_2', null],
			'invalid' => ['Street', 'Technical name must start with a lowercase letter and only contain lowercase letters, numbers, and underscores.'],
			'used by another question' => ['email', 'Another question of this form uses this technical name.'],
			'null' => [null, null],
			'not a string' => [5, 'name must be a string'],
		];
	}

	/**
	 * @dataProvider dataUpdateQuestionChecksTheTechnicalName
	 */
	public function testUpdateQuestionChecksTheTechnicalName(mixed $name, ?string $message): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setOrder(1);
		$question->setType(Constants::ANSWER_TYPE_SHORT);

		$other = new Question();
		$other->setId(9);
		$other->setCorrelationId(self::q(9));
		$other->setFormId(1);
		$other->setOrder(2);
		$other->setType(Constants::ANSWER_TYPE_SHORT);
		$other->setName('email');

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->questionMapper->method('findByForm')->with(1)->willReturn([$question, $other]);

		if ($message !== null) {
			$this->questionMapper->expects($this->never())->method('update');
			$this->expectException(OCSBadRequestException::class);
			$this->expectExceptionMessage($message);
		} else {
			$this->questionMapper->expects($this->once())->method('update')
				->with($this->callback(fn (Question $updated): bool => $updated->getName() === ($name ?? '')));
		}

		$this->apiController->updateQuestion(1, 7, ['name' => $name]);
	}

	public static function dataUpdateOptionChecksTheTechnicalName(): array {
		return [
			'empty' => ['', Constants::ANSWER_TYPE_GRID, null, null],
			'valid' => ['blue', Constants::ANSWER_TYPE_GRID, 'blue', null],
			'invalid' => ['Blue', Constants::ANSWER_TYPE_GRID, null, 'Technical name must start with a lowercase letter and only contain lowercase letters, numbers, and underscores.'],
			'reserved' => ['other', Constants::ANSWER_TYPE_GRID, null, 'The technical name "other" is reserved.'],
			'used by a column of the question' => ['red', Constants::ANSWER_TYPE_GRID, null, 'Another option of this question uses this technical name.'],
			'date poll' => ['blue', Constants::ANSWER_TYPE_DATEPOLL, null, 'Options of a date poll have no technical name.'],
		];
	}

	/**
	 * @dataProvider dataUpdateOptionChecksTheTechnicalName
	 */
	public function testUpdateOptionChecksTheTechnicalName(string $name, string $type, ?string $stored, ?string $message): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setType($type);

		$row = new Option();
		$row->setId(1);
		$row->setQuestionId(7);
		$row->setOptionType(Constants::OPTION_TYPE_ROW);
		$column = new Option();
		$column->setId(2);
		$column->setQuestionId(7);
		$column->setOptionType(Constants::OPTION_TYPE_COLUMN);
		$column->setName('red');

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->optionMapper->method('findById')->with(1)->willReturn($row);
		$this->optionMapper->method('findByQuestion')->with(7)->willReturn([$row, $column]);

		if ($message !== null) {
			$this->optionMapper->expects($this->never())->method('update');
			$this->expectException(OCSBadRequestException::class);
			$this->expectExceptionMessage($message);
		} else {
			$this->optionMapper->expects($this->once())->method('update')
				->with($this->callback(fn (Option $updated): bool => $updated->getName() === $stored));
		}

		$this->apiController->updateOption(1, 7, 1, ['name' => $name]);
	}

	public function testCloneQuestionAtTheEndRemovesJumpsThatWouldGoBack(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$source = new Question();
		$source->setId(7);
		$source->setCorrelationId(self::q(7));
		$source->setFormId(1);
		$source->setOrder(1);
		$source->setType(Constants::ANSWER_TYPE_SHORT);
		$source->setExtraSettings(['next' => self::q(9)]);

		$target = new Question();
		$target->setId(9);
		$target->setCorrelationId(self::q(9));
		$target->setFormId(1);
		$target->setOrder(2);
		$target->setType(Constants::ANSWER_TYPE_SHORT);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willReturn($source);
		$this->optionMapper->method('findByQuestions')->willReturn([]);
		$this->questionMapper->method('insert')->willReturnCallback(function (Question $question) {
			$question->setId(10);
			return $question;
		});
		$this->questionMapper->expects($this->once())->method('findByForm')->with(1)->willReturn([$source, $target]);
		$this->questionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Question $question): bool => $question->getId() === 10 && $question->getExtraSettings() === []));

		$response = $this->apiController->newQuestion(1, null, null, '', 7);

		$this->assertEquals(new \stdClass(), $response->getData()['extraSettings']);
		$this->assertSame('removed-jumps=(10)', $response->getHeaders()['X-Forms-Adjusted']);
	}

	public function testCloneQuestionAtAPositionKeepsJumpsToTheQuestionsAfterIt(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$source = new Question();
		$source->setId(7);
		$source->setCorrelationId(self::q(7));
		$source->setFormId(1);
		$source->setOrder(1);
		$source->setType(Constants::ANSWER_TYPE_SHORT);
		$source->setExtraSettings(['next' => self::q(9)]);

		$target = new Question();
		$target->setId(9);
		$target->setCorrelationId(self::q(9));
		$target->setFormId(1);
		$target->setOrder(2);
		$target->setType(Constants::ANSWER_TYPE_SHORT);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willReturn($source);
		$this->optionMapper->method('findByQuestions')->willReturn([]);
		$this->questionMapper->method('insert')->willReturnCallback(function (Question $question) {
			$question->setId(10);
			return $question;
		});
		$this->questionMapper->expects($this->once())->method('findByForm')->with(1)->willReturn([$source, $target]);
		$this->questionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Question $question): bool => $question->getId() === 9 && $question->getOrder() === 3));

		$response = $this->apiController->newQuestion(1, null, null, '', 7, 2);

		$this->assertSame(2, $response->getData()['order']);
		$this->assertSame(['next' => self::q(9)], $response->getData()['extraSettings']);
		$this->assertArrayNotHasKey('X-Forms-Adjusted', $response->getHeaders());
	}

	public static function dataUpdateQuestionSubtype(): array {
		return [
			'grid sub type changed' => [Constants::ANSWER_TYPE_GRID, ['questionType' => 'radio'], ['questionType' => 'number'], false],
			'grid sub type removed' => [Constants::ANSWER_TYPE_GRID, ['questionType' => 'radio'], ['rows' => []], false],
			'sub type added' => [Constants::ANSWER_TYPE_LINEARSCALE, [], ['questionType' => 'rating'], false],
			'grid sub type unchanged' => [Constants::ANSWER_TYPE_GRID, ['questionType' => 'radio'], ['questionType' => 'radio', 'rows' => []], true],
			'no sub type' => [Constants::ANSWER_TYPE_LINEARSCALE, ['optionsHighest' => 5], ['optionsHighest' => 7], true],
		];
	}

	/**
	 * @dataProvider dataUpdateQuestionSubtype
	 */
	public function testUpdateQuestionSubtype(string $type, array $storedSettings, array $newSettings, bool $allowed): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setOrder(1);
		$question->setType($type);
		$question->setExtraSettings($storedSettings);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);
		$this->formsService
			->method('isFormArchived')
			->with($form)
			->willReturn(false);
		$this->formsService
			->method('areExtraSettingsValid')
			->with($newSettings, $type)
			->willReturn(true);

		$this->questionMapper->expects($this->once())
			->method('findById')
			->with(7)
			->willReturn($question);

		if (!$allowed) {
			$this->questionMapper->expects($this->never())->method('update');
			$this->formMapper->expects($this->never())->method('update');
			$this->expectException(OCSForbiddenException::class);
		} else {
			$this->questionMapper->expects($this->once())
				->method('update')
				->with($this->callback(fn (Question $updatedQuestion): bool => $updatedQuestion->getExtraSettings() === $newSettings));
		}

		$this->assertEquals(new DataResponse(7), $this->apiController->updateQuestion(1, 7, ['extraSettings' => $newSettings]));
	}

	public static function dataUpdateQuestionAllDay(): array {
		return [
			'switched on with options' => [[], ['allDay' => true], true, false],
			'switched off with options' => [['allDay' => true], ['allDay' => false], true, false],
			'left out with options' => [['allDay' => true], ['allowMaybe' => true], true, false],
			'switched on without options' => [[], ['allDay' => true], false, true],
			'unchanged with options' => [['allDay' => true], ['allDay' => true, 'allowMaybe' => true], true, true],
			'explicitly off with options' => [[], ['allDay' => false], true, true],
		];
	}

	/**
	 * @dataProvider dataUpdateQuestionAllDay
	 */
	public function testUpdateQuestionAllDay(array $storedSettings, array $newSettings, bool $hasOptions, bool $allowed): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setFormId(1);
		$question->setOrder(1);
		$question->setType(Constants::ANSWER_TYPE_DATEPOLL);
		$question->setExtraSettings($storedSettings);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->formsService->method('areExtraSettingsValid')->willReturn(true);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->optionMapper->method('findByQuestion')->with(7)->willReturn($hasOptions ? [self::datePollSlot(1, '1800000000', 1)] : []);

		if (!$allowed) {
			$this->questionMapper->expects($this->never())->method('update');
			$this->expectException(OCSForbiddenException::class);
			$this->expectExceptionMessage('Not allowed to update \'extraSettings.allDay\' of a date poll with options');
		} else {
			$this->questionMapper->expects($this->once())->method('update');
		}

		$this->assertEquals(new DataResponse(7), $this->apiController->updateQuestion(1, 7, ['extraSettings' => $newSettings]));
	}

	public function testUpdateQuestionRejectsChangedSubtypeBeforeValidatingIt(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setOrder(1);
		$question->setType(Constants::ANSWER_TYPE_GRID);
		$question->setExtraSettings(['questionType' => 'radio']);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->formsService->method('areExtraSettingsValid')->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->questionMapper->expects($this->never())->method('update');

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->updateQuestion(1, 7, ['extraSettings' => ['questionType' => 'rating']]);
	}

	public function testUpdateQuestionRejectsInvalidExtraSettingsWithUnchangedSubtype(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setOrder(1);
		$question->setType(Constants::ANSWER_TYPE_GRID);
		$question->setExtraSettings(['questionType' => 'radio']);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->formsService->method('areExtraSettingsValid')->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->questionMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->updateQuestion(1, 7, ['extraSettings' => ['questionType' => 'radio', 'rows' => 'invalid']]);
	}

	public function testUpdateQuestionClearsConfirmationEmailQuestionIdWhenQuestionStopsBeingEmail(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');
		$form->setConfirmationEmailQuestionId(7);

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setType(Constants::ANSWER_TYPE_SHORT);
		$question->setExtraSettings(['validationType' => 'email']);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);
		$this->formsService
			->method('isFormArchived')
			->with($form)
			->willReturn(false);
		$this->formsService
			->method('areExtraSettingsValid')
			->with(['validationType' => 'text'], Constants::ANSWER_TYPE_SHORT)
			->willReturn(true);

		$this->questionMapper->expects($this->once())
			->method('findById')
			->with(7)
			->willReturn($question);
		$this->questionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Question $updatedQuestion): bool => $updatedQuestion->getId() === 7));

		$this->formMapper->expects($this->once())
			->method('update')
			->with($form);

		$this->assertEquals(new DataResponse(7), $this->apiController->updateQuestion(1, 7, [
			'extraSettings' => ['validationType' => 'text'],
		]));
		$this->assertNull($form->getConfirmationEmailQuestionId());
	}

	public static function dataUpdateQuestionRejectsForbiddenKeys(): array {
		return [
			'id' => [['id' => 8]],
			'formId' => [['formId' => 2]],
			'order' => [['order' => 1]],
			'extraSettingsJson' => [['extraSettingsJson' => '{"foo":"bar"}']],
			'unknown key' => [['foo' => 'bar']],
			'TEXT' => [['TEXT' => 'x']],
		];
	}

	/**
	 * @dataProvider dataUpdateQuestionRejectsForbiddenKeys
	 */
	public function testUpdateQuestionRejectsForbiddenKeys(array $keyValuePairs): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setType(Constants::ANSWER_TYPE_SHORT);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);
		$this->formsService
			->method('isFormArchived')
			->willReturn(false);
		$this->formsService
			->method('areExtraSettingsValid')
			->willReturn(true);
		$this->questionMapper
			->method('findById')
			->with(7)
			->willReturn($question);

		$this->questionMapper->expects($this->never())->method('update');
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->updateQuestion(1, 7, $keyValuePairs);
	}

	public function testUpdateQuestionAcceptsAllowedKeys(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setType(Constants::ANSWER_TYPE_SHORT);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);
		$this->formsService
			->method('isFormArchived')
			->willReturn(false);
		$this->questionMapper
			->method('findById')
			->with(7)
			->willReturn($question);

		$this->questionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Question $updated): bool => $updated->getId() === 7 && $updated->getText() === 'New text'));

		$this->assertEquals(new DataResponse(7), $this->apiController->updateQuestion(1, 7, ['Text' => 'New text']));
	}

	public function testUpdateQuestionRejectsInvalidExtraSettings(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setType(Constants::ANSWER_TYPE_SHORT);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);
		$this->formsService
			->method('isFormArchived')
			->willReturn(false);
		$this->formsService->expects($this->once())
			->method('areExtraSettingsValid')
			->with(['foo' => 'bar'], Constants::ANSWER_TYPE_SHORT)
			->willReturn(false);
		$this->questionMapper
			->method('findById')
			->with(7)
			->willReturn($question);

		$this->questionMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->updateQuestion(1, 7, ['EXTRASETTINGS' => ['foo' => 'bar']]);
	}

	public static function dataUpdateOptionRejectsForbiddenKeys(): array {
		return [
			'id' => [['id' => 9]],
			'questionId' => [['questionId' => 8]],
			'unknown key' => [['foo' => 'bar']],
			'TEXT' => [['TEXT' => 'x']],
		];
	}

	/**
	 * @dataProvider dataUpdateOptionRejectsForbiddenKeys
	 */
	public function testUpdateOptionRejectsForbiddenKeys(array $keyValuePairs): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);

		$option = new Option();
		$option->setId(3);
		$option->setQuestionId(7);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);
		$this->formsService
			->method('isFormArchived')
			->willReturn(false);
		$this->optionMapper
			->method('findById')
			->with(3)
			->willReturn($option);
		$this->questionMapper
			->method('findById')
			->with(7)
			->willReturn($question);

		$this->optionMapper->expects($this->never())->method('update');
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->updateOption(1, 7, 3, $keyValuePairs);
	}

	public function testUpdateOptionAcceptsAllowedKeys(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);

		$option = new Option();
		$option->setId(3);
		$option->setQuestionId(7);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);
		$this->formsService
			->method('isFormArchived')
			->willReturn(false);
		$this->optionMapper
			->method('findById')
			->with(3)
			->willReturn($option);
		$this->questionMapper
			->method('findById')
			->with(7)
			->willReturn($question);

		$this->optionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Option $updated): bool => $updated->getId() === 3 && $updated->getText() === 'New text' && $updated->getQuestionId() === null));

		$this->assertEquals(new DataResponse(3), $this->apiController->updateOption(1, 7, 3, ['Text' => 'New text']));
	}

	private function optionMediaSetup(string $questionType, ?array $storedMedia = null): Option {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setFormId(1);
		$question->setType($questionType);

		$option = new Option();
		$option->setId(3);
		$option->setQuestionId(7);
		$option->setMedia($storedMedia);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->willReturn(false);
		$this->optionMapper->method('findById')->with(3)->willReturn($option);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		return $option;
	}

	public function testUpdateOptionStoresMediaWithDetectedType(): void {
		$stored = ['url' => 'https://old.example/a.png', 'alt' => null, 'type' => null];
		$this->optionMediaSetup(Constants::ANSWER_TYPE_MULTIPLEUNIQUE, $stored);
		$media = ['url' => 'https://cloud.example/s/abc', 'alt' => 'A cat', 'type' => null];
		$this->mediaService->expects($this->once())
			->method('withDetectedType')
			->with(['media' => $media], ['media' => $stored])
			->willReturn(['media' => ['url' => $media['url'], 'alt' => 'A cat', 'type' => 'image']]);
		$this->optionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Option $updated): bool => $updated->getMedia() === ['url' => $media['url'], 'alt' => 'A cat', 'type' => 'image']));

		$response = $this->apiController->updateOption(1, 7, 3, ['media' => $media]);

		$this->assertSame('media-type=(7)', $response->getHeaders()['X-Forms-Adjusted']);
	}

	public function testUpdateOptionRemovesMedia(): void {
		$this->optionMediaSetup(Constants::ANSWER_TYPE_MULTIPLE, ['url' => 'https://cloud.example/s/abc', 'type' => 'image']);
		$this->mediaService->expects($this->never())->method('withDetectedType');
		$this->optionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Option $updated): bool => $updated->getMedia() === null && isset($updated->getUpdatedFields()['mediaJson'])));

		$response = $this->apiController->updateOption(1, 7, 3, ['media' => null]);

		$this->assertArrayNotHasKey('X-Forms-Adjusted', $response->getHeaders());
	}

	public static function dataUpdateOptionRejectsMedia(): array {
		return [
			'not a choice question' => [Constants::ANSWER_TYPE_DROPDOWN, ['url' => 'https://cloud.example/s/abc'], 'Only options of checkbox and radio questions can have media'],
			'unknown key' => [Constants::ANSWER_TYPE_MULTIPLE, ['url' => 'https://cloud.example/s/abc', 'foo' => 'bar'], 'Invalid media, will not update'],
			'not an object' => [Constants::ANSWER_TYPE_MULTIPLE, 'https://cloud.example/s/abc', 'Invalid media, will not update'],
			'not http' => [Constants::ANSWER_TYPE_MULTIPLE, ['url' => 'javascript:alert(1)'], 'Invalid media, will not update'],
		];
	}

	/**
	 * @dataProvider dataUpdateOptionRejectsMedia
	 */
	public function testUpdateOptionRejectsMedia(string $questionType, mixed $media, string $message): void {
		$this->optionMediaSetup($questionType);
		$this->optionMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage($message);

		$this->apiController->updateOption(1, 7, 3, ['media' => $media]);
	}

	public static function dataUpdateQuestionKeepsConfirmationEmailQuestionId(): array {
		return [
			'email validation sent again' => [['extraSettings' => ['validationType' => 'email']]],
			'only text changed' => [['text' => 'Your email address']],
		];
	}

	/**
	 * @dataProvider dataUpdateQuestionKeepsConfirmationEmailQuestionId
	 */
	public function testUpdateQuestionKeepsConfirmationEmailQuestionIdWhileQuestionStaysEmail(array $keyValuePairs): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');
		$form->setConfirmationEmailQuestionId(7);

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setType(Constants::ANSWER_TYPE_SHORT);
		$question->setExtraSettings(['validationType' => 'email']);

		$this->formsService->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);
		$this->formsService->method('isFormArchived')
			->willReturn(false);
		$this->formsService->method('areExtraSettingsValid')
			->willReturn(true);
		$this->questionMapper->method('findById')
			->with(7)
			->willReturn($question);

		$this->assertEquals(new DataResponse(7), $this->apiController->updateQuestion(1, 7, $keyValuePairs));
		$this->assertSame(7, $form->getConfirmationEmailQuestionId());
	}

	public static function dataUploadFilesChecksAllowedFileExtensions(): array {
		return [
			'detected type matches an allowed extension' => ['text/plain', true],
			'detected type matches no allowed extension' => ['image/png', false],
		];
	}

	/**
	 * @dataProvider dataUploadFilesChecksAllowedFileExtensions
	 */
	public function testUploadFilesChecksAllowedFileExtensions(string $detectedMimeType, bool $allowed): void {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId('currentUser');
		$question = Question::fromParams([
			'formId' => 1,
			'type' => Constants::ANSWER_TYPE_FILE,
			'extraSettings' => ['allowedFileExtensions' => ['txt']],
		]);

		$this->formsService->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);
		$this->formsService->method('canSubmit')
			->willReturn(true);
		$this->questionMapper->method('findById')
			->with(10)
			->willReturn($question);
		$this->request->method('getUploadedFile')
			->with('files')
			->willReturn([
				'size' => [100],
				'tmp_name' => [tempnam('/tmp', 'test')],
				'name' => ['file.txt'],
				'error' => [0],
			]);
		\OCA\Forms\Controller\is_uploaded_file(true);

		$this->mimeTypeDetector->method('detectContent')
			->willReturn($detectedMimeType);
		$this->mimeTypeDetector->method('getAllAliases')
			->willReturn([]);
		$this->mimeTypeDetector->expects($this->once())
			->method('getAllMappings')
			->willReturn(['txt' => ['text/plain'], 'png' => ['image/png']]);

		$userFolder = $this->createUserFolderMock();
		$userFolder->method('getStorage')
			->willReturn($this->createMock(IStorage::class));
		$this->filePathHelper->expects($allowed ? $this->once() : $this->never())
			->method('getUploadFolder')
			->willThrowException(new \RuntimeException('File type accepted'));
		$this->storage->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		if ($allowed) {
			$this->expectExceptionMessage('File type accepted');
		} else {
			$this->expectException(OCSBadRequestException::class);
			$this->expectExceptionMessage('File type is not allowed. Allowed file types: txt');
		}
		$this->apiController->uploadFiles(1, 10, '');
	}

	public function testDeleteQuestionClearsConfirmationEmailQuestionIdWhenDeletingSelectedQuestion(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');
		$form->setConfirmationEmailQuestionId(7);

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setOrder(1);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);
		$this->formsService
			->method('isFormArchived')
			->with($form)
			->willReturn(false);

		$this->questionMapper->expects($this->once())
			->method('findById')
			->with(7)
			->willReturn($question);
		$this->questionMapper->expects($this->once())
			->method('findByForm')
			->with(1)
			->willReturn([]);
		$this->questionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Question $updatedQuestion): bool => $updatedQuestion->getId() === 7 && $updatedQuestion->getOrder() === 0));

		$this->formMapper->expects($this->once())
			->method('update')
			->with($form);

		$this->assertEquals(new DataResponse(7), $this->apiController->deleteQuestion(1, 7));
		$this->assertNull($form->getConfirmationEmailQuestionId());
	}

	public function testDeleteQuestionRejectsDeletedQuestion(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willThrowException(new DoesNotExistException('Question not found'));
		$this->questionMapper->expects($this->never())->method('update');
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException(OCSNotFoundException::class);
		$this->apiController->deleteQuestion(1, 7);
	}

	public function testNewQuestionRejectsUnknownGridCellType(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->formsService->method('areExtraSettingsValid')
			->with(['questionType' => 'stars'], Constants::ANSWER_TYPE_GRID)
			->willReturn(false);
		$this->questionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->newQuestion(1, Constants::ANSWER_TYPE_GRID, 'stars');
	}

	public function testNewQuestionStoresGridCellType(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->formsService->method('areExtraSettingsValid')
			->with(['questionType' => Constants::ANSWER_GRID_TYPE_RADIO], Constants::ANSWER_TYPE_GRID)
			->willReturn(true);
		$this->questionMapper->method('findByForm')->with(1)->willReturn([]);
		$this->questionMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn (Question $question): bool => $question->getType() === Constants::ANSWER_TYPE_GRID
				&& $question->getExtraSettings() === ['questionType' => Constants::ANSWER_GRID_TYPE_RADIO]))
			->willReturnCallback(function (Question $question): Question {
				$question->setId(9);
				return $question;
			});
		$this->formsService->method('getQuestion')->with(9)->willReturn(['id' => 9]);

		$response = $this->apiController->newQuestion(1, Constants::ANSWER_TYPE_GRID, Constants::ANSWER_GRID_TYPE_RADIO);
		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
	}

	public static function dataNewQuestionGridWithoutSubtype(): array {
		return [
			'omitted' => [null],
			'empty' => [''],
			'zero' => ['0'],
		];
	}

	/**
	 * @dataProvider dataNewQuestionGridWithoutSubtype
	 */
	public function testNewQuestionRejectsGridWithoutSubtype(?string $subtype): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->newQuestion(1, Constants::ANSWER_TYPE_GRID, $subtype);
	}

	public static function dataNewQuestionInvalidSubtype(): array {
		return [
			'linear scale' => [Constants::ANSWER_TYPE_LINEARSCALE],
		];
	}

	/**
	 * @dataProvider dataNewQuestionInvalidSubtype
	 */
	public function testNewQuestionRejectsInvalidSubtype(string $type): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->formsService->method('areExtraSettingsValid')
			->with(['questionType' => 'stars'], $type)
			->willReturn(false);
		$this->questionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->newQuestion(1, $type, 'stars');
	}

	public function testCloneQuestionRejectsDeletedQuestion(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willThrowException(new DoesNotExistException('Question not found'));
		$this->questionMapper->expects($this->never())->method('insert');

		$this->expectException(NoSuchFormException::class);
		$this->expectExceptionMessage('Could not find question');
		$this->expectExceptionCode(Http::STATUS_NOT_FOUND);
		$this->apiController->newQuestion(1, null, null, '', 7);
	}

	public static function dataNewQuestionSubtype(): array {
		return [
			'rating' => ['rating', ['questionType' => 'rating']],
			'promoter score with its fixed range' => ['promoter', ['questionType' => 'promoter', 'optionsLowest' => 0, 'optionsHighest' => 10]],
		];
	}

	/**
	 * @dataProvider dataNewQuestionSubtype
	 */
	public function testNewQuestionStoresSubtype(string $subtype, array $expectedSettings): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->formsService->expects($this->once())
			->method('areExtraSettingsValid')
			->with($expectedSettings, Constants::ANSWER_TYPE_LINEARSCALE)
			->willReturn(true);
		$this->questionMapper->method('findByForm')->with(1)->willReturn([]);

		$stored = null;
		$this->questionMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Question $question) use (&$stored) {
				$question->setId(5);
				$stored = $question;
				return $question;
			});
		$this->formsService->method('getQuestion')->with(5)->willReturnCallback(function () use (&$stored) {
			return $stored->read();
		});

		$response = $this->apiController->newQuestion(1, Constants::ANSWER_TYPE_LINEARSCALE, $subtype);

		$this->assertSame($expectedSettings, $stored->getExtraSettings());
		$this->assertSame($expectedSettings, $response->getData()['extraSettings']);
	}

	/**
	 * @param list<string> $types
	 * @return list<Question>
	 */
	private static function questionsOfTypes(array $types): array {
		return array_map(static function (string $type, int $index): Question {
			$question = new Question();
			$question->setId($index + 1);
			$question->setCorrelationId(self::q($index + 1));
			$question->setFormId(1);
			$question->setOrder($index + 1);
			$question->setType($type);
			$question->setExtraSettings([]);
			return $question;
		}, $types, array_keys($types));
	}

	private function allowEditingForm(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');
		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->formsService->method('areExtraSettingsValid')->willReturn(true);
	}

	public static function dataNewQuestionOutsideSections(): array {
		return [
			'section appended below questions' => [['short', 'long'], 'section', null],
			'section between questions' => [['short', 'long'], 'section', 2],
			'question above the first section' => [['section', 'short'], 'short', 1],
			'question before the first section of a form with a question outside' => [['short', 'section'], 'long', 1],
		];
	}

	/**
	 * @dataProvider dataNewQuestionOutsideSections
	 */
	public function testNewQuestionRejectsQuestionsOutsideSections(array $types, string $type, ?int $position): void {
		$this->allowEditingForm();
		$this->questionMapper->method('findByForm')->with(1)->willReturn(self::questionsOfTypes($types));
		$this->questionMapper->expects($this->never())->method('insert');
		$this->questionMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Every question must be in a section');
		$this->apiController->newQuestion(1, $type, null, '', null, $position);
	}

	public static function dataNewQuestionKeepingSections(): array {
		return [
			'section on top of questions' => [['short', 'long'], 'section', 1],
			'question in a section' => [['section', 'short'], 'short', 2],
			'question appended to a form with a question outside sections' => [['short', 'section'], 'long', null],
			'section in a form without questions' => [[], 'section', null],
		];
	}

	/**
	 * @dataProvider dataNewQuestionKeepingSections
	 */
	public function testNewQuestionKeepsQuestionsInSections(array $types, string $type, ?int $position): void {
		$this->allowEditingForm();
		$this->questionMapper->method('findByForm')->with(1)->willReturn(self::questionsOfTypes($types));
		$stored = null;
		$this->questionMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Question $question) use (&$stored) {
				$question->setId(9);
				$stored = $question;
				return $question;
			});
		$this->formsService->method('getQuestion')->with(9)->willReturnCallback(function () use (&$stored) {
			return $stored->read();
		});

		$response = $this->apiController->newQuestion(1, $type, null, '', null, $position);

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
	}

	public function testNewSectionRemovesJumpsIntoItsMiddle(): void {
		$this->allowEditingForm();
		$questions = self::questionsOfTypes(['section', 'short', 'short']);
		$questions[1]->setExtraSettings(['next' => self::q(3)]);
		$stored = null;
		$this->questionMapper->method('findByForm')->with(1)->willReturnCallback(function () use (&$stored, $questions) {
			return $stored === null ? $questions : [$questions[0], $questions[1], $stored, $questions[2]];
		});
		$this->questionMapper->method('insert')->willReturnCallback(function (Question $question) use (&$stored) {
			$question->setId(9);
			$stored = $question;
			return $question;
		});
		$this->formsService->method('getQuestion')->with(9)->willReturnCallback(function () use (&$stored) {
			return $stored->read();
		});

		$response = $this->apiController->newQuestion(1, 'section', null, '', null, 3);

		$this->assertSame([], $questions[1]->getExtraSettings());
		$this->assertSame('removed-jumps=(2)', $response->getHeaders()['X-Forms-Adjusted']);
	}

	public function testCloneQuestionRejectsCloneAboveTheFirstSection(): void {
		$this->allowEditingForm();
		$questions = self::questionsOfTypes(['section', 'short']);
		$this->questionMapper->method('findById')->with(2)->willReturn($questions[1]);
		$this->questionMapper->method('findByForm')->with(1)->willReturn($questions);
		$this->questionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Every question must be in a section');
		$this->apiController->newQuestion(1, null, null, '', 2, 1);
	}

	public function testReorderQuestionsRejectsQuestionsAboveTheFirstSection(): void {
		$this->allowEditingForm();
		$questions = self::questionsOfTypes(['section', 'short', 'long']);
		$this->questionMapper->method('findByForm')->with(1)->willReturn($questions);
		$this->questionMapper->method('findById')->willReturnCallback(fn (int $id): Question => $questions[$id - 1]);
		$this->questionMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Every question must be in a section');
		$this->apiController->reorderQuestions(1, [2, 1, 3]);
	}

	public static function dataDeleteSection(): array {
		return [
			'the first section: its questions join the next section' => [1, [2 => 2, 3 => 3, 4 => 1, 5 => 4], 'removed-jumps=(2)'],
			'a later section: its questions join the section before' => [4, [1 => 1, 2 => 2, 3 => 3, 5 => 4], null],
		];
	}

	/**
	 * @dataProvider dataDeleteSection
	 */
	public function testDeleteSectionKeepsQuestionsInSections(int $deletedId, array $expectedOrders, ?string $header): void {
		$this->allowEditingForm();
		$questions = self::questionsOfTypes(['section', 'short', 'long', 'section', 'short']);
		$questions[1]->setExtraSettings(['next' => self::q(4)]);
		$remaining = array_values(array_filter($questions, static fn (Question $question): bool => $question->getId() !== $deletedId));
		$this->questionMapper->method('findById')->with($deletedId)->willReturn($questions[$deletedId - 1]);
		$this->questionMapper->method('findByForm')->with(1)->willReturn($remaining);
		$stored = [];
		$this->questionMapper->method('update')->willReturnCallback(static function (Question $question) use (&$stored): Question {
			$stored[] = $question->getId();
			return $question;
		});

		$response = $this->apiController->deleteQuestion(1, $deletedId);

		$orders = [];
		foreach ($remaining as $question) {
			$orders[$question->getId()] = $question->getOrder();
		}
		ksort($orders);
		$this->assertSame($expectedOrders, $orders);
		$this->assertSame($header, $response->getHeaders()['X-Forms-Adjusted'] ?? null);
		$this->assertSame($header === null ? ['next' => self::q(4)] : [], $questions[1]->getExtraSettings());
		$this->assertSame(array_unique($stored), $stored);
	}

	#[TestWith([-1, true])]
	#[TestWith([60, false])]
	public function testOwnerLocksAFormAfterTheLockOfAnotherUserExpired(int $lockedFor, bool $isLocked): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'currentUser', 'accessEnum' => 0, 'lockedBy' => 'editor', 'lockedUntil' => time() + $lockedFor]);
		$this->formsService->method('getFormIfAllowed')->willReturn($form);

		if (!$isLocked) {
			$this->expectException(OCSForbiddenException::class);
		}
		$this->apiController->updateForm(7, ['lockedUntil' => 0]);

		$this->assertSame('currentUser', $form->getLockedBy());
		$this->assertSame(0, $form->getLockedUntil());
	}

	public function testTeamAdminLocksInTheirOwnName(): void {
		$this->teamAdmins = ['currentUser'];
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'teamOwner', 'teamId' => 'team1', 'accessEnum' => 0]);
		$this->formsService->method('getFormIfAllowed')->willReturn($form);

		$this->apiController->updateForm(7, ['lockedUntil' => 0]);

		$this->assertSame('currentUser', $form->getLockedBy());
		$this->assertSame(0, $form->getLockedUntil());
	}

	public function testTheOwnerOfATeamFormCannotBeChanged(): void {
		$this->teamAdmins = ['currentUser'];
		$this->formsService->method('getFormIfAllowed')
			->willReturn(Form::fromParams(['id' => 7, 'ownerId' => 'teamOwner', 'teamId' => 'team1', 'accessEnum' => 0]));
		$this->formsService->expects($this->never())->method('transferOwnership');

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->updateForm(7, ['ownerId' => 'currentUser']);
	}

	public static function dataDeleteFormAsksForTheNeededRight(): array {
		return [
			'to the trash' => [true, false, Constants::FORM_ACTION_TRASH],
			'permanently' => [true, true, 'all'],
			'without the trash' => [false, false, 'all'],
		];
	}

	#[DataProvider('dataDeleteFormAsksForTheNeededRight')]
	public function testDeleteFormAsksForTheNeededRight(bool $trashEnabled, bool $permanent, string $right): void {
		$this->configService->method('getAllowTrash')->willReturn($trashEnabled);
		$this->configService->method('getAllowPermanentDelete')->willReturn(true);
		$this->formsService->expects($this->once())->method('getFormIfAllowed')->with(7, $right, $permanent)
			->willReturn(Form::fromParams(['id' => 7, 'ownerId' => 'currentUser', 'accessEnum' => 0]));

		$this->apiController->deleteForm(7, $permanent);
	}

	public function testUploadFilesRefusesAFileThatDoesNotFit(): void {
		$form = Form::fromParams(['id' => 1, 'ownerId' => 'currentUser']);
		$this->formsService->method('loadFormForSubmission')->willReturn($form);
		$this->formsService->method('canSubmit')->willReturn(true);
		$this->questionMapper->method('findById')->willReturn(Question::fromParams(['id' => 10, 'formId' => 1, 'type' => Constants::ANSWER_TYPE_FILE]));
		$this->request->method('getUploadedFile')->willReturn(['size' => [100], 'tmp_name' => ['/tmp/file'], 'name' => ['file.txt'], 'error' => [0]]);
		\OCA\Forms\Controller\is_uploaded_file(true);
		$folder = $this->createMock(Folder::class);
		$folder->method('getStorage')->willReturn($this->createMock(IStorage::class));
		$folder->method('getFreeSpace')->willReturn(99);
		$folder->expects($this->never())->method('newFile');
		$this->filePathHelper->method('getUploadFolder')->willReturn($folder);

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Not enough free space to store the file "file.txt".');
		$this->apiController->uploadFiles(1, 10, '');
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testTheFolderOfATeamFormIsSharedWithItsFirstFile(bool $isFirst): void {
		$form = Form::fromParams(['id' => 1, 'ownerId' => 'currentUser', 'teamId' => 'team1']);
		$folder = $this->createMock(Folder::class);
		$this->filePathHelper->method('lacksTeamUploadFolder')->with($form)->willReturn($isFirst);
		$this->filePathHelper->method('getUploadFolder')->with($form, 'Forms/1 - Form/2/3 - CV')->willReturn($folder);
		$this->uploadedFilesShareService->expects($isFirst ? $this->once() : $this->never())->method('addAllForForm')->with($form);

		$this->assertSame($folder, (new \ReflectionMethod($this->apiController, 'getAnswerFolder'))->invoke($this->apiController, $form, 'Forms/1 - Form/2/3 - CV'));
	}

	public static function dataTeamChanges(): array {
		return [
			'into a team' => [null, 'team1', 'moveToTeam'],
			'to another team' => ['team1', 'team2', 'moveToTeam'],
			'out of the team' => ['team1', null, 'moveToUser'],
			'same team' => ['team1', 'team1', null],
			'personal form stays personal' => [null, null, null],
		];
	}

	#[DataProvider('dataTeamChanges')]
	public function testUpdateFormMovesAFormBetweenTeams(?string $teamId, ?string $newTeamId, ?string $method): void {
		$this->teamAdmins = ['currentUser'];
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'teamOwner', 'teamId' => $teamId, 'accessEnum' => 0, 'state' => Constants::FORM_STATE_ARCHIVED]);
		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('isFormArchived')->willReturn(true);
		$this->formsService->expects($this->never())->method('obtainFormLock');
		foreach (['moveToTeam' => [$form, $newTeamId, 'currentUser', true], 'moveToUser' => [$form, 'currentUser', true]] as $name => $arguments) {
			$this->teamFormsService->expects($name === $method ? $this->once() : $this->never())->method($name)->with(...$arguments);
		}

		$this->assertSame(7, $this->apiController->updateForm(7, ['teamId' => $newTeamId], true)->getData());
	}

	public static function dataRefusedTeamChanges(): array {
		return [
			'member who is no admin' => [[], ['teamId' => 'team2'], OCSForbiddenException::class],
			'with another key' => [['currentUser'], ['teamId' => 'team2', 'title' => 'New'], OCSForbiddenException::class],
			'no id' => [['currentUser'], ['teamId' => 5], OCSBadRequestException::class],
		];
	}

	#[DataProvider('dataRefusedTeamChanges')]
	public function testUpdateFormRefusesATeamChange(array $admins, array $keyValuePairs, string $exception): void {
		$this->teamAdmins = $admins;
		$this->editTeamForm();
		$this->teamFormsService->expects($this->never())->method('moveToTeam');

		$this->expectException($exception);
		$this->apiController->updateForm(7, $keyValuePairs);
	}

	public function testGetTeams(): void {
		$teams = [['id' => 'team1', 'displayName' => 'Marketing']];
		$this->circlesService->method('getTeamsForForms')->with('currentUser')->willReturn($teams);

		$this->assertSame($teams, $this->apiController->getTeams()->getData());
	}

	public function testNewFormForATeam(): void {
		$this->configService->method('canCreateForms')->willReturn(true);
		$this->teamFormsService->expects($this->once())->method('assignToTeam')->with($this->isInstanceOf(Form::class), 'team1', 'currentUser')
			->willReturnCallback(static function (Form $form): void {
				$form->setTeamId('team1');
				$form->setOwnerId('teamOwner');
			});
		$this->formMapper->expects($this->never())->method('insert');
		$this->teamFormsService->expects($this->once())->method('insertForm')->willReturnCallback(static function (Form $form): void {
			$form->setId(7);
		});

		$this->apiController->newForm(teamId: 'team1');
		$this->assertAuditLogged([[Operation::FormCreated, 'Form %s was created by "%s"', ['formId' => 7, 'createdBy' => 'currentUser', 'teamId' => 'team1']]]);
	}

	public function testCloneFormForATeam(): void {
		$this->configService->method('canCreateForms')->willReturn(true);
		$oldForm = Form::fromParams(['id' => 7, 'title' => 'Old form', 'ownerId' => 'currentUser', 'accessEnum' => 0]);
		$this->formsService->method('getFormIfAllowed')->with(7)->willReturn($oldForm);
		$this->formsService->method('generateFormHash')->willReturn('new hash');
		$this->teamFormsService->expects($this->once())->method('assignToTeam')
			->with($this->logicalNot($this->identicalTo($oldForm)), 'team1', 'currentUser', $this->identicalTo($oldForm))
			->willReturnCallback(static function (Form $form): void {
				$form->setTeamId('team1');
			});
		$this->formMapper->expects($this->never())->method('insert');
		$this->teamFormsService->expects($this->once())->method('insertForm')->willReturnCallback(function (Form $form): void {
			$this->assertSame('team1', $form->getTeamId());
			$form->setId(14);
		});

		$this->apiController->newForm(7, 'team1');
	}

	public function testCloneFormForATeamStoresNothingIfItIsRefused(): void {
		$this->configService->method('canCreateForms')->willReturn(true);
		$this->formsService->method('getFormIfAllowed')->willReturn(Form::fromParams(['id' => 7, 'title' => 'Old form', 'ownerId' => 'currentUser', 'accessEnum' => 0]));
		$this->formsService->method('generateFormHash')->willReturn('new hash');
		$this->teamFormsService->method('assignToTeam')->willThrowException(new OCSForbiddenException());
		$this->teamFormsService->expects($this->never())->method('insertForm');

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->newForm(7, 'team1');
	}

	public function testNewFormForATeamNeedsTheRightToCreateForms(): void {
		$this->configService->method('canCreateForms')->willReturn(false);
		$this->teamFormsService->expects($this->never())->method('assignToTeam');

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->newForm(teamId: 'team1');
	}

	private function editTeamForm(): Form {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'teamOwner', 'teamId' => 'team1', 'accessEnum' => 0, 'state' => 0]);
		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('getPermissions')->willReturn(Constants::PERMISSIONS_TEAM_MEMBER);
		return $form;
	}

	public function testFileQuestionsNeedATeamFolder(): void {
		$this->hasStorage = false;
		$this->editTeamForm();
		$this->formsService->method('areExtraSettingsValid')->willReturn(true);
		$this->questionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('File questions need a team folder');
		$this->apiController->newQuestion(7, Constants::ANSWER_TYPE_FILE);
	}

	public function testFileQuestionsCannotBeClonedWithoutATeamFolder(): void {
		$this->hasStorage = false;
		$this->editTeamForm();
		$this->questionMapper->method('findById')->willReturn(Question::fromParams(['id' => 3, 'formId' => 7, 'type' => Constants::ANSWER_TYPE_FILE]));
		$this->questionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('File questions need a team folder');
		$this->apiController->newQuestion(7, fromId: 3);
	}

	/**
	 * Set up form 7 of a team and the personal form 2 with a question, both editable for the current user
	 */
	private function setUpCopyIntoTeamForm(Question $source): void {
		$this->formsService->method('getFormIfAllowed')
			->with($this->anything(), Constants::PERMISSION_EDIT)
			->willReturnCallback(static fn (int $id): Form => $id === 7
				? Form::fromParams(['id' => 7, 'ownerId' => 'teamOwner', 'teamId' => 'team1'])
				: Form::fromParams(['id' => $id, 'ownerId' => 'currentUser']));
		$this->questionMapper->method('findById')->willReturn($source);
		$this->questionMapper->method('insert')->willReturnArgument(0);
	}

	public static function dataCopyFileQuestionIntoATeamForm(): array {
		return [
			'duplicated without a team folder' => [false, false, 7],
			'copied without a team folder' => [true, false, 7],
			'cloned from another form without a team folder' => [false, false, 2],
			'copied from another form without a team folder' => [true, false, 2],
			'copied from another form with a team folder' => [true, true, 2],
		];
	}

	#[DataProvider('dataCopyFileQuestionIntoATeamForm')]
	public function testTeamMembersCopyFileQuestionsOnlyWithATeamFolder(bool $several, bool $hasStorage, int $sourceFormId): void {
		$this->hasStorage = $hasStorage;
		$this->setUpCopyIntoTeamForm(Question::fromParams(['id' => 3, 'formId' => $sourceFormId, 'type' => Constants::ANSWER_TYPE_FILE]));
		$this->formMapper->expects($hasStorage ? $this->once() : $this->never())->method('writeLock');
		$this->questionMapper->expects($hasStorage ? $this->once() : $this->never())->method('insert');
		if (!$hasStorage) {
			$this->expectException(OCSForbiddenException::class);
			$this->expectExceptionMessage('File questions need a team folder');
		}

		$response = $several ? $this->apiController->copyQuestions(7, [3]) : $this->apiController->newQuestion(7, fromId: 3);
		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
	}

	public static function dataCopyMediaIntoATeamForm(): array {
		return [
			'media in the team folder' => [true, 2, true],
			'media from outside the team folder' => [false, 2, false],
			'duplicated media' => [false, 7, true],
		];
	}

	#[DataProvider('dataCopyMediaIntoATeamForm')]
	public function testCopiesInATeamFormKeepOnlyMediaOfTheTeamFolder(bool $mediaAllowed, int $sourceFormId, bool $isKept): void {
		$this->mediaAllowed = $mediaAllowed;
		$media = ['url' => 'https://cloud.example.com/s/abc'];
		$this->setUpCopyIntoTeamForm(Question::fromParams(['id' => 3, 'formId' => $sourceFormId, 'type' => Constants::ANSWER_TYPE_MULTIPLE, 'text' => 'Favourite colour', 'extraSettings' => ['media' => $media]]));
		$this->mediaService->method('withCurrentType')->willReturnArgument(0);
		$this->optionMapper->method('insert')->willReturnArgument(0);
		$this->optionMapper->method('findByQuestions')->willReturnCallback(static fn (array $ids): array => $ids === [3] ? [Option::fromParams(['id' => 4, 'questionId' => 3, 'text' => 'Red', 'media' => $media])] : []);

		$response = $this->apiController->copyQuestions(7, [3]);

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		[$copy] = $response->getData();
		$this->assertSame($isKept ? $media : null, ((array)$copy['extraSettings'])['media'] ?? null);
		$this->assertSame($isKept ? $media : null, $copy['options'][0]['media']);
		$this->assertSame(!$isKept, str_contains($response->getHeaders()['X-Forms-Adjusted'] ?? '', 'removed-media'));
	}

	public static function dataLinkedFileOfATeamForm(): array {
		return ['in the team folder' => [true], 'elsewhere' => [false]];
	}

	#[DataProvider('dataLinkedFileOfATeamForm')]
	public function testTheLinkedFileOfATeamFormIsInTheTeamFolder(bool $inFolder): void {
		$form = $this->editTeamForm();
		$node = $this->createMock(Folder::class);
		$node->method('getId')->willReturn(70);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('get')->with('Marketing/Results')->willReturn($node);
		$this->storage->method('getUserFolder')->with('currentUser')->willReturn($userFolder);
		$this->filePathHelper->method('isInStorage')->with($form, 70)->willReturn($inFolder);
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(71);
		$this->formMapper->expects($inFolder ? $this->exactly(2) : $this->never())->method('update')->with($form);
		$this->submissionService->expects($inFolder ? $this->once() : $this->never())->method('writeFileToCloud')->willReturn($file);
		if (!$inFolder) {
			$this->expectException(OCSForbiddenException::class);
		}

		$this->apiController->updateForm(7, ['path' => 'Marketing/Results', 'fileFormat' => 'csv']);
		$this->assertSame(71, $form->getFileId());
	}

	public function testTheFolderOfAFileOfAnotherFormatMustBeInTheTeamFolder(): void {
		$form = $this->editTeamForm();
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(70);
		$node = $this->createMock(File::class);
		$node->method('getExtension')->willReturn('ods');
		$node->method('getParent')->willReturn($folder);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('get')->with('Results.ods')->willReturn($node);
		$this->storage->method('getUserFolder')->with('currentUser')->willReturn($userFolder);
		$this->filePathHelper->expects($this->once())->method('isInStorage')->with($form, 70)->willReturn(false);
		$this->submissionService->expects($this->never())->method('writeFileToCloud');

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->updateForm(7, ['path' => 'Results.ods', 'fileFormat' => 'csv']);
	}

	#[TestWith(['header image'])]
	#[TestWith(['question'])]
	#[TestWith(['option'])]
	public function testMediaOfATeamFormMustBeInTheTeamFolder(string $place): void {
		$this->mediaAllowed = false;
		$this->editTeamForm();
		$this->mediaService->method('isHeaderImageValid')->willReturn(true);
		$this->mediaService->method('withDetectedType')->willReturnArgument(0);
		$this->formsService->method('areExtraSettingsValid')->willReturn(true);
		$this->questionMapper->method('findById')->willReturn(Question::fromParams(['id' => 3, 'formId' => 7, 'type' => Constants::ANSWER_TYPE_MULTIPLE]));
		$this->optionMapper->method('findById')->willReturn(Option::fromParams(['id' => 4, 'questionId' => 3]));
		$this->formMapper->expects($this->never())->method('update');
		$this->questionMapper->expects($this->never())->method('update');
		$this->optionMapper->expects($this->never())->method('update');
		$media = ['url' => 'https://cloud.example.com/s/abc', 'type' => 'image'];

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('The media must be in the team folder');
		match ($place) {
			'header image' => $this->apiController->updateForm(7, ['headerImage' => $media]),
			'question' => $this->apiController->updateQuestion(7, 3, ['extraSettings' => ['media' => $media]]),
			'option' => $this->apiController->updateOption(7, 3, 4, ['media' => $media]),
		};
	}

	public function testCloneFormIsAPersonalForm(): void {
		$this->configService->method('canCreateForms')->willReturn(true);
		$this->formsService->method('getFormIfAllowed')->with(7)->willReturn(
			Form::fromParams(['id' => 7, 'title' => 'Team form', 'ownerId' => 'teamOwner', 'teamId' => 'team1', 'createdBy' => 'someone', 'accessEnum' => 0]),
		);
		$this->formsService->method('generateFormHash')->willReturn('new hash');
		$this->formMapper->expects($this->once())->method('insert')
			->with($this->callback(function (Form $form): bool {
				$form->setId(14);
				return $form->getOwnerId() === 'currentUser' && $form->getTeamId() === null && $form->getCreatedBy() === null;
			}));

		$this->apiController->newForm(7);
	}

	public function testCloneFormWithConfirmationEmailQuestionId(): void {
		$this->configService->method('canCreateForms')->willReturn(true);

		$oldForm = Form::fromParams([
			'id' => 7,
			'title' => 'Old Form',
			'ownerId' => 'currentUser',
			'confirmationEmailQuestionId' => 10,
		]);
		$this->formsService->method('getFormIfAllowed')->with(7)->willReturn($oldForm);
		$this->formsService->method('generateFormHash')->willReturn('new hash');

		$question = new Question();
		$question->setId(10);
		$question->setCorrelationId(self::q(10));
		$question->setFormId(7);
		$this->questionMapper->method('findByForm')->with(7)->willReturn([$question]);

		$clonedForm = null;
		$this->formMapper->expects($this->once())
			->method('insert')
			->with($this->callback(function (Form $form) use (&$clonedForm) {
				$form->setId(14);
				$clonedForm = $form;
				return true;
			}));

		$this->questionMapper->expects($this->once())
			->method('insert')
			->with($this->callback(function (Question $newQuestion) {
				$newQuestion->setId(11);
				return true;
			}));

		$this->formMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Form $form) => $form->getId() === 14 && $form->getConfirmationEmailQuestionId() === 11));

		$this->apiController->newForm(7);
		$this->assertEquals(11, $clonedForm->getConfirmationEmailQuestionId());
	}

	public function testCloneFormKeepsJumps(): void {
		$this->configService->method('canCreateForms')->willReturn(true);

		$oldForm = Form::fromParams(['id' => 7, 'title' => 'Old Form', 'ownerId' => 'currentUser']);
		$this->formsService->method('getFormIfAllowed')->with(7)->willReturn($oldForm);
		$this->formsService->method('generateFormHash')->willReturn('new hash');

		$trigger = new Question();
		$trigger->setId(10);
		$trigger->setCorrelationId(self::q(10));
		$trigger->setFormId(7);
		$trigger->setOrder(1);
		$trigger->setType(Constants::ANSWER_TYPE_MULTIPLEUNIQUE);
		$trigger->setExtraSettings(['goTo' => [['option' => self::o(100), 'target' => self::q(20)]]]);
		$target = new Question();
		$target->setId(20);
		$target->setCorrelationId(self::q(20));
		$target->setFormId(7);
		$target->setOrder(2);
		$target->setType(Constants::ANSWER_TYPE_SHORT);
		$this->questionMapper->method('findByForm')->with(7)->willReturn([$trigger, $target]);

		$option = Option::fromParams(['id' => 100, 'correlationId' => self::o(100), 'questionId' => 10, 'text' => 'Yes']);
		$this->optionMapper->method('findByQuestion')->willReturnCallback(fn (int $questionId) => $questionId === 10 ? [$option] : []);

		$this->formMapper->method('insert')->willReturnCallback(function (Form $form) {
			$form->setId(14);
			return $form;
		});
		$newIds = [10 => 11, 20 => 21];
		$copies = [];
		$this->questionMapper->method('insert')->willReturnCallback(function (Question $question) use (&$newIds, &$copies) {
			$question->setId(array_shift($newIds));
			$copies[] = $question;
			return $question;
		});
		$this->optionMapper->method('insert')->willReturnCallback(function (Option $option) {
			$option->setId(101);
			return $option;
		});
		$this->questionMapper->expects($this->never())->method('update');

		$this->apiController->newForm(7);

		$this->assertSame(['goTo' => [['option' => self::o(100), 'target' => self::q(20)]]], $copies[0]->getExtraSettings());
		$this->assertSame(self::q(20), $copies[1]->getCorrelationId());
	}

	public function testCloneFormDropsJumpsToQuestionsThatAreNotCopied(): void {
		$this->configService->method('canCreateForms')->willReturn(true);
		$this->formsService->method('getFormIfAllowed')->with(7)->willReturn(Form::fromParams(['id' => 7, 'title' => 'Old Form', 'ownerId' => 'currentUser']));
		$this->formsService->method('generateFormHash')->willReturn('new hash');

		$question = new Question();
		$question->setId(10);
		$question->setCorrelationId(self::q(10));
		$question->setFormId(7);
		$question->setOrder(1);
		$question->setType(Constants::ANSWER_TYPE_SHORT);
		$question->setExtraSettings(['next' => self::q(99)]);
		$this->questionMapper->method('findByForm')->with(7)->willReturn([$question]);
		$this->optionMapper->method('findByQuestion')->willReturn([]);
		$this->formMapper->method('insert')->willReturnCallback(function (Form $form) {
			$form->setId(14);
			return $form;
		});
		$this->questionMapper->method('insert')->willReturnCallback(function (Question $question) {
			$question->setId(11);
			return $question;
		});

		$this->questionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Question $copy) => $copy->getId() === 11 && $copy->getExtraSettings() === []));

		$this->apiController->newForm(7);
	}

	public function testCloneQuestionMapsOptionIdsOfJumps(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = new Question();
		$question->setId(7);
		$question->setCorrelationId(self::q(7));
		$question->setFormId(1);
		$question->setOrder(1);
		$question->setType(Constants::ANSWER_TYPE_MULTIPLEUNIQUE);
		$question->setExtraSettings(['goTo' => [['option' => self::o(70), 'target' => self::q(9)]]]);

		$target = Question::fromParams(['id' => 9, 'correlationId' => self::q(9), 'formId' => 1, 'order' => 2, 'type' => Constants::ANSWER_TYPE_SHORT]);

		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->questionMapper->method('findByForm')->with(1)->willReturn([$question, $target]);
		$this->optionMapper->method('findByQuestions')->willReturnCallback(fn (array $ids): array => in_array(7, $ids, true) ? [Option::fromParams(['id' => 70, 'correlationId' => self::o(70), 'questionId' => 7, 'text' => 'Yes'])] : []);
		$this->questionMapper->method('insert')->willReturnCallback(function (Question $question) {
			$question->setId(8);
			$question->setCorrelationId(self::q(8));
			return $question;
		});
		$this->optionMapper->method('insert')->willReturnCallback(function (Option $option) {
			$option->setId(80);
			$option->setCorrelationId(self::o(80));
			return $option;
		});

		$updated = [];
		$this->questionMapper->expects($this->exactly(2))
			->method('update')
			->willReturnCallback(function (Question $question) use (&$updated): Question {
				$updated[$question->getId()] = $question->getExtraSettings();
				return $question;
			});

		$response = $this->apiController->newQuestion(1, null, null, '', 7, 2);

		$this->assertSame(['goTo' => [['option' => self::o(80), 'target' => self::q(9)]]], $updated[8]);
		$this->assertSame(3, $target->getOrder());

		$this->assertSame(['goTo' => [['option' => self::o(80), 'target' => self::q(9)]]], $response->getData()['extraSettings']);
		$this->assertArrayNotHasKey('X-Forms-Adjusted', $response->getHeaders());
	}

	public function testCloneFormKeepsCorrelationIds(): void {
		$this->configService->method('canCreateForms')->willReturn(true);
		$this->formsService->method('getFormIfAllowed')->with(7)->willReturn(Form::fromParams(['id' => 7, 'title' => 'Old Form', 'ownerId' => 'currentUser']));
		$this->formsService->method('generateFormHash')->willReturn('new hash');

		$question = Question::fromParams(['id' => 10, 'correlationId' => '01936b7e-0000-7000-8000-000000000001', 'formId' => 7, 'type' => Constants::ANSWER_TYPE_MULTIPLE]);
		$this->questionMapper->method('findByForm')->with(7)->willReturn([$question]);
		$this->optionMapper->method('findByQuestion')->with(10)->willReturn([
			Option::fromParams(['id' => 100, 'correlationId' => '01936b7e-0000-7000-8000-000000000011', 'questionId' => 10, 'text' => 'Yes']),
		]);
		$this->formMapper->method('insert')->willReturnCallback(function (Form $form) {
			$form->setId(14);
			return $form;
		});

		$this->questionMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Question $newQuestion) {
				$this->assertSame('01936b7e-0000-7000-8000-000000000001', $newQuestion->getCorrelationId());
				$newQuestion->setId(11);
				return $newQuestion;
			});
		$this->optionMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Option $newOption) {
				$this->assertSame('01936b7e-0000-7000-8000-000000000011', $newOption->getCorrelationId());
				$newOption->setId(101);
				return $newOption;
			});

		$this->apiController->newForm(7);
	}

	public function testCloneQuestionGetsNewCorrelationIds(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$question = Question::fromParams(['id' => 7, 'correlationId' => '01936b7e-0000-7000-8000-000000000001', 'formId' => 1, 'order' => 1, 'type' => Constants::ANSWER_TYPE_MULTIPLE]);
		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formsService->method('isFormArchived')->with($form)->willReturn(false);
		$this->questionMapper->method('findById')->with(7)->willReturn($question);
		$this->questionMapper->method('findByForm')->with(1)->willReturn([$question]);
		$this->optionMapper->method('findByQuestions')->willReturnCallback(fn (array $ids): array => in_array(7, $ids, true) ? [
			Option::fromParams(['id' => 70, 'correlationId' => '01936b7e-0000-7000-8000-000000000011', 'questionId' => 7, 'text' => 'Yes']),
		] : []);

		$this->questionMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Question $newQuestion) {
				$this->assertNull($newQuestion->getCorrelationId());
				$newQuestion->setId(8);
				return $newQuestion;
			});
		$this->optionMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Option $newOption) {
				$this->assertNull($newOption->getCorrelationId());
				$newOption->setId(80);
				return $newOption;
			});

		$this->apiController->newQuestion(1, null, null, '', 7);
	}

	/**
	 * @param int $formId the form a copied question comes from
	 * @return Question the source question, with one text to recognise it by
	 */
	private function sourceQuestionInForm(int $formId): Question {
		return Question::fromParams([
			'id' => 10,
			'formId' => $formId,
			'order' => 1,
			'type' => 'short',
			'text' => 'Source question',
			'description' => '',
			'isRequired' => false,
		]);
	}

	public function testCloneQuestionFromAnotherForm(): void {
		$targetForm = Form::fromParams(['id' => 1, 'ownerId' => 'currentUser']);
		$sourceForm = Form::fromParams(['id' => 2, 'ownerId' => 'currentUser']);

		// Editing rights are checked on both forms: the one being added to, and the one
		// the question is read out of.
		$this->formsService->expects($this->exactly(2))
			->method('getFormIfAllowed')
			->willReturnCallback(fn (int $id, string $permission) => match ([$id, $permission]) {
				[1, Constants::PERMISSION_EDIT] => $targetForm,
				[2, Constants::PERMISSION_EDIT] => $sourceForm,
			});

		$this->questionMapper->method('findById')->with(10)->willReturn($this->sourceQuestionInForm(2));
		$this->optionMapper->method('findByQuestions')->willReturn([]);
		$this->questionMapper->method('findByForm')->with(1)->willReturn([
			Question::fromParams(['id' => 20, 'formId' => 1, 'order' => 3, 'type' => 'short']),
		]);

		$inserted = null;
		$this->questionMapper->expects($this->once())
			->method('insert')
			->with($this->callback(function (Question $question) use (&$inserted) {
				$inserted = $question;
				return true;
			}));

		$this->apiController->newQuestion(1, fromId: 10);

		// Created in the form it was copied into, not back in the one it came from.
		$this->assertEquals(1, $inserted->getFormId());
		$this->assertEquals(4, $inserted->getOrder());
		$this->assertEquals('Source question', $inserted->getText());
	}

	public function testCloneQuestionFromAnotherFormDropsJumpsToItsQuestions(): void {
		$targetForm = Form::fromParams(['id' => 1, 'ownerId' => 'currentUser']);
		$sourceForm = Form::fromParams(['id' => 2, 'ownerId' => 'currentUser']);
		$this->formsService->method('getFormIfAllowed')
			->willReturnCallback(fn (int $id) => $id === 1 ? $targetForm : $sourceForm);

		$source = Question::fromParams([
			'id' => 10,
			'formId' => 2,
			'order' => 1,
			'correlationId' => self::q(10),
			'type' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
			'extraSettings' => ['goTo' => [
				['option' => self::o(100), 'target' => self::q(11)],
				['option' => self::o(101), 'target' => Constants::JUMP_TARGET_SUBMIT],
			]],
		]);
		$this->questionMapper->method('findById')->with(10)->willReturn($source);
		$this->optionMapper->method('findByQuestions')->willReturnCallback(fn (array $ids): array => in_array(10, $ids, true) ? [
			Option::fromParams(['id' => 100, 'correlationId' => self::o(100), 'questionId' => 10, 'text' => 'Yes']),
			Option::fromParams(['id' => 101, 'correlationId' => self::o(101), 'questionId' => 10, 'text' => 'No']),
		] : []);
		$this->questionMapper->method('findByForm')->with(1)->willReturn([]);
		$this->questionMapper->method('insert')->willReturnCallback(function (Question $question) {
			$question->setId(8);
			return $question;
		});
		$this->optionMapper->method('insert')->willReturnCallback(function (Option $option) {
			$option->setId($option->getText() === 'Yes' ? 80 : 81);
			return $option;
		});

		$expected = ['goTo' => [['option' => self::o(101), 'target' => Constants::JUMP_TARGET_SUBMIT]]];
		$this->questionMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Question $question) => $question->getExtraSettings() === $expected));

		$response = $this->apiController->newQuestion(1, fromId: 10);

		$this->assertSame($expected, $response->getData()['extraSettings']);
		$this->assertSame('removed-jumps=(8)', $response->getHeaders()['X-Forms-Adjusted']);
	}

	public function testCloneQuestionIntoEmptyForm(): void {
		$targetForm = Form::fromParams(['id' => 1, 'ownerId' => 'currentUser']);
		$sourceForm = Form::fromParams(['id' => 2, 'ownerId' => 'currentUser']);
		$this->formsService->method('getFormIfAllowed')
			->willReturnCallback(fn (int $id) => $id === 1 ? $targetForm : $sourceForm);

		$this->questionMapper->method('findById')->with(10)->willReturn($this->sourceQuestionInForm(2));
		$this->optionMapper->method('findByQuestions')->willReturn([]);
		// A new form with nothing in it yet: the usual target when copying questions over.
		$this->questionMapper->method('findByForm')->with(1)->willReturn([]);

		$inserted = null;
		$this->questionMapper->expects($this->once())
			->method('insert')
			->with($this->callback(function (Question $question) use (&$inserted) {
				$inserted = $question;
				return true;
			}));

		$this->apiController->newQuestion(1, fromId: 10);

		$this->assertEquals(1, $inserted->getFormId());
		$this->assertEquals(1, $inserted->getOrder());
	}

	public function testCloneQuestionFromFormWithoutEditRights(): void {
		$targetForm = Form::fromParams(['id' => 1, 'ownerId' => 'currentUser']);
		$this->formsService->method('getFormIfAllowed')
			->willReturnCallback(function (int $id) use ($targetForm) {
				if ($id === 1) {
					return $targetForm;
				}
				throw new NoSuchFormException('User has no permissions to get this form');
			});

		$this->questionMapper->method('findById')->with(10)->willReturn($this->sourceQuestionInForm(2));
		// Nothing may be read out of a form the user cannot edit, let alone copied.
		$this->optionMapper->expects($this->never())->method('findByQuestions');
		$this->questionMapper->expects($this->never())->method('insert');

		$this->expectException(NoSuchFormException::class);
		$this->expectExceptionMessage('Could not find question');
		$this->expectExceptionCode(Http::STATUS_NOT_FOUND);
		$this->apiController->newQuestion(1, fromId: 10);
	}

	/**
	 * Set up copying questions into form 1, which the user can edit like every source form
	 *
	 * @param list<Question> $formQuestions the questions of form 1, deleted ones included
	 * @param list<Question> $sources the questions that can be copied
	 * @param list<Option> $sourceOptions the options of the questions that can be copied
	 * @return \ArrayObject<string, list<Question|Option>> the inserted questions (`questions`) and options (`options`) and the updated questions (`updated`), filled in while copying
	 */
	private function setUpCopy(array $formQuestions, array $sources, array $sourceOptions = []): \ArrayObject {
		$this->formsService->method('getFormIfAllowed')
			->willReturnCallback(fn (int $id): Form => Form::fromParams(['id' => $id, 'ownerId' => 'currentUser']));
		$this->formsService->method('isFormArchived')->willReturn(false);
		$sourcesById = [];
		foreach ($sources as $source) {
			$sourcesById[$source->getId()] = $source;
		}
		$this->questionMapper->method('findById')->willReturnCallback(fn (int $id): Question => $sourcesById[$id]);
		$this->optionMapper->method('findByQuestions')
			->willReturnCallback(fn (array $ids): array => array_values(array_filter($sourceOptions, static fn (Option $option): bool => in_array($option->getQuestionId(), $ids, true))));

		$result = new \ArrayObject(['questions' => [], 'options' => [], 'updated' => [], 'insertedInTransaction' => [], 'calls' => []]);
		$this->questionMapper->method('findByForm')->with(1, true)->willReturnCallback(function () use ($result, $formQuestions): array {
			$result['calls'] = [...$result['calls'], 'read questions'];
			return $formQuestions;
		});
		$this->questionMapper->method('insert')->willReturnCallback(function (Question $question) use ($result): Question {
			$result['insertedInTransaction'] = [...$result['insertedInTransaction'], $this->inTransaction];
			$id = 100 + count($result['questions']);
			$question->setId($id);
			if ($question->getCorrelationId() === null) {
				$question->setCorrelationId(self::q($id));
			}
			$result['questions'] = [...$result['questions'], $question];
			return $question;
		});
		$this->optionMapper->method('insert')->willReturnCallback(function (Option $option) use ($result): Option {
			$id = 200 + count($result['options']);
			$option->setId($id);
			if ($option->getCorrelationId() === null) {
				$option->setCorrelationId(self::o($id));
			}
			$result['options'] = [...$result['options'], $option];
			return $option;
		});
		$this->questionMapper->method('update')->willReturnCallback(function (Question $question) use ($result): Question {
			$result['updated'] = [...$result['updated'], $question];
			return $question;
		});
		return $result;
	}

	public function testCopyQuestionsKeepsCorrelationIdsUnlessTheFormHoldsThem(): void {
		$existing = Question::fromParams(['id' => 5, 'correlationId' => self::q(5), 'formId' => 1, 'order' => 1, 'type' => Constants::ANSWER_TYPE_SHORT]);
		$new = Question::fromParams(['id' => 10, 'correlationId' => self::q(10), 'formId' => 2, 'order' => 1, 'type' => Constants::ANSWER_TYPE_MULTIPLE]);
		$known = Question::fromParams(['id' => 11, 'correlationId' => self::q(5), 'formId' => 2, 'order' => 2, 'type' => Constants::ANSWER_TYPE_MULTIPLE]);
		$copied = $this->setUpCopy([$existing], [$new, $known], [
			Option::fromParams(['id' => 20, 'correlationId' => self::o(20), 'questionId' => 10, 'text' => 'A']),
			Option::fromParams(['id' => 21, 'correlationId' => self::o(21), 'questionId' => 11, 'text' => 'B']),
		]);

		$response = $this->apiController->copyQuestions(1, [10, 11]);

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		[$newCopy, $knownCopy] = $copied['questions'];
		$this->assertSame(self::q(10), $newCopy->getCorrelationId());
		$this->assertSame(self::o(20), $copied['options'][0]->getCorrelationId());
		$this->assertSame(self::q(101), $knownCopy->getCorrelationId());
		$this->assertSame(self::o(201), $copied['options'][1]->getCorrelationId());
		$this->assertSame([2, 3], [$newCopy->getOrder(), $knownCopy->getOrder()]);
		$this->assertSame([1, 1], [$newCopy->getFormId(), $knownCopy->getFormId()]);
		$this->assertSame([100, 101], array_column($response->getData(), 'id'));
	}

	public function testCopyQuestionsRenewsCorrelationIdsWhenTheFormHoldsOneOfAnOption(): void {
		$existing = Question::fromParams(['id' => 5, 'correlationId' => self::q(5), 'formId' => 1, 'order' => 1, 'type' => Constants::ANSWER_TYPE_MULTIPLE]);
		$source = Question::fromParams(['id' => 10, 'correlationId' => self::q(10), 'formId' => 2, 'order' => 1, 'type' => Constants::ANSWER_TYPE_MULTIPLE]);
		$copied = $this->setUpCopy([$existing], [$source], [
			Option::fromParams(['id' => 20, 'correlationId' => self::o(20), 'questionId' => 5, 'text' => 'A']),
			Option::fromParams(['id' => 21, 'correlationId' => self::o(20), 'questionId' => 10, 'text' => 'A']),
			Option::fromParams(['id' => 22, 'correlationId' => self::o(22), 'questionId' => 10, 'text' => 'B']),
		]);

		$this->apiController->copyQuestions(1, [10]);

		$this->assertSame(self::q(100), $copied['questions'][0]->getCorrelationId());
		$this->assertSame([self::o(200), self::o(201)], array_map(static fn (Option $option): ?string => $option->getCorrelationId(), $copied['options']));
	}

	public function testCopyQuestionsPointsJumpsBetweenCopiesAtTheCopies(): void {
		$deleted = Question::fromParams(['id' => 5, 'correlationId' => self::q(11), 'formId' => 1, 'order' => 0, 'type' => Constants::ANSWER_TYPE_SHORT]);
		$choice = Question::fromParams([
			'id' => 10,
			'correlationId' => self::q(10),
			'formId' => 2,
			'order' => 1,
			'type' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
			'extraSettings' => ['goTo' => [
				['option' => self::o(20), 'target' => self::q(11)],
				['option' => self::o(21), 'target' => self::q(12)],
			]],
		]);
		$target = Question::fromParams(['id' => 11, 'correlationId' => self::q(11), 'formId' => 2, 'order' => 2, 'type' => Constants::ANSWER_TYPE_SHORT]);
		$copied = $this->setUpCopy([$deleted], [$choice, $target], [
			Option::fromParams(['id' => 20, 'correlationId' => self::o(20), 'questionId' => 10, 'text' => 'Yes']),
			Option::fromParams(['id' => 21, 'correlationId' => self::o(21), 'questionId' => 10, 'text' => 'No']),
		]);

		$response = $this->apiController->copyQuestions(1, [10, 11]);

		$expected = ['goTo' => [['option' => self::o(20), 'target' => self::q(101)]]];
		$this->assertSame($expected, $copied['questions'][0]->getExtraSettings());
		$this->assertSame([$copied['questions'][0]], $copied['updated']);
		$this->assertSame($expected, $response->getData()[0]['extraSettings']);
		$this->assertSame('removed-jumps=(100)', $response->getHeaders()['X-Forms-Adjusted']);
	}

	public function testCopyQuestionsGivesTheFirstFreeName(): void {
		$long = str_repeat('a', 199);
		$copied = $this->setUpCopy([
			Question::fromParams(['id' => 1, 'correlationId' => self::q(1), 'formId' => 1, 'order' => 1, 'type' => Constants::ANSWER_TYPE_SHORT, 'name' => 'email']),
			Question::fromParams(['id' => 2, 'correlationId' => self::q(2), 'formId' => 1, 'order' => 2, 'type' => Constants::ANSWER_TYPE_SHORT, 'name' => 'email_2']),
			Question::fromParams(['id' => 3, 'correlationId' => self::q(3), 'formId' => 1, 'order' => 0, 'type' => Constants::ANSWER_TYPE_SHORT, 'name' => 'gone']),
			Question::fromParams(['id' => 4, 'correlationId' => self::q(4), 'formId' => 1, 'order' => 3, 'type' => Constants::ANSWER_TYPE_SHORT, 'name' => $long]),
			Question::fromParams(['id' => 5, 'correlationId' => self::q(5), 'formId' => 1, 'order' => 4, 'type' => Constants::ANSWER_TYPE_SHORT, 'name' => 'E-Mail']),
		], [
			Question::fromParams(['id' => 10, 'correlationId' => self::q(10), 'formId' => 2, 'order' => 1, 'type' => Constants::ANSWER_TYPE_SHORT, 'name' => 'email']),
			Question::fromParams(['id' => 11, 'correlationId' => self::q(11), 'formId' => 2, 'order' => 2, 'type' => Constants::ANSWER_TYPE_SHORT, 'name' => 'gone']),
			Question::fromParams(['id' => 12, 'correlationId' => self::q(12), 'formId' => 2, 'order' => 3, 'type' => Constants::ANSWER_TYPE_SHORT, 'name' => $long]),
			Question::fromParams(['id' => 13, 'correlationId' => self::q(13), 'formId' => 2, 'order' => 4, 'type' => Constants::ANSWER_TYPE_SHORT, 'name' => 'phone']),
			Question::fromParams(['id' => 14, 'correlationId' => self::q(14), 'formId' => 2, 'order' => 5, 'type' => Constants::ANSWER_TYPE_SHORT, 'name' => '']),
			Question::fromParams(['id' => 15, 'correlationId' => self::q(15), 'formId' => 2, 'order' => 6, 'type' => Constants::ANSWER_TYPE_SHORT, 'name' => 'E-Mail']),
		]);

		$this->apiController->copyQuestions(1, [10, 11, 12, 13, 13, 14, 14, 15]);

		$this->assertSame(
			['email_3', 'gone_2', str_repeat('a', 198) . '_2', 'phone', 'phone_2', '', '', 'E-Mail_2'],
			array_map(static fn (Question $question): string => $question->getName(), $copied['questions']),
		);
	}

	public function testCopyQuestionsKeepsTheNamesOfOptions(): void {
		$copied = $this->setUpCopy([
			Question::fromParams(['id' => 1, 'correlationId' => self::q(1), 'formId' => 1, 'order' => 1, 'type' => Constants::ANSWER_TYPE_MULTIPLE]),
		], [
			Question::fromParams(['id' => 10, 'correlationId' => self::q(10), 'formId' => 2, 'order' => 1, 'type' => Constants::ANSWER_TYPE_MULTIPLE]),
		], [
			Option::fromParams(['id' => 20, 'correlationId' => self::o(20), 'questionId' => 10, 'text' => 'Red', 'name' => 'red']),
			Option::fromParams(['id' => 21, 'correlationId' => self::o(21), 'questionId' => 10, 'text' => 'Blue']),
		]);

		$response = $this->apiController->copyQuestions(1, [10, 10]);

		$this->assertSame(['red', '', 'red', ''], array_map(static fn (Option $option): string => (string)$option->getName(), $copied['options']));
		$this->assertSame(['red', ''], array_column($response->getData()[1]['options'], 'name'));
	}

	public function testCopyQuestionsChecksMediaAgain(): void {
		$question = Question::fromParams([
			'id' => 10,
			'correlationId' => self::q(10),
			'formId' => 2,
			'order' => 1,
			'type' => Constants::ANSWER_TYPE_MULTIPLE,
			'extraSettings' => ['media' => ['url' => 'javascript:alert(1)', 'type' => 'image']],
		]);
		$withImage = Question::fromParams(['id' => 11, 'correlationId' => self::q(11), 'formId' => 2, 'order' => 2, 'type' => Constants::ANSWER_TYPE_MULTIPLE]);
		$copied = $this->setUpCopy([], [$question, $withImage], [
			Option::fromParams(['id' => 20, 'correlationId' => self::o(20), 'questionId' => 11, 'text' => 'A', 'media' => ['url' => 'https://example.com/s/gone', 'type' => 'image']]),
		]);
		$this->mediaService->method('withCurrentType')->willReturnCallback(fn (array $media): array => [...$media, 'type' => null]);

		$response = $this->apiController->copyQuestions(1, [10, 11]);

		$this->assertSame([], $copied['questions'][0]->getExtraSettings());
		$this->assertSame(['url' => 'https://example.com/s/gone', 'type' => null], $copied['options'][0]->getMedia());
		$this->assertSame('removed-media=(100), media-type=(101)', $response->getHeaders()['X-Forms-Adjusted']);
	}

	public static function dataCopyQuestionsRejectsInvalidIds(): array {
		return [
			'none' => [[]],
			'not a number' => [['a']],
			'not a positive number' => [[0]],
			'not a list' => [['first' => 10]],
			'more than 1000' => [array_fill(0, Constants::MAX_COPIED_QUESTIONS + 1, 10)],
		];
	}

	/**
	 * @dataProvider dataCopyQuestionsRejectsInvalidIds
	 */
	public function testCopyQuestionsRejectsInvalidIds(array $fromIds): void {
		$this->setUpCopy([], []);
		$this->questionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->copyQuestions(1, $fromIds);
	}

	public function testCopyQuestionsRejectsDatetimeQuestions(): void {
		$this->setUpCopy([], [
			Question::fromParams(['id' => 10, 'correlationId' => self::q(10), 'formId' => 2, 'order' => 1, 'type' => Constants::ANSWER_TYPE_SHORT]),
			Question::fromParams(['id' => 11, 'correlationId' => self::q(11), 'formId' => 2, 'order' => 2, 'type' => Constants::ANSWER_TYPE_DATETIME]),
		]);
		$this->questionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Datetime question type no longer supported');
		$this->apiController->copyQuestions(1, [10, 11]);
	}

	public function testCloneQuestionRejectsDatetimeQuestionsOfAnotherForm(): void {
		$this->setUpCopy([], [
			Question::fromParams(['id' => 11, 'correlationId' => self::q(11), 'formId' => 2, 'order' => 1, 'type' => Constants::ANSWER_TYPE_DATETIME]),
		]);
		$this->questionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Datetime question type no longer supported');
		$this->apiController->newQuestion(1, fromId: 11);
	}

	public function testCloneQuestionKeepsDatetimeQuestionsOfTheSameForm(): void {
		$datetime = Question::fromParams(['id' => 11, 'correlationId' => self::q(11), 'formId' => 1, 'order' => 1, 'type' => Constants::ANSWER_TYPE_DATETIME]);
		$result = $this->setUpCopy([$datetime], [$datetime]);

		$this->apiController->newQuestion(1, fromId: 11);

		$this->assertSame([Constants::ANSWER_TYPE_DATETIME], array_map(static fn (Question $question): string => $question->getType(), $result['questions']));
	}

	public function testCopyQuestionsAnswersMissingQuestionsAsForbiddenOnes(): void {
		$this->formsService->method('getFormIfAllowed')->willReturn(Form::fromParams(['id' => 1, 'ownerId' => 'currentUser']));
		$this->formsService->method('isFormArchived')->willReturn(false);
		$this->questionMapper->method('findById')->willThrowException(new DoesNotExistException('Question not found'));

		$this->expectException(NoSuchFormException::class);
		$this->expectExceptionMessage('Could not find question');
		$this->expectExceptionCode(Http::STATUS_NOT_FOUND);
		$this->apiController->copyQuestions(1, [99]);
	}

	public function testCopyQuestionsShapesTheCopiesAsOtherQuestions(): void {
		$this->setUpCopy([], [
			Question::fromParams(['id' => 10, 'correlationId' => self::q(10), 'formId' => 2, 'order' => 1, 'type' => Constants::ANSWER_TYPE_FILE, 'isRequired' => false, 'extraSettings' => ['allowedFileTypes' => ['image', 'application/pdf'], 'allowedFileExtensions' => ['odt']]]),
			Question::fromParams(['id' => 11, 'correlationId' => self::q(11), 'formId' => 2, 'order' => 2, 'type' => Constants::ANSWER_TYPE_MULTIPLE, 'isRequired' => false, 'extraSettings' => ['optionsLimitMin' => 2]]),
		]);

		$copies = $this->apiController->copyQuestions(1, [10, 11])->getData();

		$this->assertSame(['image/*', 'application/pdf', '.odt'], $copies[0]['accept']);
		$this->assertFalse($copies[0]['isRequired']);
		$this->assertSame([], $copies[1]['accept']);
		$this->assertTrue($copies[1]['isRequired']);
	}

	public function testCopyQuestionsWritesTheLockBeforeReadingTheQuestions(): void {
		$result = $this->setUpCopy([], [
			Question::fromParams(['id' => 10, 'correlationId' => self::q(10), 'formId' => 2, 'order' => 1, 'type' => Constants::ANSWER_TYPE_SHORT]),
		]);
		$this->formMapper->expects($this->once())->method('writeLock')->willReturnCallback(function () use ($result): void {
			$result['calls'] = [...$result['calls'], 'write lock'];
		});

		$this->apiController->copyQuestions(1, [10]);

		$this->assertSame(['write lock', 'read questions'], $result['calls']);
	}

	public function testCopyQuestionsInsertsInOneTransaction(): void {
		$result = $this->setUpCopy([], [
			Question::fromParams(['id' => 10, 'correlationId' => self::q(10), 'formId' => 2, 'order' => 1, 'type' => Constants::ANSWER_TYPE_SHORT]),
			Question::fromParams(['id' => 11, 'correlationId' => self::q(11), 'formId' => 2, 'order' => 2, 'type' => Constants::ANSWER_TYPE_SHORT]),
		]);

		$this->apiController->copyQuestions(1, [10, 11]);

		$this->assertSame([true, true], $result['insertedInTransaction']);
	}

	public function testCopyQuestionsChecksEachFormOnce(): void {
		$this->setUpCopy([], [
			Question::fromParams(['id' => 10, 'correlationId' => self::q(10), 'formId' => 2, 'order' => 1, 'type' => Constants::ANSWER_TYPE_SHORT]),
			Question::fromParams(['id' => 11, 'correlationId' => self::q(11), 'formId' => 2, 'order' => 2, 'type' => Constants::ANSWER_TYPE_SHORT]),
			Question::fromParams(['id' => 12, 'correlationId' => self::q(12), 'formId' => 3, 'order' => 1, 'type' => Constants::ANSWER_TYPE_SHORT]),
		]);
		$checked = [];
		$this->formsService->expects($this->exactly(3))->method('getFormIfAllowed')
			->willReturnCallback(function (int $id, string $permission) use (&$checked): Form {
				$checked[] = [$id, $permission];
				return Form::fromParams(['id' => $id, 'ownerId' => 'currentUser']);
			});

		$this->apiController->copyQuestions(1, [10, 11, 12]);

		$this->assertSame([[1, Constants::PERMISSION_EDIT], [2, Constants::PERMISSION_EDIT], [3, Constants::PERMISSION_EDIT]], $checked);
	}

	public function testCopyQuestionsKeepsQuestionsInSections(): void {
		$this->setUpCopy([
			Question::fromParams(['id' => 1, 'correlationId' => self::q(1), 'formId' => 1, 'order' => 1, 'type' => Constants::ANSWER_TYPE_SECTION]),
		], [
			Question::fromParams(['id' => 10, 'correlationId' => self::q(10), 'formId' => 2, 'order' => 1, 'type' => Constants::ANSWER_TYPE_SHORT]),
		]);
		$this->questionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Every question must be in a section');
		$this->apiController->copyQuestions(1, [10], 1);
	}

	public function testCopyQuestionsRejectsArchivedForms(): void {
		$this->formsService->method('getFormIfAllowed')->willReturn(Form::fromParams(['id' => 1, 'ownerId' => 'currentUser']));
		$this->formsService->method('isFormArchived')->willReturn(true);
		$this->questionMapper->expects($this->never())->method('insert');

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('This form is archived and can not be modified');
		$this->apiController->copyQuestions(1, [10]);
	}

	public function testCopyQuestionsKeepsValidMediaWithItsCurrentType(): void {
		$copied = $this->setUpCopy([], [
			Question::fromParams([
				'id' => 10,
				'correlationId' => self::q(10),
				'formId' => 2,
				'order' => 1,
				'type' => Constants::ANSWER_TYPE_SHORT,
				'extraSettings' => ['media' => ['url' => 'https://example.com/s/clip', 'type' => 'image']],
			]),
		]);
		$this->mediaService->method('withCurrentType')->willReturnCallback(fn (array $media): array => [...$media, 'type' => 'video']);

		$response = $this->apiController->copyQuestions(1, [10]);

		$this->assertSame(['media' => ['url' => 'https://example.com/s/clip', 'type' => 'video']], $copied['questions'][0]->getExtraSettings());
		$this->assertSame('media-type=(100)', $response->getHeaders()['X-Forms-Adjusted']);
	}

	public function testCopyQuestionsRemovesTheNextQuestionWhenItIsNotInTheForm(): void {
		$copied = $this->setUpCopy([], [
			Question::fromParams([
				'id' => 10,
				'correlationId' => self::q(10),
				'formId' => 2,
				'order' => 1,
				'type' => Constants::ANSWER_TYPE_SHORT,
				'extraSettings' => ['next' => self::q(11)],
			]),
		]);

		$response = $this->apiController->copyQuestions(1, [10]);

		$this->assertSame([], $copied['questions'][0]->getExtraSettings());
		$this->assertSame('removed-jumps=(100)', $response->getHeaders()['X-Forms-Adjusted']);
	}

	public function testCopyQuestionsRemovesJumpsOfTheFormThatACopiedSectionMakesDisallowed(): void {
		$jumping = Question::fromParams(['id' => 2, 'correlationId' => self::q(2), 'formId' => 1, 'order' => 2, 'type' => Constants::ANSWER_TYPE_SHORT, 'extraSettings' => ['next' => self::q(3)]]);
		$copied = $this->setUpCopy([
			Question::fromParams(['id' => 1, 'correlationId' => self::q(1), 'formId' => 1, 'order' => 1, 'type' => Constants::ANSWER_TYPE_SECTION]),
			$jumping,
			Question::fromParams(['id' => 3, 'correlationId' => self::q(3), 'formId' => 1, 'order' => 3, 'type' => Constants::ANSWER_TYPE_SHORT]),
		], [
			Question::fromParams(['id' => 10, 'correlationId' => self::q(10), 'formId' => 2, 'order' => 1, 'type' => Constants::ANSWER_TYPE_SECTION]),
		]);

		$response = $this->apiController->copyQuestions(1, [10], 3);

		$this->assertSame([], $jumping->getExtraSettings());
		$this->assertContains($jumping, $copied['updated']);
		$this->assertSame('removed-jumps=(2)', $response->getHeaders()['X-Forms-Adjusted']);
	}

	public function testTransferOwnerNotOwner() {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId('otherUser');

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);

		$this->expectNoAuditLog();
		$this->expectException(OCSForbiddenException::class);
		$this->apiController->updateForm(1, ['ownerId' => 'newOwner']);
	}

	public function testTransferNewOwnerNotFound() {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId('currentUser');

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);

		$this->formsService
			->method('canEditForm')
			->with($form)
			->willReturn(true);

		$this->userManager->expects($this->once())
			->method('get')
			->with('newOwner')
			->willReturn(null);

		$this->expectNoAuditLog();
		$this->expectException(OCSBadRequestException::class);
		$this->apiController->updateForm(1, ['ownerId' => 'newOwner']);
	}

	public function testTransferOwner() {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId('currentUser');

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);

		$this->formsService
			->method('canEditForm')
			->with($form)
			->willReturn(true);

		$newOwner = $this->createMock(IUser::class);
		$newOwner->method('getUID')->willReturn('newOwner');
		$this->userManager->expects($this->once())
			->method('get')
			->with('newOwner')
			->willReturn($newOwner);
		$this->formsService->expects($this->once())
			->method('transferOwnership')
			->with($form, $newOwner)
			->willReturnCallback(fn (Form $form) => $form->setOwnerId('newOwner'));

		$this->assertEquals(new DataResponse('newOwner'), $this->apiController->updateForm(1, ['ownerId' => 'newOwner']));
	}

	public function testDeleteFormMovesItToTheTrash(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('formOwner');
		$this->configService->method('getAllowTrash')->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::FORM_ACTION_TRASH, false)
			->willReturn($form);
		$this->formsService->expects($this->once())
			->method('moveFormToTrash')
			->with($form);
		$this->formsService->expects($this->never())
			->method('deleteForm');

		$this->assertEquals(new DataResponse(1), $this->apiController->deleteForm(1));
	}

	public function testDeleteFormWithoutTrash(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('formOwner');
		$this->configService->method('getAllowTrash')->willReturn(false);
		$this->configService->method('getAllowPermanentDelete')->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, 'all', false)
			->willReturn($form);
		$this->formsService->expects($this->never())
			->method('moveFormToTrash');
		$this->formsService->expects($this->once())
			->method('checkFormLock')
			->with($form);
		$this->formsService->expects($this->once())
			->method('deleteForm')
			->with($form);

		$this->assertEquals(new DataResponse(1), $this->apiController->deleteForm(1));
	}

	public function testDeleteFormRefusesWhenTrashWasExpectedButIsOff(): void {
		$form = new Form();
		$form->setId(1);
		$this->configService->method('getAllowTrash')->willReturn(false);
		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->expects($this->never())
			->method('deleteForm');

		$this->assertEquals(
			new DataResponse('The trash is turned off', Http::STATUS_PRECONDITION_FAILED),
			$this->apiController->deleteForm(1, false, true),
		);
	}

	public function testDeleteFormPermanently(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('formOwner');
		$form->setDeletedAt(1000);
		$this->configService->method('getAllowTrash')->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, 'all', true)
			->willReturn($form);
		$this->formsService->expects($this->never())
			->method('moveFormToTrash');
		$this->formsService->expects($this->once())
			->method('deleteForm')
			->with($form);

		$this->assertEquals(new DataResponse(1), $this->apiController->deleteForm(1, true));
	}

	public function testDeleteFormPermanentlyWithoutTheTrash(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('formOwner');
		$this->configService->method('getAllowTrash')->willReturn(true);
		$this->configService->method('getAllowPermanentDelete')->willReturn(true);
		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->expects($this->never())
			->method('moveFormToTrash');
		$this->formsService->expects($this->once())
			->method('deleteForm')
			->with($form);

		$this->assertEquals(new DataResponse(1), $this->apiController->deleteForm(1, true));
	}

	public function testDeleteFormPermanentlyRefusedWhenTurnedOff(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('formOwner');
		$this->configService->method('getAllowTrash')->willReturn(true);
		$this->configService->method('getAllowPermanentDelete')->willReturn(false);
		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->expects($this->never())
			->method('deleteForm');

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->deleteForm(1, true);
	}

	public function testDeleteFormPermanentlyFromTheTrashWhenTurnedOff(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('formOwner');
		$form->setDeletedAt(1000);
		$this->configService->method('getAllowTrash')->willReturn(true);
		$this->configService->method('getAllowPermanentDelete')->willReturn(false);
		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->expects($this->once())
			->method('deleteForm')
			->with($form);

		$this->assertEquals(new DataResponse(1), $this->apiController->deleteForm(1, true));
	}

	public function testDeleteFormPermanentlyLockedByOtherUser(): void {
		$form = new Form();
		$form->setId(1);
		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('checkFormLock')
			->willThrowException(new OCSForbiddenException('Form is currently locked by another user.'));
		$this->formsService->expects($this->never())
			->method('deleteForm');

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->deleteForm(1, true);
	}

	public function testRestoreForm(): void {
		$form = new Form();
		$form->setId(1);
		$form->setDeletedAt(1000);
		$partial = ['id' => 1, 'deletedAt' => null];

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::FORM_ACTION_TRASH, true)
			->willReturn($form);
		$this->formsService->expects($this->once())
			->method('restoreForm')
			->with($form);
		$this->formsService->method('getPartialFormArrays')->with([$form])->willReturn([$partial]);

		$this->assertEquals(new DataResponse($partial), $this->apiController->restoreForm(1));
	}

	public function testRestoreFormNotInTrash(): void {
		$form = new Form();
		$form->setId(1);
		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->expects($this->never())
			->method('restoreForm');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->restoreForm(1);
	}

	public function testRestoreFormNotAllowed(): void {
		$this->formsService->method('getFormIfAllowed')
			->willThrowException(new NoSuchFormException('This form is not owned by the current user', Http::STATUS_FORBIDDEN));
		$this->formsService->expects($this->never())
			->method('restoreForm');

		$this->expectException(NoSuchFormException::class);
		$this->apiController->restoreForm(1);
	}

	public function testGetTrashedForms(): void {
		$form = new Form();
		$form->setId(1);
		$form->setDeletedAt(1000);
		$this->formsService->expects($this->once())->method('getTrashedForms')->willReturn([$form]);
		$this->formsService->method('getPartialFormArrays')->with([$form])->willReturn([['id' => 1, 'deletedAt' => 1000]]);

		$this->assertEquals(new DataResponse([['id' => 1, 'deletedAt' => 1000]]), $this->apiController->getForms('trashed'));
	}

	public function testAddFavorite(): void {
		$form = new Form();
		$form->setId(5);
		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(5, Constants::PERMISSION_SUBMIT)
			->willReturn($form);
		$this->formsService->method('isFormListed')->with($form)->willReturn(true);
		$this->favoriteMapper->expects($this->once())
			->method('add')
			->with('currentUser', 5);

		$this->assertEquals(new DataResponse(5), $this->apiController->addFavorite(5));
	}

	public function testAddFavoriteNotListed(): void {
		$form = new Form();
		$form->setId(5);
		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('isFormListed')->with($form)->willReturn(false);
		$this->favoriteMapper->expects($this->never())
			->method('add');

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->addFavorite(5);
	}

	public function testAddFavoriteWithoutAccess(): void {
		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(5, Constants::PERMISSION_SUBMIT)
			->willThrowException(new NoSuchFormException('User has no permissions to get this form', Http::STATUS_FORBIDDEN));
		$this->favoriteMapper->expects($this->never())
			->method('add');

		$this->expectException(NoSuchFormException::class);
		$this->apiController->addFavorite(5);
	}

	public function testRemoveFavorite(): void {
		$this->favoriteMapper->expects($this->once())
			->method('deleteByUserAndForms')
			->with('currentUser', [5]);

		$this->assertEquals(new DataResponse(5), $this->apiController->removeFavorite(5));
	}

	public function testDeleteFormNotAllowed(): void {
		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, 'all', false)
			->willThrowException(new NoSuchFormException('This form is not owned by the current user', Http::STATUS_FORBIDDEN));
		$this->formMapper->expects($this->never())
			->method('deleteForm');
		$this->expectNoAuditLog();

		$this->expectException(NoSuchFormException::class);
		$this->apiController->deleteForm(1);
	}

	private function createUpdatableForm(): Form {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId('currentUser');
		$form->setState(Constants::FORM_STATE_ACTIVE);
		$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);
		$form->setIsAnonymous(false);
		$form->setSubmitMultiple(false);
		$form->setAllowEditSubmissions(false);
		$form->setExpires(0);
		$form->setOpens(0);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);

		return $form;
	}

	public function testUpdateFormLogsAccessChange(): void {
		$this->createUpdatableForm();
		$this->configService->method('getAllowPermitAll')->willReturn(true);
		$this->formsService->expects($this->never())
			->method('removeFormFavoritesAndLabelsWithoutAccess');

		$this->apiController->updateForm(1, ['access' => ['permitAllUsers' => true, 'showToAllUsers' => false]]);

		$this->assertAuditLogged([
			[Operation::FormAccessUpdated, 'Access to form %s was changed', ['formId' => 1, 'permitAllUsers' => true, 'showToAllUsers' => false]],
		]);
	}

	public function testUpdateFormRemovesFavoritesWhenPermitAllIsSwitchedOff(): void {
		$form = $this->createUpdatableForm();
		$form->setAccess(['permitAllUsers' => true, 'showToAllUsers' => true]);
		$this->formsService->expects($this->once())
			->method('removeFormFavoritesAndLabelsWithoutAccess')
			->with($form);

		$this->apiController->updateForm(1, ['access' => ['permitAllUsers' => false, 'showToAllUsers' => false]]);
	}

	public function testUpdateFormDoesNotLogUnchangedAccess(): void {
		$this->createUpdatableForm();
		$this->formsService->expects($this->never())
			->method('removeFormFavoritesAndLabelsWithoutAccess');

		$this->apiController->updateForm(1, ['access' => ['permitAllUsers' => false, 'showToAllUsers' => false]]);

		$this->assertAuditLogged([]);
	}

	public function testUpdateFormNotAllowedAccessChangeIsNotLogged(): void {
		$this->createUpdatableForm();
		$this->configService->method('getAllowShowToAll')->willReturn(false);
		$this->formMapper->expects($this->never())->method('update');
		$this->expectNoAuditLog();

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->updateForm(1, ['access' => ['permitAllUsers' => true, 'showToAllUsers' => true]]);
	}

	public function testUpdateFormRejectsAllowCommentsIfDisabled(): void {
		$form = $this->createUpdatableForm();
		$form->setAllowComments(false);
		$this->configService->method('getAllowComments')->willReturn(false);
		$this->formMapper->expects($this->never())->method('update');

		try {
			$this->apiController->updateForm(1, ['allowComments' => true]);
			$this->fail('Comments were enabled on a form although the admin disabled comments');
		} catch (OCSForbiddenException) {
		}
		$this->assertFalse($form->getAllowComments());
	}

	public function testUpdateFormDisablesCommentsIfDisabled(): void {
		$form = $this->createUpdatableForm();
		$form->setAllowComments(true);
		$this->configService->method('getAllowComments')->willReturn(false);
		$this->formMapper->expects($this->once())->method('update')->with($form);

		$this->apiController->updateForm(1, ['allowComments' => false]);
		$this->assertFalse($form->getAllowComments());
	}

	public function testUpdateFormEnablesCommentsIfAllowed(): void {
		$form = $this->createUpdatableForm();
		$this->configService->method('getAllowComments')->willReturn(true);
		$this->formMapper->expects($this->once())->method('update')->with($form);

		$this->apiController->updateForm(1, ['allowComments' => true]);
		$this->assertTrue($form->getAllowComments());
	}

	public static function dataUpdateFormUnlocksForm(): array {
		return [
			'owner removes the permanent lock' => ['currentUser', 'currentUser', 0],
			'owner removes the temporary lock of another user' => ['currentUser', 'otherUser', 2000000000],
			'lock holder removes the own temporary lock' => ['owner', 'currentUser', 2000000000],
		];
	}

	/**
	 * @dataProvider dataUpdateFormUnlocksForm
	 */
	public function testUpdateFormUnlocksForm(string $ownerId, string $lockedBy, int $lockedUntil): void {
		$form = $this->createUpdatableForm();
		$form->setOwnerId($ownerId);
		$form->setLockedBy($lockedBy);
		$form->setLockedUntil($lockedUntil);
		$this->formMapper->expects($this->once())->method('update')->with($form);

		$this->assertEquals(new DataResponse(1), $this->apiController->updateForm(1, ['lockedUntil' => null]));
		$this->assertNull($form->getLockedBy());
		$this->assertNull($form->getLockedUntil());
	}

	public function testTeamAdminRemovesThePermanentLockOfAFormerAdmin(): void {
		$this->teamAdmins = ['currentUser'];
		$form = $this->createUpdatableForm();
		$form->setOwnerId('teamOwner');
		$form->setTeamId('team1');
		$form->setLockedBy('formerAdmin');
		$form->setLockedUntil(0);

		$this->apiController->updateForm(1, ['lockedUntil' => null]);

		$this->assertNull($form->getLockedBy());
		$this->assertNull($form->getLockedUntil());
	}

	public function testNobodyUnlocksAFormWhoseFilesAreMoved(): void {
		$form = $this->createUpdatableForm();
		$form->setOwnerId('currentUser');
		$form->lockForMovingFiles();
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->updateForm(1, ['lockedUntil' => null]);
	}

	public static function dataUpdateFormDoesNotUnlockForm(): array {
		return [
			'permanent lock of the owner' => ['owner', 'owner', 0],
			'temporary lock of another user' => ['owner', 'otherUser', 2000000000],
		];
	}

	/**
	 * @dataProvider dataUpdateFormDoesNotUnlockForm
	 */
	public function testUpdateFormDoesNotUnlockForm(string $ownerId, string $lockedBy, int $lockedUntil): void {
		$form = $this->createUpdatableForm();
		$form->setOwnerId($ownerId);
		$form->setLockedBy($lockedBy);
		$form->setLockedUntil($lockedUntil);
		$this->formMapper->expects($this->never())->method('update');

		try {
			$this->apiController->updateForm(1, ['lockedUntil' => null]);
			$this->fail('A user who is neither the owner nor the lock holder removed the lock');
		} catch (OCSForbiddenException) {
		}
		$this->assertSame($lockedBy, $form->getLockedBy());
		$this->assertSame($lockedUntil, $form->getLockedUntil());
	}

	public static function dataUpdateFormAccessChangeNeedsOwner(): array {
		return [
			'permit all users' => [Constants::FORM_ACCESS_NOPUBLICSHARE, ['permitAllUsers' => true, 'showToAllUsers' => false]],
			'show to all users' => [Constants::FORM_ACCESS_NOPUBLICSHARE, ['permitAllUsers' => true, 'showToAllUsers' => true]],
			'stop showing to all users' => [Constants::FORM_ACCESS_SHOWTOALLUSERS, ['permitAllUsers' => true, 'showToAllUsers' => false]],
			'stop permitting all users' => [Constants::FORM_ACCESS_PERMITALLUSERS, ['permitAllUsers' => false, 'showToAllUsers' => false]],
			'remove legacy link' => [Constants::FORM_ACCESS_LEGACYLINK, ['permitAllUsers' => false, 'showToAllUsers' => false]],
		];
	}

	/**
	 * @dataProvider dataUpdateFormAccessChangeNeedsOwner
	 */
	public function testUpdateFormAccessChangeNeedsOwner(int $accessEnum, array $access): void {
		$form = $this->createUpdatableForm();
		$form->setOwnerId('otherUser');
		$form->setAccessEnum($accessEnum);
		$this->configService->method('getAllowPermitAll')->willReturn(true);
		$this->configService->method('getAllowShowToAll')->willReturn(true);
		$this->formMapper->expects($this->never())->method('update');
		$this->expectNoAuditLog();

		try {
			$this->apiController->updateForm(1, ['access' => $access]);
			$this->fail('A user who is not the owner changed the access of the form');
		} catch (OCSForbiddenException) {
		}
		$this->assertSame($accessEnum, $form->getAccessEnum());
	}

	public static function dataUpdateFormUnchangedAccessByEditor(): array {
		return [
			'not shared' => [Constants::FORM_ACCESS_NOPUBLICSHARE, ['permitAllUsers' => false, 'showToAllUsers' => false]],
			'show without permit' => [Constants::FORM_ACCESS_NOPUBLICSHARE, ['permitAllUsers' => false, 'showToAllUsers' => true]],
			'shown to all users' => [Constants::FORM_ACCESS_SHOWTOALLUSERS, ['permitAllUsers' => true, 'showToAllUsers' => true]],
		];
	}

	/**
	 * @dataProvider dataUpdateFormUnchangedAccessByEditor
	 */
	public function testUpdateFormUnchangedAccessByEditor(int $accessEnum, array $access): void {
		$form = $this->createUpdatableForm();
		$form->setOwnerId('otherUser');
		$form->setAccessEnum($accessEnum);
		$this->configService->method('getAllowPermitAll')->willReturn(true);
		$this->configService->method('getAllowShowToAll')->willReturn(true);
		$this->formMapper->expects($this->once())->method('update')->with($form);

		$this->assertEquals(new DataResponse(1), $this->apiController->updateForm(1, ['access' => $access, 'title' => 'New title']));
		$this->assertSame($accessEnum, $form->getAccessEnum());
		$this->assertSame('New title', $form->getTitle());
	}

	public function testUpdateFormLogsStateChange(): void {
		$this->createUpdatableForm();
		$this->formsService->method('isFormArchived')->willReturn(false);

		$this->apiController->updateForm(1, ['state' => Constants::FORM_STATE_ARCHIVED]);

		$this->assertAuditLogged([
			[Operation::FormStateChanged, 'State of form %s was changed to %s', ['formId' => 1, 'state' => 'archived', 'previousState' => 'active']],
		]);
	}

	public function testUpdateFormLogsOnlyNamesOfChangedResponseSettings(): void {
		$this->createUpdatableForm();

		$this->apiController->updateForm(1, [
			'title' => 'New title',
			'isAnonymous' => true,
			'expires' => 0,
			'maxSubmissions' => 5,
		]);

		$this->assertAuditLogged([
			[Operation::FormSettingsUpdated, 'Response settings of form %s were changed', ['formId' => 1, 'changedKeys' => ['isAnonymous', 'maxSubmissions']]],
		]);
	}

	public static function dataUpdateFormRejectsInvalidOpeningDate(): array {
		return [
			'negative' => [0, 0, ['opens' => -1]],
			'not a number' => [0, 0, ['opens' => 'tomorrow']],
			'null' => [0, 0, ['opens' => null]],
			'negative expiration' => [0, 0, ['expires' => -5]],
			'expiration in milliseconds' => [0, 0, ['expires' => 1798761600000]],
			'expiration not a number' => [0, 0, ['expires' => 'tomorrow']],
			'after expiration' => [0, 1700000000, ['opens' => 1700003600]],
			'equal to expiration' => [0, 0, ['opens' => 1700000000, 'expires' => 1700000000]],
			'expiration before opening' => [1700003600, 0, ['expires' => 1700000000]],
		];
	}

	/**
	 * @dataProvider dataUpdateFormRejectsInvalidOpeningDate
	 */
	public function testUpdateFormRejectsInvalidOpeningDate(int $opens, int $expires, array $keyValuePairs): void {
		$form = $this->createUpdatableForm();
		$form->setOpens($opens);
		$form->setExpires($expires);

		$this->formMapper->expects($this->never())->method('update');
		$this->expectNoAuditLog();

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->updateForm(1, $keyValuePairs);
	}

	public static function dataUpdateFormRejectsInvalidMaxSubmissions(): array {
		return ['zero' => [0], 'negative' => [-5], 'too large' => [2147483648], 'text' => ['many'], 'fraction' => [1.5]];
	}

	/**
	 * @dataProvider dataUpdateFormRejectsInvalidMaxSubmissions
	 */
	public function testUpdateFormRejectsInvalidMaxSubmissions(mixed $maxSubmissions): void {
		$this->createUpdatableForm();
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->updateForm(1, ['maxSubmissions' => $maxSubmissions]);
	}

	public function testUpdateFormKeepsStoredValuesOverTheLimits(): void {
		$form = $this->createUpdatableForm();
		$form->setMaxSubmissions(0);
		$form->setDescription(str_repeat('a', 8193));
		$this->formMapper->expects($this->once())->method('update');

		$this->apiController->updateForm(1, ['title' => 'New', 'maxSubmissions' => 0, 'description' => str_repeat('a', 8193)]);
	}

	public function testUpdateFormChecksTheTextsBeforeWritingTheFile(): void {
		$this->createUpdatableForm();
		$this->formsService->method('getPermissions')->willReturn([Constants::PERMISSION_EDIT, Constants::PERMISSION_RESULTS]);
		$this->submissionService->expects($this->never())->method('writeFileToCloud');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->updateForm(1, ['path' => '/', 'fileFormat' => 'csv', 'description' => str_repeat('a', 8193)]);
	}

	public static function dataUpdateFormAcceptsValidOpeningDate(): array {
		return [
			'without expiration' => [0, 0, ['opens' => 1700000000], 1700000000, 0],
			'before expiration' => [0, 1700003600, ['opens' => 1700000000], 1700000000, 1700003600],
			'both at once' => [0, 0, ['opens' => 1700000000, 'expires' => 1700003600], 1700000000, 1700003600],
			'removing expiration' => [1700003600, 1700007200, ['expires' => 0], 1700003600, 0],
			'removing opening date' => [1700003600, 1700007200, ['opens' => 0], 0, 1700007200],
			'numeric strings' => [0, 0, ['opens' => '1700000000', 'expires' => '1700003600'], 1700000000, 1700003600],
		];
	}

	/**
	 * @dataProvider dataUpdateFormAcceptsValidOpeningDate
	 */
	public function testUpdateFormAcceptsValidOpeningDate(int $opens, int $expires, array $keyValuePairs, int $expectedOpens, int $expectedExpires): void {
		$form = $this->createUpdatableForm();
		$form->setOpens($opens);
		$form->setExpires($expires);

		$this->formMapper->expects($this->once())
			->method('update')
			->with($form);

		$this->assertEquals(new DataResponse(1), $this->apiController->updateForm(1, $keyValuePairs));
		$this->assertSame($expectedOpens, $form->getOpens());
		$this->assertSame($expectedExpires, $form->getExpires());
	}

	public function testUpdateFormLogsOpeningDateChange(): void {
		$this->createUpdatableForm();

		$this->apiController->updateForm(1, ['opens' => 1700000000]);

		$this->assertAuditLogged([
			[Operation::FormSettingsUpdated, 'Response settings of form %s were changed', ['formId' => 1, 'changedKeys' => ['opens']]],
		]);
	}

	public static function dataGetQuestionsBeforeOpening(): array {
		return [
			'questions' => ['getQuestions', [1]],
			'single question' => ['getQuestion', [1, 2]],
		];
	}

	/**
	 * @dataProvider dataGetQuestionsBeforeOpening
	 */
	public function testGetQuestionsBeforeOpening(string $method, array $arguments): void {
		$form = new Form();
		$form->setId(1);
		$this->formMapper->method('findById')
			->with(1)
			->willReturn($form);
		$this->formsService->method('hasUserAccess')
			->with($form)
			->willReturn(true);
		$this->formsService->method('canSeeQuestions')
			->with($form)
			->willReturn(false);
		$this->formsService->expects($this->never())->method('getQuestions');
		$this->formsService->expects($this->never())->method('getQuestion');

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('This form is not yet open');
		$this->apiController->$method(...$arguments);
	}

	public function testGetQuestionsAfterOpening(): void {
		$form = new Form();
		$form->setId(1);
		$this->formMapper->method('findById')
			->with(1)
			->willReturn($form);
		$this->formsService->method('hasUserAccess')
			->with($form)
			->willReturn(true);
		$this->formsService->method('canSeeQuestions')
			->with($form)
			->willReturn(true);
		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with(1)
			->willReturn([['id' => 2, 'extraSettings' => ['a' => 'b']]]);
		$this->formsService->method('canEditForm')
			->with($form)
			->willReturn(false);
		$this->formsService->expects($this->once())
			->method('withMediaShownToUser')
			->with([['id' => 2, 'extraSettings' => ['a' => 'b']]], false);

		$this->assertEquals(
			new DataResponse([['id' => 2, 'extraSettings' => ['a' => 'b']]]),
			$this->apiController->getQuestions(1),
		);
	}

	public static function dataGetQuestionsMarksEditableMediaForEditors(): array {
		return [
			'editor' => [true],
			'respondent' => [false],
		];
	}

	/**
	 * @dataProvider dataGetQuestionsMarksEditableMediaForEditors
	 */
	public function testGetQuestionsMarksEditableMediaForEditors(bool $canEdit): void {
		$form = new Form();
		$form->setId(1);
		$this->formMapper->method('findById')->with(1)->willReturn($form);
		$this->formsService->method('hasUserAccess')->with($form)->willReturn(true);
		$this->formsService->method('canSeeQuestions')->with($form)->willReturn(true);
		$this->formsService->method('canEditForm')->with($form)->willReturn($canEdit);
		$question = ['id' => 2, 'formId' => 1, 'extraSettings' => ['media' => ['url' => 'https://example.com']], 'options' => [['id' => 3, 'media' => ['url' => 'https://example.com']]]];
		$this->formsService->method('getQuestions')->with(1)->willReturn([$question]);
		$this->formsService->method('getQuestion')->with(2)->willReturn($question);
		$this->mediaService->expects($canEdit ? $this->exactly(2) : $this->never())->method('withEditableShares')->with([$question]);

		$this->apiController->getQuestions(1);
		$this->apiController->getQuestion(1, 2);
	}

	public static function dataGetFormMarksAnEditableHeaderImageForEditors(): array {
		return [
			'editor' => [[Constants::PERMISSION_EDIT, Constants::PERMISSION_SUBMIT], true],
			'respondent' => [[Constants::PERMISSION_SUBMIT], false],
		];
	}

	/**
	 * @dataProvider dataGetFormMarksAnEditableHeaderImageForEditors
	 */
	public function testGetFormMarksAnEditableHeaderImageForEditors(array $permissions, bool $marked): void {
		$form = new Form();
		$form->setId(1);
		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_SUBMIT)->willReturn($form);
		$this->formsService->method('getForm')->with($form)->willReturn([
			'id' => 1,
			'permissions' => $permissions,
			'headerImage' => ['url' => 'https://cloud.example.com/s/Ab12Cd34', 'alt' => null],
			'questions' => [],
			'shares' => [],
		]);
		$this->mediaService->expects($marked ? $this->once() : $this->never())
			->method('withEditableHeaderImage')
			->willReturnCallback(fn (?array $headerImage): ?array => [...$headerImage, 'editable' => true]);

		$data = $this->apiController->getForm(1)->getData();

		$this->assertSame($marked, array_key_exists('editable', $data['headerImage']));
	}

	/**
	 * @dataProvider dataGetQuestionsMarksEditableMediaForEditors
	 */
	public function testGetFormMarksEditableMediaForEditors(bool $canEdit): void {
		$form = new Form();
		$form->setId(1);
		$question = ['id' => 2, 'formId' => 1, 'extraSettings' => [], 'options' => [['id' => 3, 'media' => ['url' => 'https://example.com']]]];
		$formData = [
			'id' => 1,
			'permissions' => $canEdit ? [Constants::PERMISSION_EDIT, Constants::PERMISSION_SUBMIT] : [Constants::PERMISSION_SUBMIT],
			'headerImage' => null,
			'questions' => [$question],
			'shares' => [],
		];
		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_SUBMIT)->willReturn($form);
		$this->formsService->method('getForm')->with($form)->willReturn($formData);
		$this->mediaService->expects($canEdit ? $this->once() : $this->never())->method('withEditableShares')->with([$question]);

		$this->assertEquals(new DataResponse($formData), $this->apiController->getForm(1));
	}

	public function testGetFormListsInvalidReadOnlyAnswersOfShares(): void {
		$form = new Form();
		$form->setId(1);
		$questions = [['id' => 2], ['id' => 3]];
		$this->formsService->method('getFormIfAllowed')->with(1, Constants::PERMISSION_SUBMIT)->willReturn($form);
		$this->formsService->method('getForm')->with($form)->willReturn([
			'id' => 1,
			'permissions' => [Constants::PERMISSION_SUBMIT],
			'headerImage' => null,
			'questions' => $questions,
			'shares' => [
				['id' => 4, 'readOnlyAnswers' => null],
				['id' => 5, 'readOnlyAnswers' => [2 => ['gone'], 3 => ['fixed'], 9 => ['of a deleted question']]],
				['id' => 6, 'readOnlyAnswers' => [9 => ['of a deleted question']]],
			],
		]);
		$this->submissionService->expects($this->once())
			->method('getInvalidReadOnlyAnswers')
			->with($questions, [2 => ['gone'], 3 => ['fixed']], 1)
			->willReturn([2]);

		$shares = $this->apiController->getForm(1)->getData()['shares'];

		$this->assertArrayNotHasKey('invalidReadOnlyAnswers', $shares[0]);
		$this->assertSame([2], $shares[1]['invalidReadOnlyAnswers']);
		$this->assertSame([2 => ['gone'], 3 => ['fixed']], $shares[1]['readOnlyAnswers']);
		$this->assertNull($shares[2]['readOnlyAnswers']);
	}

	public function testGetQuestionShowsOnlyTheOptionMediaOfTheUser(): void {
		$form = new Form();
		$form->setId(1);
		$this->formMapper->method('findById')
			->with(1)
			->willReturn($form);
		$this->formsService->method('hasUserAccess')
			->with($form)
			->willReturn(true);
		$this->formsService->method('canSeeQuestions')
			->with($form)
			->willReturn(true);
		$question = ['id' => 2, 'formId' => 1, 'extraSettings' => ['a' => 'b'], 'options' => []];
		$this->formsService->method('getQuestion')
			->with(2)
			->willReturn($question);
		$this->formsService->method('canEditForm')
			->with($form)
			->willReturn(true);
		$this->formsService->expects($this->once())
			->method('withMediaShownToUser')
			->with([$question], true);

		$this->assertEquals(new DataResponse($question), $this->apiController->getQuestion(1, 2));
	}

	public function testGetDeletedQuestion(): void {
		$form = new Form();
		$form->setId(1);
		$this->formMapper->method('findById')
			->with(1)
			->willReturn($form);
		$this->formsService->method('hasUserAccess')
			->with($form)
			->willReturn(true);
		$this->formsService->method('canSeeQuestions')
			->with($form)
			->willReturn(true);
		$this->formsService->method('getQuestion')
			->with(2)
			->willReturn(null);

		$this->expectException(OCSNotFoundException::class);
		$this->apiController->getQuestion(1, 2);
	}

	public function testUpdateFormLogsLinkedResultsFile(): void {
		$form = $this->createUpdatableForm();
		$this->formsService->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EDIT, Constants::PERMISSION_RESULTS]);
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$this->submissionService->expects($this->once())
			->method('writeFileToCloud')
			->with($form, '/Results', 'csv', null, false)
			->willReturn($file);

		$this->apiController->updateForm(1, ['path' => '/Results', 'fileFormat' => 'csv']);

		$this->assertAuditLogged([
			[Operation::ResultsFileLinked, 'Results of form %s were linked to file %s', ['formId' => 1, 'fileId' => 42, 'fileFormat' => 'csv']],
		]);
	}

	public function testUpdateFormLinksResultsFileWithTechnicalKeys(): void {
		$form = $this->createUpdatableForm();
		$this->formsService->method('getPermissions')
			->willReturn([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EDIT, Constants::PERMISSION_RESULTS]);
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$this->submissionService->expects($this->once())
			->method('writeFileToCloud')
			->with($form, '/Results', 'csv', null, true)
			->willReturn($file);
		$this->jobList->expects($this->never())->method('add');

		$this->apiController->updateForm(1, ['path' => '/Results', 'fileFormat' => 'csv', 'fileTechnicalKeys' => true]);

		$this->assertTrue($form->getFileTechnicalKeys());
	}

	public static function dataUpdateFormChangesTechnicalKeysOfLinkedFile(): array {
		return [
			'changed' => [false, true, 1],
			'unchanged' => [true, true, 0],
		];
	}

	/**
	 * @dataProvider dataUpdateFormChangesTechnicalKeysOfLinkedFile
	 */
	public function testUpdateFormChangesTechnicalKeysOfLinkedFile(bool $before, bool $after, int $syncs): void {
		$form = $this->createUpdatableForm();
		$form->setFileId(42);
		$form->setFileFormat('csv');
		$form->setFileTechnicalKeys($before);
		$this->jobList->expects($this->exactly($syncs))
			->method('add')
			->with(SyncSubmissionsWithLinkedFileJob::class, ['form_id' => 1]);

		$this->apiController->updateForm(1, ['fileTechnicalKeys' => $after]);

		$this->assertSame($after, $form->getFileTechnicalKeys());
	}

	public function testUpdateFormRejectsTechnicalKeysThatAreNoBoolean(): void {
		$this->createUpdatableForm();

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('fileTechnicalKeys must be a boolean');
		$this->apiController->updateForm(1, ['fileTechnicalKeys' => 'yes']);
	}

	public function testUpdateFormRejectsLinkingResultsFileWithoutResultsPermission(): void {
		$form = $this->createUpdatableForm();
		$form->setOwnerId('someoneElse');
		$this->formsService->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EDIT]);

		$this->submissionService->expects($this->never())
			->method('writeFileToCloud');
		$this->formMapper->expects($this->never())
			->method('update');
		$this->expectNoAuditLog();

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->updateForm(1, ['path' => '/', 'fileFormat' => 'csv']);
	}

	public function testUpdateFormDoesNotLogUnlinkedResultsFile(): void {
		$form = $this->createUpdatableForm();
		$form->setFileId(42);
		$form->setFileFormat('csv');

		$this->apiController->updateForm(1, ['fileId' => null, 'fileFormat' => null]);

		$this->assertNull($form->getFileId());
		$this->assertAuditLogged([]);
	}

	public function testGetSubmission_invalidForm() {
		$exception = $this->createMock(NoSuchFormException::class);
		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willThrowException($exception);
		$this->expectException(NoSuchFormException::class);
		$this->apiController->getSubmission(1, 42);
	}

	public function testGetSubmission_noPermissions() {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willThrowException(new NoSuchFormException('The current user has no permission to get the results for this form'));

		$this->expectException(NoSuchFormException::class);
		$this->apiController->getSubmission(1, 42);
	}

	public function testGetSubmission_notFound() {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willReturn($form);

		$this->submissionService->expects($this->once()) // Changed from submissionMapper
			->method('getSubmission')
			->with(42)
			->willReturn(null); // Service returns null when submission not found

		$this->expectException(OCSNotFoundException::class);
		$this->expectExceptionMessage('Submission doesn\'t exist');
		$this->apiController->getSubmission(1, 42);
	}

	public function testGetSubmission_success() {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		// Data that submissionService->getSubmission() is expected to return
		$submissionDataFromService = [
			'id' => 42,
			'formId' => 1,
			'userId' => 'jdoe',
			// Add any other fields that SubmissionService::getSubmission would return, e.g., timestamp
			'timestamp' => 1234567890
		];

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willReturn($form);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_RESULTS]);

		$this->submissionService->expects($this->once()) // Changed from submissionMapper
			->method('getSubmission')
			->with(42)
			->willReturn($submissionDataFromService); // Service returns an array

		$this->userManager->expects($this->once())
			->method('getDisplayName')
			->with('jdoe')
			->willReturn('jdoe');

		$expectedSubmissionInResponse = $submissionDataFromService;
		$expectedSubmissionInResponse['userDisplayName'] = 'jdoe';
		$this->assertEquals(new DataResponse($expectedSubmissionInResponse), $this->apiController->getSubmission(1, 42));
	}

	public function testGetSubmission_mismatchedFormId() {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		// Data that submissionService->getSubmission() is expected to return
		$submissionDataFromService = [
			'id' => 42,
			'formId' => 2, // Mismatched formId
			'userId' => 'jdoe',
			'timestamp' => 1234567890
		];

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willReturn($form);

		$this->submissionService->expects($this->once()) // Changed from submissionMapper
			->method('getSubmission')
			->with(42)
			->willReturn($submissionDataFromService); // Service returns an array

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Submission doesn\'t belong to given form');
		$this->apiController->getSubmission(1, 42);
	}

	public function testGetSubmission_anonymousUser() {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		// Data that submissionService->getSubmission() is expected to return
		$submissionDataFromService = [
			'id' => 42,
			'formId' => 1,
			'userId' => 'anon-user-123',
			'timestamp' => 1234567890
		];

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willReturn($form);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_RESULTS]);

		$this->submissionService->expects($this->once()) // Changed from submissionMapper
			->method('getSubmission')
			->with(42)
			->willReturn($submissionDataFromService); // Service returns an array

		$this->l10n->expects($this->once())
			->method('t')
			->with('Anonymous response')
			->willReturn('Anonymous response');

		$expectedSubmissionInResponse = $submissionDataFromService;
		$expectedSubmissionInResponse['userDisplayName'] = 'Anonymous response';
		$this->assertEquals(new DataResponse($expectedSubmissionInResponse), $this->apiController->getSubmission(1, 42));
	}

	public function testGetSubmission_userNotFound() {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('currentUser');

		// Data that submissionService->getSubmission() is expected to return
		$submissionDataFromService = [
			'id' => 42,
			'formId' => 1,
			'userId' => 'nonExistentUser',
			'timestamp' => 1234567890
		];

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_RESULTS)
			->willReturn($form);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_RESULTS]);

		$this->submissionService->expects($this->once()) // Changed from submissionMapper
			->method('getSubmission')
			->with(42)
			->willReturn($submissionDataFromService); // Service returns an array

		$this->userManager->expects($this->once())
			->method('getDisplayName')
			->with('nonExistentUser')
			->willReturn(null);

		$expectedSubmissionInResponse = $submissionDataFromService;
		$expectedSubmissionInResponse['userDisplayName'] = 'nonExistentUser'; // Fallback to userId
		$this->assertEquals(new DataResponse($expectedSubmissionInResponse), $this->apiController->getSubmission(1, 42));
	}

	public function testUpdateSubmission_success() {
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];
		$userId = 'currentUser';

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('formOwner');
		$form->setAllowEditSubmissions(true);
		$form->setFileId(100);

		$submission = new Submission();
		$submission->setId($submissionId);
		$submission->setFormId($formId);
		$submission->setUserId($userId);

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		// Mock canDeleteResults to return true (form owner can edit)
		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([]);

		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with($formId)
			->willReturn([['id' => 'q1', 'type' => Constants::ANSWER_TYPE_SHORT, 'options' => []]]);

		$this->submissionService->expects($this->once())
			->method('validateSubmission')
			->with($this->anything(), $answers, $this->callback(static fn (Form $form): bool => $form->getOwnerId() === 'formOwner'))
			->willReturnArgument(1); // Removed ->willReturn(true)

		$this->submissionMapper->expects($this->once())
			->method('findById')
			->with($submissionId)
			->willReturn($submission);

		$this->submissionMapper->expects($this->once())
			->method('update')
			->with($submission);

		$this->answerMapper->expects($this->once())
			->method('deleteBySubmission')
			->with($submissionId);

		$this->answerMapper->expects($this->once())
			->method('insert');

		$this->formsService->expects($this->once())
			->method('notifyNewSubmission')
			->with($form, $submission);

		$this->jobList->expects($this->once())
			->method('add')
			->with(SyncSubmissionsWithLinkedFileJob::class, ['form_id' => $formId]);

		$response = $this->apiController->updateSubmission($formId, $submissionId, $answers);
		$this->assertEquals(new DataResponse($submissionId), $response);
		$this->assertAuditLogged([
			[Operation::SubmissionUpdated, 'Submission %s of form %s by "%s" was updated', ['submissionId' => 42, 'formId' => 1, 'submissionUserId' => 'currentUser']],
		]);
	}

	public function testUpdateSubmission_removesAnswersToSkippedQuestions() {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('formOwner');
		$form->setAllowEditSubmissions(true);

		$submission = new Submission();
		$submission->setId(42);
		$submission->setFormId(1);
		$submission->setUserId('currentUser');

		$this->formsService->method('loadFormForSubmission')->willReturn($form);
		$this->formsService->method('canDeleteResults')->willReturn(true);
		$this->formsService->method('getPermissions')->willReturn([]);
		$this->formsService->method('getQuestions')->willReturn([
			['id' => 1, 'type' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE, 'text' => 'q1', 'options' => [['id' => 10, 'text' => 'Done']], 'extraSettings' => ['goTo' => [['option' => self::o(10), 'target' => self::q(3)]]]],
			['id' => 2, 'type' => Constants::ANSWER_TYPE_SHORT, 'text' => 'q2', 'options' => [], 'extraSettings' => []],
			['id' => 3, 'type' => Constants::ANSWER_TYPE_SHORT, 'text' => 'q3', 'options' => [], 'extraSettings' => []],
		]);
		$this->submissionService->expects($this->once())
			->method('validateSubmission')
			->with($this->anything(), ['1' => ['10'], '2' => ['skipped'], '3' => ['text']], $this->callback(static fn (Form $form): bool => $form->getOwnerId() === 'formOwner'))
			->willReturn(['1' => ['10'], '3' => ['text']]);
		$this->submissionMapper->method('findById')->willReturn($submission);

		$this->answerMapper->expects($this->once())
			->method('deleteBySubmission')
			->with(42);
		$inserted = [];
		$this->answerMapper->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(function ($answer) use (&$inserted) {
				$inserted[] = $answer->getQuestionId();
				return $answer;
			});

		$this->apiController->updateSubmission(1, 42, ['1' => ['10'], '2' => ['skipped'], '3' => ['text']]);
		$this->assertSame([1, 3], $inserted);
	}

	public function testUpdateSubmission_datePollSlotOverLimitRestoresPreviousAnswers() {
		$formId = 1;
		$submissionId = 42;
		$answers = [7 => ['10' => 'yes']];

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('formOwner');
		$form->setAllowEditSubmissions(true);

		$submission = new Submission();
		$submission->setId($submissionId);
		$submission->setFormId($formId);
		$submission->setUserId('currentUser');
		$submission->setTimestamp(123);

		$previousAnswer = new Answer();
		$previousAnswer->setSubmissionId($submissionId);
		$previousAnswer->setQuestionId(7);
		$previousAnswer->setText('{"10":"no"}');

		$questions = [[
			'id' => 7,
			'type' => Constants::ANSWER_TYPE_DATEPOLL,
			'text' => 'When',
			'extraSettings' => ['yesLimitPerSlot' => 1],
			'options' => [['id' => 10, 'text' => '1800000000']],
		]];

		$this->formsService->method('loadFormForSubmission')->willReturn($form);
		$this->formsService->method('canDeleteResults')->willReturn(true);
		$this->formsService->method('getPermissions')->willReturn([]);
		$this->formsService->method('getQuestions')->willReturn($questions);
		$this->submissionMapper->method('findById')->with($submissionId)->willReturn($submission);
		$this->submissionService->method('validateSubmission')->willReturnArgument(1);

		$this->answerMapper->expects($this->once())
			->method('findBySubmission')
			->with($submissionId)
			->willReturn([$previousAnswer]);

		$timestamps = [];
		$this->submissionMapper->expects($this->exactly(2))
			->method('update')
			->with($this->callback(function (Submission $updated) use (&$timestamps) {
				$timestamps[] = $updated->getTimestamp();
				return true;
			}));

		$this->answerMapper->expects($this->exactly(2))
			->method('deleteBySubmission')
			->with($submissionId);

		$inserted = [];
		$this->answerMapper->expects($this->exactly(2))
			->method('insert')
			->with($this->callback(function (Answer $answer) use (&$inserted) {
				$inserted[] = $answer->getText();
				return true;
			}));

		$this->submissionService->expects($this->once())
			->method('enforceDatePollSlotLimit')
			->with($questions, $submissionId)
			->willThrowException(new \InvalidArgumentException('Option "1800000000" already has 1 yes.'));

		$this->submissionMapper->expects($this->never())->method('deleteById');
		$this->formsService->expects($this->never())->method('notifyNewSubmission');
		$this->expectNoAuditLog();

		try {
			$this->apiController->updateSubmission($formId, $submissionId, $answers);
			$this->fail('Expected OCSBadRequestException');
		} catch (OCSBadRequestException $e) {
			$this->assertSame('Option "1800000000" already has 1 yes.', $e->getMessage());
		}

		$this->assertSame(['{"10":"yes"}', '{"10":"no"}'], $inserted);
		$this->assertSame(123, end($timestamps));
	}

	public function testUpdateSubmission_failedAnswerInsertRestoresPreviousAnswers(): void {
		$formId = 1;
		$submissionId = 42;

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('formOwner');
		$form->setAllowEditSubmissions(true);

		$submission = new Submission();
		$submission->setId($submissionId);
		$submission->setFormId($formId);
		$submission->setUserId('currentUser');
		$submission->setTimestamp(123);

		$previousAnswer = new Answer();
		$previousAnswer->setSubmissionId($submissionId);
		$previousAnswer->setQuestionId(7);
		$previousAnswer->setText('Jane');

		$this->formsService->method('loadFormForSubmission')->willReturn($form);
		$this->formsService->method('canDeleteResults')->willReturn(true);
		$this->formsService->method('getPermissions')->willReturn([]);
		$this->formsService->method('getQuestions')->willReturn([['id' => 7, 'type' => Constants::ANSWER_TYPE_SHORT, 'text' => 'Name', 'options' => []]]);
		$this->submissionMapper->method('findById')->with($submissionId)->willReturn($submission);
		$this->submissionService->method('validateSubmission')->willReturnArgument(1);
		$this->answerMapper->method('findBySubmission')->with($submissionId)->willReturn([$previousAnswer]);

		$timestamps = [];
		$this->submissionMapper->expects($this->exactly(2))
			->method('update')
			->with($this->callback(function (Submission $updated) use (&$timestamps) {
				$timestamps[] = $updated->getTimestamp();
				return true;
			}));
		$this->answerMapper->expects($this->exactly(2))
			->method('deleteBySubmission')
			->with($submissionId);

		$exception = new \RuntimeException('Insert failed');
		$inserted = [];
		$this->answerMapper->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(function (Answer $answer) use (&$inserted, $exception) {
				if ($answer->getText() === 'John') {
					throw $exception;
				}
				$inserted[] = $answer->getText();
				return $answer;
			});

		$this->formsService->expects($this->never())->method('notifyNewSubmission');
		$this->expectNoAuditLog();

		try {
			$this->apiController->updateSubmission($formId, $submissionId, [7 => ['John']]);
			$this->fail('Expected the insert exception');
		} catch (\RuntimeException $e) {
			$this->assertSame($exception, $e);
		}

		$this->assertSame(['Jane'], $inserted);
		$this->assertSame(123, end($timestamps));
	}

	public function testUpdateSubmission_noPermission() {
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('otherUser');
		$form->setAllowEditSubmissions(false);

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		// Mock canDeleteResults to return false (user lacks permission)
		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(false);

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('You\'re not allowed to edit this submission');
		$this->apiController->updateSubmission($formId, $submissionId, $answers);
	}

	public function testUpdateSubmission_invalidAnswers() {
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['invalid_answer_format']];

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('formOwner');
		$form->setAllowEditSubmissions(true);

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		// Mock canDeleteResults to return true (pass permission check)
		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with($formId)
			->willReturn([['id' => 'q1', 'type' => Constants::ANSWER_TYPE_SHORT, 'options' => []]]);

		$submission = new Submission();
		$submission->setId($submissionId);
		$submission->setFormId($formId);
		$submission->setUserId('currentUser');

		$this->submissionMapper->expects($this->once())
			->method('findById')
			->with($submissionId)
			->willReturn($submission);

		$this->submissionService->expects($this->once())
			->method('validateSubmission')
			->willThrowException(new \InvalidArgumentException('Invalid answers'));

		$this->submissionMapper->expects($this->never())
			->method('update');

		$this->expectNoAuditLog();
		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Invalid answers');
		$this->apiController->updateSubmission($formId, $submissionId, $answers);
	}

	public function testUpdateSubmission_submissionNotFound() {
		$formId = 1;
		$submissionId = 42; // This submission ID won't be found
		$answers = ['q1' => ['answer1']];

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('formOwner');
		$form->setAllowEditSubmissions(true);

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		// Mock canDeleteResults to return true (pass permission check)
		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(true);

		$this->submissionService->expects($this->never())
			->method('validateSubmission');

		$this->submissionMapper->expects($this->once())
			->method('findById')
			->with($submissionId)
			->willThrowException(new DoesNotExistException('Submission not found'));

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Submission doesn\'t exist');
		$this->apiController->updateSubmission($formId, $submissionId, $answers);
	}

	public function testUpdateSubmission_mismatchedFormId() {
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('formOwner');
		$form->setAllowEditSubmissions(true);

		$submission = new Submission();
		$submission->setId($submissionId);
		$submission->setFormId(2); // Belongs to a different form
		$submission->setUserId('currentUser');

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		// Mock canDeleteResults to return true (pass permission check)
		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(true);

		$this->submissionService->expects($this->never())
			->method('validateSubmission');

		$this->submissionMapper->expects($this->once())
			->method('findById')
			->with($submissionId)
			->willReturn($submission);

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Submission doesn\'t belong to given form');
		$this->apiController->updateSubmission($formId, $submissionId, $answers);
	}

	public function testUpdateSubmission_canEditOthers_withDeletePermission() {
		// Test that users with RESULTS_DELETE permission can edit any submission
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('formOwner');
		$form->setAllowEditSubmissions(true);

		$submission = new Submission();
		$submission->setId($submissionId);
		$submission->setFormId($formId);
		$submission->setUserId('anotherUser'); // Submission belongs to another user

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		// Current user has RESULTS_DELETE permission (e.g., via share or ownership)
		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_RESULTS_DELETE]);

		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with($formId)
			->willReturn([['id' => 'q1', 'type' => Constants::ANSWER_TYPE_SHORT, 'options' => []]]);

		$this->submissionService->expects($this->once())
			->method('validateSubmission')
			->with($this->anything(), $answers, $this->callback(static fn (Form $form): bool => $form->getOwnerId() === 'formOwner'))
			->willReturnArgument(1);

		$this->submissionMapper->expects($this->once())
			->method('findById')
			->with($submissionId)
			->willReturn($submission);

		$this->submissionMapper->expects($this->once())
			->method('update')
			->with($submission);

		$this->answerMapper->expects($this->once())
			->method('deleteBySubmission')
			->with($submissionId);

		$this->answerMapper->expects($this->once())
			->method('insert');

		$this->formsService->expects($this->once())
			->method('notifyNewSubmission')
			->with($form, $submission);

		// Should succeed - user has RESULTS_DELETE permission
		$response = $this->apiController->updateSubmission($formId, $submissionId, $answers);
		$this->assertEquals(new DataResponse($submissionId), $response);
	}

	public function testUpdateSubmission_loadForm_notFound() {
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willThrowException(new NoSuchFormException('Could not find form'));

		$this->expectException(NoSuchFormException::class);
		$this->expectExceptionMessage('Could not find form');
		$this->apiController->updateSubmission($formId, $submissionId, $answers);
	}

	public function testUpdateSubmission_loadForm_noAccess_noShare() {
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];

		$form = new Form();
		$form->setId($formId);

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willThrowException(new NoSuchFormException('Not allowed to access this form'));

		$this->expectException(NoSuchFormException::class);
		$this->expectExceptionMessage('Not allowed to access this form');
		$this->apiController->updateSubmission($formId, $submissionId, $answers);
	}

	public function testUpdateSubmission_loadForm_formExpired() {
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];

		$form = new Form();
		$form->setId($formId);

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willThrowException(new OCSForbiddenException('This form is no longer taking answers'));

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('This form is no longer taking answers');
		$this->apiController->updateSubmission($formId, $submissionId, $answers);
	}

	public function testUpdateSubmission_resultsPermissionOnlyDenied() {
		// Test that user with RESULTS permission only (no RESULTS_DELETE) cannot edit others' submissions
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('otherUser');
		$form->setAllowEditSubmissions(true);

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		// Mock canDeleteResults to return false (no RESULTS_DELETE share)
		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(false);

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('You\'re not allowed to edit this submission');
		$this->apiController->updateSubmission($formId, $submissionId, $answers);
	}

	public function testUpdateSubmission_submitPermissionOnlyDenied() {
		// Test that user with SUBMIT permission only cannot edit submissions
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('otherUser');
		$form->setAllowEditSubmissions(false);

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		// Mock canDeleteResults to return false (only SUBMIT permission)
		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(false);

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('You\'re not allowed to edit this submission');
		$this->apiController->updateSubmission($formId, $submissionId, $answers);
	}

	public function testUpdateSubmission_ownSubmissionWithAllowEditSubmissions() {
		// Test backward compatibility: user can edit own submission when allowEditSubmissions=true
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];
		$userId = 'currentUser';

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('otherUser');
		$form->setAllowEditSubmissions(true);

		$submission = new Submission();
		$submission->setId($submissionId);
		$submission->setFormId($formId);
		$submission->setUserId($userId);

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		// canDeleteResults returns true because user has submitted and allowEditSubmissions=true
		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([]);

		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with($formId)
			->willReturn([['id' => 'q1', 'type' => Constants::ANSWER_TYPE_SHORT, 'options' => []]]);

		$this->submissionService->expects($this->once())
			->method('validateSubmission')
			->with($this->anything(), $answers, $this->callback(static fn (Form $form): bool => $form->getOwnerId() === 'otherUser'))
			->willReturnArgument(1);

		$this->submissionMapper->expects($this->once())
			->method('findById')
			->with($submissionId)
			->willReturn($submission);

		$this->submissionMapper->expects($this->once())
			->method('update')
			->with($submission);

		$this->answerMapper->expects($this->once())
			->method('deleteBySubmission')
			->with($submissionId);

		$this->answerMapper->expects($this->once())
			->method('insert');

		$this->formsService->expects($this->once())
			->method('notifyNewSubmission')
			->with($form, $submission);

		// Form is not linked to a file, so no sync job should be queued
		$this->jobList->expects($this->never())
			->method('add');

		// Should succeed - user is owner and allowEditSubmissions=true
		$response = $this->apiController->updateSubmission($formId, $submissionId, $answers);
		$this->assertEquals(new DataResponse($submissionId), $response);
	}

	public function testUpdateSubmission_ownSubmissionWithoutAllowEditSubmissions() {
		// Test that user cannot edit own submission if form disallows editing
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];
		$userId = 'currentUser';

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('otherUser');
		$form->setAllowEditSubmissions(false);

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		// Mock canDeleteResults to return false (allowEditSubmissions=false, no RESULTS_DELETE)
		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(false);

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('You\'re not allowed to edit this submission');
		$this->apiController->updateSubmission($formId, $submissionId, $answers);
	}

	public function testUpdateSubmission_otherUsersSubmissionDeniedWhenAllowEditSubmissions() {
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('formOwner');
		$form->setAllowEditSubmissions(true);

		$submission = new Submission();
		$submission->setId($submissionId);
		$submission->setFormId($formId);
		$submission->setUserId('anotherUser');

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_SUBMIT]);

		$this->submissionService->expects($this->never())
			->method('validateSubmission');

		$this->submissionMapper->expects($this->once())
			->method('findById')
			->with($submissionId)
			->willReturn($submission);

		$this->submissionMapper->expects($this->never())
			->method('update');

		$this->answerMapper->expects($this->never())
			->method('deleteBySubmission');

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('You can only update your own submission!');
		$this->apiController->updateSubmission($formId, $submissionId, $answers);
	}

	public function testUpdateSubmission_otherSubmissionWithoutPermission() {
		// Test that user without RESULTS_DELETE cannot edit others' submissions even if allowEditSubmissions=true
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('otherUser');
		$form->setAllowEditSubmissions(true);

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		// Mock canDeleteResults to return false (not owner, no RESULTS_DELETE share)
		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(false);

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('You\'re not allowed to edit this submission');
		$this->apiController->updateSubmission($formId, $submissionId, $answers);
	}

	public function testUpdateSubmission_archivedFormDenied() {
		// Test that cannot edit submission on archived form (regardless of permission)
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('currentUser');
		$form->setAllowEditSubmissions(true);

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		// Mock canDeleteResults to return false (form is archived)
		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(false);

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('You\'re not allowed to edit this submission');
		$this->apiController->updateSubmission($formId, $submissionId, $answers);
	}

	public function testUpdateSubmission_anonymousUserDenied() {
		// Test that unauthenticated user cannot edit submissions (even on public forms)
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('someUser');
		$form->setAllowEditSubmissions(true);

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		// Mock canDeleteResults to return false (no permissions)
		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(false);

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('You\'re not allowed to edit this submission');
		$this->apiController->updateSubmission($formId, $submissionId, $answers);
	}

	public function testUpdateSubmission_formOwnerCanEditOthers() {
		// Test that form owner can edit any submission
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('currentUser'); // Current user is form owner
		$form->setAllowEditSubmissions(false); // Editing is not allowed for regular users

		$submission = new Submission();
		$submission->setId($submissionId);
		$submission->setFormId($formId);
		$submission->setUserId('otherUser'); // But submission is from another user

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		// Mock canDeleteResults to return true (form owner)
		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_RESULTS_DELETE]);

		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with($formId)
			->willReturn([['id' => 'q1', 'type' => Constants::ANSWER_TYPE_SHORT, 'options' => []]]);

		$this->submissionService->expects($this->once())
			->method('validateSubmission')
			->with($this->anything(), $answers, $this->callback(static fn (Form $form): bool => $form->getOwnerId() === 'currentUser'))
			->willReturnArgument(1);

		$this->submissionMapper->expects($this->once())
			->method('findById')
			->with($submissionId)
			->willReturn($submission);

		$this->submissionMapper->expects($this->once())
			->method('update')
			->with($submission);

		$this->answerMapper->expects($this->once())
			->method('deleteBySubmission')
			->with($submissionId);

		$this->answerMapper->expects($this->once())
			->method('insert');

		$this->formsService->expects($this->once())
			->method('notifyNewSubmission')
			->with($form, $submission);

		// Should succeed - user is form owner
		$response = $this->apiController->updateSubmission($formId, $submissionId, $answers);
		$this->assertEquals(new DataResponse($submissionId), $response);
	}

	public function testUpdateSubmission_resultsDeleteShareCanEditOthers() {
		// Test that user with RESULTS_DELETE share permission can edit any submission
		$formId = 1;
		$submissionId = 42;
		$answers = ['q1' => ['answer1']];

		$form = new Form();
		$form->setId($formId);
		$form->setOwnerId('formOwner');
		$form->setAllowEditSubmissions(false); // Editing not allowed for regular users

		$submission = new Submission();
		$submission->setId($submissionId);
		$submission->setFormId($formId);
		$submission->setUserId('submissionUser'); // Different from current user

		$this->formsService->expects($this->once())
			->method('loadFormForSubmission')
			->with(1)
			->willReturn($form);

		// Mock canDeleteResults to return true (shared user with RESULTS_DELETE)
		$this->formsService->expects($this->once())
			->method('canDeleteResults')
			->with($form)
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getPermissions')
			->with($form)
			->willReturn([Constants::PERMISSION_RESULTS_DELETE]);

		$this->formsService->expects($this->once())
			->method('getQuestions')
			->with($formId)
			->willReturn([['id' => 'q1', 'type' => Constants::ANSWER_TYPE_SHORT, 'options' => []]]);

		$this->submissionService->expects($this->once())
			->method('validateSubmission')
			->with($this->anything(), $answers, $this->callback(static fn (Form $form): bool => $form->getOwnerId() === 'formOwner'))
			->willReturnArgument(1);

		$this->submissionMapper->expects($this->once())
			->method('findById')
			->with($submissionId)
			->willReturn($submission);

		$this->submissionMapper->expects($this->once())
			->method('update')
			->with($submission);

		$this->answerMapper->expects($this->once())
			->method('deleteBySubmission')
			->with($submissionId);

		$this->answerMapper->expects($this->once())
			->method('insert');

		$this->formsService->expects($this->once())
			->method('notifyNewSubmission')
			->with($form, $submission);

		// Should succeed - user has RESULTS_DELETE via share
		$response = $this->apiController->updateSubmission($formId, $submissionId, $answers);
		$this->assertEquals(new DataResponse($submissionId), $response);
	}

	private function createSharedForm(int $state = Constants::FORM_STATE_ACTIVE): Form {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId('otherUser');
		$form->setState($state);
		$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);
		$form->setExpires(0);

		$this->formsService
			->method('getFormIfAllowed')
			->with(1, Constants::PERMISSION_EDIT)
			->willReturn($form);
		$this->formsService
			->method('isFormArchived')
			->willReturn($state === Constants::FORM_STATE_ARCHIVED);

		return $form;
	}

	public static function dataStateChangeByEditor(): array {
		return [
			'archive, numeric string' => [Constants::FORM_STATE_ACTIVE, '2'],
			'reopen archived form' => [Constants::FORM_STATE_ARCHIVED, Constants::FORM_STATE_ACTIVE],
			'reopen archived form, numeric string' => [Constants::FORM_STATE_ARCHIVED, '1'],
			'reopen archived form, bool' => [Constants::FORM_STATE_ARCHIVED, true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataStateChangeByEditor')]
	public function testUpdateFormStateChangeNeedsOwner(int $currentState, mixed $state): void {
		$form = $this->createSharedForm($currentState);
		$this->formMapper->expects($this->never())->method('update');

		try {
			$this->apiController->updateForm(1, ['state' => $state]);
			$this->fail('State change by a non-owner was accepted');
		} catch (OCSForbiddenException|OCSBadRequestException) {
		}
		$this->assertSame($currentState, $form->getState());
	}

	public function testUpdateFormArchivedFormIsReadOnly(): void {
		$form = $this->createUpdatableForm();
		$form->setState(Constants::FORM_STATE_ARCHIVED);
		$this->formsService->method('isFormArchived')->willReturn(true);
		$this->formMapper->expects($this->never())->method('update');

		try {
			$this->apiController->updateForm(1, ['title' => 'Changed']);
			$this->fail('Archived form was changed');
		} catch (OCSForbiddenException|OCSBadRequestException) {
		}
	}

	public function testUploadFilesOnlyForFileQuestions(): void {
		$form = new Form();
		$form->setId(1);
		$form->setHash('hash');
		$form->setOwnerId('currentUser');
		$question = Question::fromParams(['formId' => 1, 'type' => Constants::ANSWER_TYPE_SHORT, 'order' => 1]);

		$this->formsService->method('loadFormForSubmission')->willReturn($form);
		$this->formsService->method('canSubmit')->willReturn(true);
		$this->questionMapper->method('findById')->with(10)->willReturn($question);
		$this->request->method('getUploadedFile')->with('files')->willReturn([
			'size' => [100],
			'tmp_name' => [tempnam('/tmp', 'test')],
			'name' => ['file.txt'],
			'error' => [0],
		]);
		\OCA\Forms\Controller\is_uploaded_file(true);
		$this->storage->expects($this->never())->method('getUserFolder');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->uploadFiles(1, 10, '');
	}

	public function testExportForm(): void {
		$form = new Form();
		$this->formsService->expects($this->once())->method('getFormIfAllowed')->with(7, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->formFileService->expects($this->once())->method('export')->with($form, 'currentUser', true, false, true)->willReturn('{}');
		$this->formFileService->method('getFileName')->with($form)->willReturn('Survey.form.json');

		$response = $this->apiController->exportForm(7, confirmationMail: true, labels: true);

		$this->assertSame('{}', $response->render());
		$this->assertSame('attachment; filename=Survey.form.json', $response->getHeaders()['Content-Disposition']);
	}

	public function testExportFormNeedsEditPermission(): void {
		$this->formsService->method('getFormIfAllowed')->willThrowException(new NoSuchFormException('', Http::STATUS_FORBIDDEN));
		$this->formFileService->expects($this->never())->method('export');

		$this->expectException(NoSuchFormException::class);
		$this->apiController->exportForm(7);
	}

	public function testImportForm(): void {
		$form = new Form();
		$this->configService->method('canCreateForms')->willReturn(true);
		$this->formFileService->expects($this->once())->method('import')->with('{}', 'currentUser', false, true, false)
			->willReturn(['form' => $form, 'labels' => [3], 'droppedKeys' => ['form.theme'], 'skippedLabels' => []]);
		$this->formsService->method('getForm')->with($form)->willReturn(['id' => 7]);

		$response = $this->apiController->importForm('{}', datesAndAccess: true);

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame(['form' => ['id' => 7], 'labels' => [3], 'droppedKeys' => ['form.theme'], 'skippedLabels' => []], $response->getData());
	}

	public function testImportFormRefusesInvalidFile(): void {
		$this->configService->method('canCreateForms')->willReturn(true);
		$this->formFileService->method('import')->willThrowException(new InvalidFormFileException('This is not a form file.'));

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('This is not a form file.');
		$this->apiController->importForm('x');
	}

	public function testImportFormNeedsPermissionToCreateForms(): void {
		$this->configService->method('canCreateForms')->willReturn(false);
		$this->formFileService->expects($this->never())->method('import');

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->importForm('{}');
	}

	public function testGetTemplates(): void {
		$templates = [['id' => 4, 'name' => 'pets', 'title' => 'Pets', 'color' => null, 'headerImage' => null, 'parts' => ['labels']]];
		$this->templateService->method('getTemplates')->with('currentUser', 3)->willReturn($templates);

		$this->assertSame($templates, $this->apiController->getTemplates(3)->getData());
	}

	public function testNewFormFromTemplate(): void {
		$form = new Form();
		$this->configService->method('canCreateForms')->willReturn(true);
		$this->templateService->method('getContent')->with('currentUser', 4)->willReturn('{}');
		$this->formFileService->expects($this->once())->method('import')->with('{}', 'currentUser', false, true, false)
			->willReturn(['form' => $form, 'labels' => [], 'droppedKeys' => [], 'skippedLabels' => []]);
		$this->formsService->method('getForm')->with($form)->willReturn(['id' => 7]);

		$response = $this->apiController->newFormFromTemplate(4, datesAndAccess: true);

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame(['form' => ['id' => 7], 'labels' => [], 'droppedKeys' => [], 'skippedLabels' => []], $response->getData());
	}

	public function testNewFormFromUnknownTemplate(): void {
		$this->configService->method('canCreateForms')->willReturn(true);
		$this->templateService->method('getContent')->willThrowException(new NotFoundException());
		$this->formFileService->expects($this->never())->method('import');

		$this->expectException(OCSNotFoundException::class);
		$this->apiController->newFormFromTemplate(4);
	}

	public function testNewFormFromInvalidTemplate(): void {
		$this->configService->method('canCreateForms')->willReturn(true);
		$this->formFileService->method('import')->willThrowException(new InvalidFormFileException('This is not a form file.'));

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->newFormFromTemplate(4);
	}

	public function testNewFormFromTemplateNeedsPermissionToCreateForms(): void {
		$this->configService->method('canCreateForms')->willReturn(false);
		$this->templateService->expects($this->never())->method('getContent');

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->newFormFromTemplate(4);
	}

	public function testSaveFormAsTemplate(): void {
		$form = new Form();
		$this->formsService->expects($this->once())->method('getFormIfAllowed')->with(7, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->templateService->expects($this->once())->method('saveTemplate')->with($form, 'currentUser', false, false, true)->willReturn('Templates/Pets.form.json');

		$response = $this->apiController->saveFormAsTemplate(7, labels: true);

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame(['path' => 'Templates/Pets.form.json'], $response->getData());
	}

	public function testSaveFormAsTemplateNeedsEditPermission(): void {
		$this->formsService->method('getFormIfAllowed')->willThrowException(new NoSuchFormException('', Http::STATUS_FORBIDDEN));
		$this->templateService->expects($this->never())->method('saveTemplate');

		$this->expectException(NoSuchFormException::class);
		$this->apiController->saveFormAsTemplate(7);
	}

	public function testSaveFormAsTemplateWithoutStorage(): void {
		$this->templateService->method('saveTemplate')->willThrowException(new NotPermittedException());

		$this->expectException(OCSForbiddenException::class);
		$this->apiController->saveFormAsTemplate(7);
	}
}
