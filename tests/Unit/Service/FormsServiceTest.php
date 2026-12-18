<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

/**
 * mock microtime() function used in services
 * @param float|false|null $expected the value that should be returned when called
 */
function microtime(bool|float $asFloat = false) {
	static $value;
	if ($asFloat === -1) {
		$value = null;
	} elseif (is_numeric($asFloat)) {
		$value = $asFloat;
	}
	// Return real time if no mocked value is set
	if (is_null($value)) {
		return \microtime($asFloat);
	}
	return $value;
}

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Circles\Model\Circle;
use OCA\Forms\Activity\ActivityManager;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Option;
use OCA\Forms\Db\OptionMapper;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Db\Share;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Db\Submission;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Exception\NoSuchFormException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\ConfirmationEmailService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Tests\Unit\UserFolderMockTrait;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Config\ICachedMountFileInfo;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Security\ISecureRandom;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class FormsServiceTest extends TestCase {
	use UserFolderMockTrait;

	private FormsService $formsService;
	private ActivityManager|MockObject $activityManager;
	private FormMapper|MockObject $formMapper;
	private OptionMapper|MockObject $optionMapper;
	private QuestionMapper|MockObject $questionMapper;
	private ShareMapper|MockObject $shareMapper;
	private SubmissionMapper|MockObject $submissionMapper;
	private ConfigService|MockObject $configService;
	private IGroupManager|MockObject $groupManager;
	private IUserManager|MockObject $userManager;
	private ISecureRandom|MockObject $secureRandom;
	private CirclesService|MockObject $circlesService;
	private FilePathHelper|MockObject $filePathHelper;
	private IRootFolder|MockObject $rootFolder;
	private IUserMountCache|MockObject $userMountCache;
	private IFilenameValidator|MockObject $filenameValidator;
	private IL10N|MockObject $l10n;
	private LoggerInterface|MockObject $logger;

	/** @var ConfirmationEmailService|MockObject */
	private $confirmationEmailService;

	public function setUp(): void {
		parent::setUp();
		$this->activityManager = $this->createMock(ActivityManager::class);
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->optionMapper = $this->createMock(OptionMapper::class);
		$this->questionMapper = $this->createMock(QuestionMapper::class);
		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->submissionMapper = $this->createMock(SubmissionMapper::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->confirmationEmailService = $this->createMock(ConfirmationEmailService::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->secureRandom = $this->createMock(ISecureRandom::class);
		$this->circlesService = $this->createMock(CirclesService::class);
		$userSession = $this->createMock(IUserSession::class);

		$user = $this->createMock(IUser::class);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('currentUser');
		$userSession->expects($this->once())
			->method('getUser')
			->willReturn($user);

		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->userMountCache = $this->createMock(IUserMountCache::class);
		$this->filenameValidator = $this->createMock(IFilenameValidator::class);
		$this->filenameValidator->method('sanitizeFilename')
			->willReturnCallback(static fn (string $fileName, string $replacement): string => str_replace(['/', '\\', "\n"], $replacement, trim($fileName)));
		$this->filePathHelper = new FilePathHelper($this->rootFolder, $this->filenameValidator);

		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->expects($this->any())
			->method('t')
			->willReturnArgument(0);

		$this->formsService = new FormsService(
			$userSession,
			$this->activityManager,
			$this->formMapper,
			$this->optionMapper,
			$this->questionMapper,
			$this->shareMapper,
			$this->submissionMapper,
			$this->configService,
			$this->groupManager,
			$this->userManager,
			$this->secureRandom,
			$this->circlesService,
			$this->filePathHelper,
			$this->rootFolder,
			$this->l10n,
			$this->logger,
			\OCP\Server::get(IEventDispatcher::class),
			$this->confirmationEmailService,
			$this->userMountCache,
		);
	}

	private function createFormsServiceWithEventDispatcher(IEventDispatcher $eventDispatcher): FormsService {
		return $this->getMockBuilder(FormsService::class)
			->onlyMethods(['getShares'])
			->setConstructorArgs([
				$this->createMock(IUserSession::class),
				$this->activityManager,
				$this->formMapper,
				$this->optionMapper,
				$this->questionMapper,
				$this->shareMapper,
				$this->submissionMapper,
				$this->configService,
				$this->groupManager,
				$this->userManager,
				$this->secureRandom,
				$this->circlesService,
				$this->filePathHelper,
				$this->rootFolder,
				$this->l10n,
				$this->logger,
				$eventDispatcher,
				$this->confirmationEmailService,
				$this->userMountCache,
			])
			->getMock();
	}

	public function testGenerateFormHash() {
		$this->secureRandom->expects($this->once())
			->method('generate')
			->with(16, ISecureRandom::CHAR_HUMAN_READABLE)
			->willReturn('testHash');

		$this->assertEquals('testHash', $this->formsService->generateFormHash());
	}

	public static function dataGetForm() {
		return [
			// Just the full form without submissions
			'one-full-form' => [[
				'id' => 42,
				'state' => 0,
				'hash' => 'abcdefg',
				'title' => 'Form 1',
				'description' => 'Description Text',
				'ownerId' => 'currentUser',
				'created' => 123456789,
				'access' => [
					'permitAllUsers' => false,
					'showToAllUsers' => false,
				],
				'expires' => 0,
				'opens' => 0,
				'isAnonymous' => false,
				'submitMultiple' => true,
				'showExpiration' => false,
				'lastUpdated' => 123456789,
				'canSubmit' => true,
				'submissionCount' => 123,
				'questions' => [
					[
						'id' => 1,
						'formId' => 42,
						'order' => 1,
						'type' => 'dropdown',
						'isRequired' => false,
						'extraSettings' => ['shuffleOptions' => true],
						'text' => 'Question 1',
						'description' => 'This is our first question.',
						'name' => '',
						'options' => [
							[
								'id' => 1,
								'questionId' => 1,
								'text' => 'Option 1',
								'order' => null,
								'optionType' => null,
							],
							[
								'id' => 2,
								'questionId' => 1,
								'text' => 'Option 2',
								'order' => null,
								'optionType' => null,
							]
						],
						'accept' => [],
					],
					[
						'id' => 2,
						'formId' => 42,
						'order' => 2,
						'type' => 'short',
						'isRequired' => true,
						'extraSettings' => [],
						'text' => 'Question 2',
						'description' => '',
						'name' => 'city',
						'options' => [],
						'accept' => [],
					]
				],
				'shares' => [
					[
						'id' => 1,
						'formId' => 42,
						'shareType' => 0,
						'shareWith' => 'someUser',
						'permissions' => [Constants::PERMISSION_SUBMIT],
						'displayName' => 'Some User'
					]
				],
				'submissionMessage' => null,
				'fileId' => null,
				'fileFormat' => null,
				'permissions' => Constants::PERMISSION_ALL,
				'allowEditSubmissions' => false,
				'lockedBy' => null,
				'lockedUntil' => null,
				'maxSubmissions' => null,
				'isMaxSubmissionsReached' => false,
				'confirmationEmailEnabled' => false,
				'confirmationEmailSubject' => null,
				'confirmationEmailBody' => null,
				'confirmationEmailQuestionId' => null,
				'allowComments' => false,
			]]
		];
	}

	#[DataProvider('dataGetForm')]
	public function testGetForm(array $expected) {
		// The form
		$form = new Form();
		$form->setId(42);
		$form->setState(0); // default => 0 means active
		$form->setHash('abcdefg');
		$form->setTitle('Form 1');
		$form->setDescription('Description Text');
		$form->setOwnerId('currentUser');
		$form->setCreated(123456789);
		$form->setAccess([
			'permitAllUsers' => false,
			'showToAllUsers' => false,
		]);
		$form->setExpires(0);
		$form->setOpens(0);
		$form->setIsAnonymous(false);
		$form->setSubmitMultiple(true);
		$form->setShowExpiration(false);
		$form->setLastUpdated(123456789);

		// User & Group Formatting
		$user = $this->createMock(IUser::class);
		$user->expects($this->once())
			->method('getDisplayName')
			->willReturn('Some User');
		$this->userManager->expects($this->once())
			->method('get')
			->with('someUser')
			->willReturn($user);

		// Questions
		$question1 = new Question();
		$question1->setId(1);
		$question1->setFormId(42);
		$question1->setOrder(1);
		$question1->setType('dropdown');
		$question1->setIsRequired(false);
		$question1->setExtraSettings([
			'shuffleOptions' => true
		]);
		$question1->setText('Question 1');
		$question1->setDescription('This is our first question.');
		$question2 = new Question();
		$question2->setId(2);
		$question2->setFormId(42);
		$question2->setOrder(2);
		$question2->setType('short');
		$question2->setIsRequired(true);
		$question2->setText('Question 2');
		$question2->setDescription('');
		$question2->setName('city');
		$question2->setExtraSettings([]);
		$this->questionMapper->expects($this->once())
			->method('findByForm')
			->with(42)
			->willReturn([$question1, $question2]);

		// Options
		$option1 = new Option();
		$option1->setId(1);
		$option1->setQuestionId(1);
		$option1->setText('Option 1');
		$option2 = new Option();
		$option2->setId(2);
		$option2->setQuestionId(1);
		$option2->setText('Option 2');
		$this->optionMapper->expects($this->any())
			->method('findByQuestions')
			->with([1, 2])
			->willReturn([$option1, $option2]);

		$share = new Share();
		$share->setId(1);
		$share->setFormId(42);
		$share->setShareType(0);
		$share->setShareWith('someUser');
		$share->setPermissions([Constants::PERMISSION_SUBMIT]);

		$this->shareMapper->expects($this->any())
			->method('findByForm')
			->with(42)
			->willReturn([$share]);

		$this->submissionMapper->expects($this->once())
			->method('countSubmissions')
			->with(42)
			->willReturn(123);

		// Run the test
		$this->assertEquals($expected, $this->formsService->getForm($form));
	}

	public static function dataGetPartialForm() {
		return [
			'onePartialOwnedForm' => [[
				'id' => 42,
				'state' => 0,
				'hash' => 'abcdefg',
				'title' => 'Form 1',
				'expires' => 0,
				'opens' => 0,
				'lastUpdated' => 123456789,
				'permissions' => Constants::PERMISSION_ALL,
				'submissionCount' => 123,
				'partial' => true,
				'lockedBy' => null,
				'lockedUntil' => null,
			]]
		];
	}
	/**
	 * @dataProvider dataGetPartialForm
	 *
	 * @param array $expected
	 */
	public function testGetPartialForm(array $expected) {
		$form = new Form();
		$form->setState(0);
		$form->setId(42);
		$form->setHash('abcdefg');
		$form->setTitle('Form 1');
		$form->setOwnerId('currentUser');
		$form->setExpires(0);
		$form->setOpens(0);
		$form->setLastUpdated(123456789);

		$this->submissionMapper->expects($this->once())
			->method('countSubmissions')
			->with(42)
			->willReturn(123);

		// Run the test
		$this->assertEquals($expected, $this->formsService->getPartialFormArray($form));
	}

	public static function dataGetPartialFormShared() {
		return [
			'onePartialOwnedForm' => [[
				'id' => 42,
				'hash' => 'abcdefg',
				'title' => 'Form 1',
				'expires' => 0,
				'opens' => 0,
				'lastUpdated' => 123456789,
				'permissions' => ['results', 'submit'],
				'submissionCount' => 123,
				'state' => 0,
				'partial' => true,
				'lockedBy' => null,
				'lockedUntil' => null,
			]]
		];
	}
	/**
	 * Make sure shared users with results permission also receive the submission count
	 *
	 * @param array $expected
	 */
	#[DataProvider('dataGetPartialFormShared')]
	public function testGetPartialFormShared(array $expected) {
		$form = new Form();
		$form->setId(42);
		$form->setState(0);
		$form->setHash('abcdefg');
		$form->setTitle('Form 1');
		$form->setOwnerId('otherUser');
		$form->setExpires(0);
		$form->setOpens(0);
		$form->setLastUpdated(123456789);

		$share = new Share();
		$share->setFormId(42);
		$share->setPermissions([Constants::PERMISSION_RESULTS, Constants::PERMISSION_SUBMIT]);
		$share->setShareType(IShare::TYPE_USER);
		$share->setShareWith('currentUser');

		$this->shareMapper->expects($this->any())
			->method('findByForm')
			->with(42)
			->willReturn([$share]);

		$this->submissionMapper->expects($this->once())
			->method('countSubmissions')
			->with(42)
			->willReturn(123);

		// Run the test
		$this->assertEquals($expected, $this->formsService->getPartialFormArray($form));
	}

	public static function dataGetPublicForm() {
		return [
			// Bare form without questions, checking removed access & ownerId
			'one-full-form' => [[
				'id' => 42,
				'state' => 0,
				'hash' => 'abcdefg',
				'title' => 'Form 1',
				'description' => 'Description Text',
				'created' => 123456789,
				'expires' => 0,
				'opens' => 0,
				'lastUpdated' => 123456789,
				'isAnonymous' => false,
				'submitMultiple' => true,
				'showExpiration' => false,
				'canSubmit' => true,
				'questions' => [],
				'permissions' => [
					'submit'
				],
				'submissionMessage' => null,
				'allowEditSubmissions' => false,
				'maxSubmissions' => null,
				'isMaxSubmissionsReached' => false,
				'confirmationEmailEnabled' => false,
				'allowComments' => false,
			]]
		];
	}

	#[DataProvider('dataGetPublicForm')]
	public function testGetPublicForm(array $expected) {
		// The form
		$form = new Form();
		$form->setId(42);
		$form->setState(0);
		$form->setHash('abcdefg');
		$form->setTitle('Form 1');
		$form->setDescription('Description Text');
		$form->setOwnerId('someUser');
		$form->setCreated(123456789);
		$form->setAccess([
			'permitAllUsers' => false,
			'showToAllUsers' => false,
		]);
		$form->setExpires(0);
		$form->setOpens(0);
		$form->setLastUpdated(123456789);
		$form->setIsAnonymous(false);
		$form->setSubmitMultiple(true);
		$form->setShowExpiration(false);
		$form->setLockedBy('someUser');
		$form->setLockedUntil(123456789);
		$form->setConfirmationEmailSubject('Subject');
		$form->setConfirmationEmailBody('Body');
		$form->setConfirmationEmailQuestionId(7);

		$this->userManager->expects($this->never())->method('get');

		// No Questions here
		$this->questionMapper->expects($this->once())
			->method('findByForm')
			->with(42)
			->willReturn([]);

		// Share exists, but should not be shown in the end.
		$share = new Share();
		$share->setId(1);
		$share->setFormId(42);
		$share->setShareType(0);
		$share->setShareWith('currentUser');

		$this->configService->method('getAllowPublicLink')->willReturn(true);
		$this->shareMapper->expects($this->exactly(2))
			->method('findByForm')
			->with(42)
			->willReturn([$share]);

		// Run the test
		$this->assertEquals($expected, $this->formsService->getPublicForm($form));
	}

	public static function dataGetPermissions() {
		return [
			'ownerHasAllPermissions' => [
				'ownerId' => 'currentUser',
				'access' => [
					'permitAllUsers' => false,
					'showToAllUsers' => false,
				],
				'shares' => [],
				'expected' => Constants::PERMISSION_ALL,
			],
			'allUsersCanSubmit' => [
				'ownerId' => 'someOtherUser',
				'access' => [
					'permitAllUsers' => true,
					'showToAllUsers' => false,
				],
				'shares' => [],
				'expected' => ['submit'],
			],
			'noPermission' => [
				'ownerId' => 'someOtherUser',
				'access' => [
					'permitAllUsers' => false,
					'showToAllUsers' => false,
				],
				'shares' => [],
				'expected' => [],
			],
			'submitByShare' => [
				'ownerId' => 'someOtherUser',
				'access' => [
					'permitAllUsers' => false,
					'showToAllUsers' => false,
				],
				'shares' => [[
					'permissions' => ['submit']
				]],
				'expected' => ['submit'],
			],
			'submitResultsByShare' => [
				'ownerId' => 'someOtherUser',
				'access' => [
					'permitAllUsers' => false,
					'showToAllUsers' => false,
				],
				'shares' => [
					['permissions' => ['submit']],
					['permissions' => ['submit', 'results']]
				],
				'expected' => ['submit', 'results'],
			]
		];
	}

	#[DataProvider('dataGetPermissions')]
	public function testGetPermissions(string $ownerId, array $access, array $shares, array $expected) {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId($ownerId);
		$form->setAccess($access);

		$sharesEntities = [];
		$shareId = 0;
		foreach ($shares as $share) {
			$shareEntity = new Share();
			$shareEntity->setId($shareId++);
			$shareEntity->setFormId(42);
			$shareEntity->setShareType(IShare::TYPE_USER);
			$shareEntity->setShareWith('currentUser');
			$shareEntity->setPermissions($share['permissions']);
			$sharesEntities[] = $shareEntity;
		}

		$this->shareMapper->expects($this->any())
			->method('findByForm')
			->with(42)
			->willReturn($sharesEntities);

		$this->configService->expects($this->any())
			->method('getAllowPermitAll')
			->willReturn(true);

		$this->assertEquals($expected, $this->formsService->getPermissions($form));
	}

	// No currentUser on public views.
	public function testGetPermissions_NotLoggedIn() {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->expects($this->once())
			->method('getUser')
			->willReturn(null);

		$formsService = new FormsService(
			$userSession,
			$this->activityManager,
			$this->formMapper,
			$this->optionMapper,
			$this->questionMapper,
			$this->shareMapper,
			$this->submissionMapper,
			$this->configService,
			$this->groupManager,
			$this->userManager,
			$this->secureRandom,
			$this->circlesService,
			$this->filePathHelper,
			$this->rootFolder,
			$this->l10n,
			$this->logger,
			\OCP\Server::get(IEventDispatcher::class),
			$this->confirmationEmailService,
			$this->userMountCache,
		);

		$form = new Form();
		$form->setId(42);

		$this->assertEquals([], $formsService->getPermissions($form));
	}

	public static function dataCanSeeResults() {
		return [
			'allowFormOwner' => [
				'ownerId' => 'currentUser',
				'sharesArray' => [],
				'expected' => true
			],
			'allowShared' => [
				'ownerId' => 'someUser',
				'sharesArray' => [[
					'with' => 'currentUser',
					'type' => 0,
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS],
				]],
				'expected' => true
			],
			'disallowNotowned' => [
				'ownerId' => 'someUser',
				'sharesArray' => [],
				'expected' => false
			],
			'allowNotShared' => [
				'ownerId' => 'someUser',
				'sharesArray' => [[
					'with' => 'currentUser',
					'type' => 0,
					'permissions' => [Constants::PERMISSION_SUBMIT],
				]],
				'expected' => false
			]
		];
	}

	#[DataProvider('dataCanSeeResults')]
	public function testCanSeeResults(string $ownerId, array $sharesArray, bool $expected) {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId($ownerId);
		$form->setAccess([
			'permitAllUsers' => false,
			'showToAllUsers' => false,
		]);

		$shares = [];
		foreach ($sharesArray as $id => $share) {
			$shareEntity = new Share();
			$shareEntity->setId($id);
			$shareEntity->setFormId(42);
			$shareEntity->setShareType($share['type']);
			$shareEntity->setShareWith($share['with']);
			$shareEntity->setPermissions($share['permissions']);
			$shares[] = $shareEntity;
		}

		$this->shareMapper->expects($this->any())
			->method('findByForm')
			->with(42)
			->willReturn($shares);

		$this->assertEquals($expected, $this->formsService->canSeeResults($form));
	}

	public static function dataCanDeleteResults() {
		return [
			'allowFormOwner' => [
				'ownerId' => 'currentUser',
				'sharesArray' => [],
				'expected' => true
			],
			'allowShared' => [
				'ownerId' => 'someUser',
				'sharesArray' => [[
					'with' => 'currentUser',
					'type' => 0,
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS, Constants::PERMISSION_RESULTS_DELETE],
				]],
				'expected' => true
			],
			'disallowNotowned' => [
				'ownerId' => 'someUser',
				'sharesArray' => [],
				'expected' => false
			],
			'allowNotShared' => [
				'ownerId' => 'someUser',
				'sharesArray' => [[
					'with' => 'currentUser',
					'type' => 0,
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS],
				]],
				'expected' => false
			],
			'disallowMultipleSharesMissingDelete' => [
				'ownerId' => 'someUser',
				'sharesArray' => [
					[
						'with' => 'currentUser',
						'type' => 0,
						'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS],
					],
					[
						'with' => 'otherUser',
						'type' => 0,
						'permissions' => [Constants::PERMISSION_RESULTS_DELETE],
					]
				],
				'expected' => false
			],
			'allowMultipleSharesWithDelete' => [
				'ownerId' => 'someUser',
				'sharesArray' => [
					[
						'with' => 'currentUser',
						'type' => 0,
						'permissions' => [Constants::PERMISSION_SUBMIT],
					],
					[
						'with' => 'currentUser',
						'type' => 0,
						'permissions' => [Constants::PERMISSION_RESULTS_DELETE],
					]
				],
				'expected' => true
			],
			'disallowResultsDeleteOnlyWithoutOthers' => [
				'ownerId' => 'someUser',
				'sharesArray' => [[
					'with' => 'otherUser',
					'type' => 0,
					'permissions' => [Constants::PERMISSION_RESULTS_DELETE],
				]],
				'expected' => false
			]
		];
	}

	#[DataProvider('dataCanDeleteResults')]
	public function testCanDeleteResults(string $ownerId, array $sharesArray, bool $expected) {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId($ownerId);
		$form->setAccess([
			'permitAllUsers' => false,
			'showToAllUsers' => false,
		]);

		$shares = [];
		foreach ($sharesArray as $id => $share) {
			$shareEntity = new Share();
			$shareEntity->setId($id);
			$shareEntity->setFormId(42);
			$shareEntity->setShareType($share['type']);
			$shareEntity->setShareWith($share['with']);
			$shareEntity->setPermissions($share['permissions']);
			$shares[] = $shareEntity;
		}

		$this->shareMapper->expects($this->any())
			->method('findByForm')
			->with(42)
			->willReturn($shares);

		$this->assertEquals($expected, $this->formsService->canDeleteResults($form));
	}

	public function testCanDeleteResults_archivedFormDenied() {
		// Test that archived forms deny deletion regardless of ownership or permissions
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('currentUser');
		$form->setState(Constants::FORM_STATE_ARCHIVED);
		$form->setAccess([
			'permitAllUsers' => false,
			'showToAllUsers' => false,
		]);

		$this->shareMapper->expects($this->any())
			->method('findByForm')
			->with(42)
			->willReturn([]);

		$this->assertEquals(false, $this->formsService->canDeleteResults($form));
	}

	public function testCanDeleteResults_archivedFormDeniedWithResultsDeleteShare() {
		// Test that archived forms deny deletion even with RESULTS_DELETE permission
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('someUser');
		$form->setState(Constants::FORM_STATE_ARCHIVED);
		$form->setAccess([
			'permitAllUsers' => false,
			'showToAllUsers' => false,
		]);

		$share = new Share();
		$share->setFormId(42);
		$share->setShareWith('currentUser');
		$share->setPermissions([Constants::PERMISSION_RESULTS_DELETE]);

		$this->shareMapper->expects($this->any())
			->method('findByForm')
			->with(42)
			->willReturn([$share]);

		$this->assertEquals(false, $this->formsService->canDeleteResults($form));
	}

	public static function dataCanSubmit() {
		return [
			'allowFormOwner' => [
				'ownerId' => 'currentUser',
				'submitMultiple' => false,
				'hasFormSubmissionsByUser' => true,
				'expected' => true
			],
			'submitMultipleGood' => [
				'ownerId' => 'someUser',
				'submitMultiple' => false,
				'hasFormSubmissionsByUser' => false,
				'expected' => true
			],
			'submitMultipleNotGood' => [
				'ownerId' => 'someUser',
				'submitMultiple' => false,
				'hasFormSubmissionsByUser' => true,
				'expected' => false
			],
			'submitMultiple' => [
				'ownerId' => 'someUser',
				'submitMultiple' => true,
				'hasFormSubmissionsByUser' => true,
				'expected' => true
			]
		];
	}

	#[DataProvider('dataCanSubmit')]
	public function testCanSubmit(string $ownerId, bool $submitMultiple, bool $hasFormSubmissionsByUser, bool $expected) {
		$form = new Form();
		$form->setId(42);
		$form->setAccess([
			'permitAllUsers' => false,
			'showToAllUsers' => false,
		]);
		$form->setOwnerId($ownerId);
		$form->setSubmitMultiple($submitMultiple);

		$this->submissionMapper->expects($this->any())
			->method('hasFormSubmissionsByUser')
			->with($form, 'currentUser')
			->willReturn($hasFormSubmissionsByUser);

		$this->assertEquals($expected, $this->formsService->canSubmit($form));
	}

	/**
	 * Test result, if hasPublicLink returns true due to public link share.
	 */
	public function testPublicCanSubmit() {
		$form = new Form();
		$form->setId(42);
		$form->setAccess([
			'permitAllUsers' => false,
			'showToAllUsers' => false,
		]);

		$share = new Share;
		$share->setShareType(IShare::TYPE_LINK);
		$this->configService->method('getAllowPublicLink')->willReturn(true);
		$this->shareMapper->expects($this->once())
			->method('findByForm')
			->with(42)
			->willReturn([$share]);

		// Make sure, we don't pass the PublicLinkCheck (which would then reach 'getUID')
		$user = $this->createMock(IUser::class);
		$user->expects($this->never())
			->method('getUID');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->expects($this->once())
			->method('getUser')
			->willReturn($user);

		$formsService = new FormsService(
			$userSession,
			$this->activityManager,
			$this->formMapper,
			$this->optionMapper,
			$this->questionMapper,
			$this->shareMapper,
			$this->submissionMapper,
			$this->configService,
			$this->groupManager,
			$this->userManager,
			$this->secureRandom,
			$this->circlesService,
			$this->filePathHelper,
			$this->rootFolder,
			$this->l10n,
			$this->logger,
			\OCP\Server::get(IEventDispatcher::class),
			$this->confirmationEmailService,
			$this->userMountCache,
		);

		$this->assertEquals(true, $formsService->canSubmit($form));
	}

	/**
	 * Without a user and without a public link share, nobody may submit.
	 */
	public function testCanSubmitWithoutUserOrPublicLink() {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('formOwner');

		$this->configService->method('getAllowPublicLink')->willReturn(true);
		$this->shareMapper->expects($this->once())
			->method('findByForm')
			->with(42)
			->willReturn([]);
		$this->submissionMapper->expects($this->never())
			->method('hasFormSubmissionsByUser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->expects($this->once())
			->method('getUser')
			->willReturn(null);

		$formsService = new FormsService(
			$userSession,
			$this->activityManager,
			$this->formMapper,
			$this->optionMapper,
			$this->questionMapper,
			$this->shareMapper,
			$this->submissionMapper,
			$this->configService,
			$this->groupManager,
			$this->userManager,
			$this->secureRandom,
			$this->circlesService,
			$this->filePathHelper,
			$this->rootFolder,
			$this->l10n,
			$this->logger,
			\OCP\Server::get(IEventDispatcher::class),
			$this->confirmationEmailService,
			$this->userMountCache,
		);

		$this->assertFalse($formsService->canSubmit($form));
	}

	public static function dataHasUserAccess() {
		return [
			'ownerhasAccess' => [
				'accessArray' => [
					'permitAllUsers' => false,
					'showToAllUsers' => false,
				],
				'ownerId' => 'currentUser',
				'expected' => true
			],
			'allUsersPermitted' => [
				'accessArray' => [
					'permitAllUsers' => true,
					'showToAllUsers' => false,
				],
				'ownerId' => 'someOtherUser',
				'expected' => true
			],
			'noAccess' => [
				'accessArray' => [
					'permitAllUsers' => false,
					'showToAllUsers' => false,
				],
				'ownerId' => 'someOtherUser',
				'expected' => false
			],
		];
	}

	#[DataProvider('dataHasUserAccess')]
	public function testHasUserAccess(array $accessArray, string $ownerId, bool $expected) {
		$form = new Form();
		$form->setId(42);
		$form->setAccess($accessArray);
		$form->setOwnerId($ownerId);

		$this->configService->expects($this->any())
			->method('getAllowPermitAll')
			->willReturn(true);

		$this->assertEquals($expected, $this->formsService->hasUserAccess($form));
	}

	public function testHasUserAccess_DirectShare() {
		$form = new Form();
		$form->setId(42);
		$form->setAccess([
			'permitAllUsers' => false,
			'showToAllUsers' => false,
		]);
		$form->setOwnerId('notCurrentUser');

		$share = new Share();
		$share->setShareType(IShare::TYPE_USER);
		$share->setShareWith('currentUser');
		$this->shareMapper->expects($this->any())
			->method('findByForm')
			->with(42)
			->willReturn([$share]);

		$this->assertEquals(true, $this->formsService->hasUserAccess($form));
	}

	public function testHasUserAccess_PermitAllNotAllowed() {
		$form = new Form();
		$form->setId(42);
		$form->setAccess([
			'permitAllUsers' => true,
			'showToAllUsers' => true,
		]);
		$form->setOwnerId('notCurrentUser');

		$this->configService->expects($this->once())
			->method('getAllowPermitAll')
			->willReturn(false);

		$this->assertEquals(false, $this->formsService->hasUserAccess($form));
	}

	public function testHasUserAccess_NotLoggedIn() {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->expects($this->once())
			->method('getUser')
			->willReturn(null);

		$formsService = new FormsService(
			$userSession,
			$this->activityManager,
			$this->formMapper,
			$this->optionMapper,
			$this->questionMapper,
			$this->shareMapper,
			$this->submissionMapper,
			$this->configService,
			$this->groupManager,
			$this->userManager,
			$this->secureRandom,
			$this->circlesService,
			$this->filePathHelper,
			$this->rootFolder,
			$this->l10n,
			$this->logger,
			\OCP\Server::get(IEventDispatcher::class),
			$this->confirmationEmailService,
			$this->userMountCache,
		);

		$form = new Form();
		$form->setId(42);
		$form->setAccess([
			'permitAllUsers' => false,
			'showToAllUsers' => false,
		]);
		$form->setOwnerId('someOtherUser');

		$this->assertEquals(false, $formsService->hasUserAccess($form));
	}

	public static function dataHasFormExpired() {
		return [
			'hasExpired' => [time() - 3600, Constants::FORM_STATE_ACTIVE, true],
			'hasNotExpired' => [time() + 3600, Constants::FORM_STATE_ACTIVE, false],
			'doesNeverExpire' => [0, Constants::FORM_STATE_ACTIVE, false],
			'isClosed' => [time() + 3600, Constants::FORM_STATE_CLOSED, true],
			'isArchived' => [time() + 3600, Constants::FORM_STATE_ARCHIVED, true],
		];
	}

	#[DataProvider('dataHasFormExpired')]
	public function testHasFormExpired(int $expires, int $state, bool $expected) {
		$form = new Form();
		$form->setState($state);
		$form->setExpires($expires);

		$this->assertEquals($expected, $this->formsService->hasFormExpired($form));
	}

	public function testGetFormListsSharesOnlyForEditors() {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('someOtherUser');
		$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);
		$form->setExpires(0);
		$form->setSubmitMultiple(true);

		$share = new Share();
		$share->setFormId(42);
		$share->setShareType(IShare::TYPE_USER);
		$share->setShareWith('currentUser');
		$share->setPermissions([Constants::PERMISSION_SUBMIT]);
		$linkShare = new Share();
		$linkShare->setFormId(42);
		$linkShare->setShareType(IShare::TYPE_LINK);
		$linkShare->setShareWith('linkHash');
		$linkShare->setPermissions([Constants::PERMISSION_SUBMIT]);
		$this->shareMapper->method('findByForm')
			->with(42)
			->willReturn([$share, $linkShare]);
		$this->questionMapper->method('findByForm')->willReturn([]);
		$this->userManager->expects($this->never())->method('get');

		$result = $this->formsService->getForm($form);

		$this->assertSame([Constants::PERMISSION_SUBMIT], $result['permissions']);
		$this->assertSame([], $result['shares']);
	}

	public static function dataAreFormDatesValid() {
		return [
			'none set' => [0, 0, true],
			'only opening date' => [1700000000, 0, true],
			'only expiration date' => [0, 1700000000, true],
			'opens before expiry' => [1700000000, 1700003600, true],
			'opens at expiry' => [1700000000, 1700000000, false],
			'opens after expiry' => [1700003600, 1700000000, false],
			'negative opening date' => [-1, 0, false],
			'negative expiration date' => [0, -1, false],
		];
	}

	#[DataProvider('dataAreFormDatesValid')]
	public function testAreFormDatesValid(int $opens, int $expires, bool $expected) {
		$this->assertSame($expected, FormsService::areFormDatesValid($opens, $expires));
	}

	public static function dataHasFormOpened() {
		return [
			'hasOpened' => [time() - 3600, true],
			'hasNotOpened' => [time() + 3600, false],
			'noOpeningDate' => [0, true],
		];
	}

	#[DataProvider('dataHasFormOpened')]
	public function testHasFormOpened(int $opens, bool $expected) {
		$form = new Form();
		$form->setOpens($opens);

		$this->assertEquals($expected, $this->formsService->hasFormOpened($form));
	}

	#[DataProvider('dataHasFormOpened')]
	public function testLoadFormForSubmissionOpeningDate(int $opens, bool $canSubmit) {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('currentUser');
		$form->setState(Constants::FORM_STATE_ACTIVE);
		$form->setExpires(0);
		$form->setOpens($opens);

		$this->formMapper->expects($this->once())
			->method('findById')
			->with(42)
			->willReturn($form);

		if (!$canSubmit) {
			$this->expectException(OCSForbiddenException::class);
			$this->expectExceptionMessage('This form is not yet taking answers');
		}

		$this->assertSame($form, $this->formsService->loadFormForSubmission(42, ''));
	}

	public function testLoadFormForSubmissionLinkSharingDisabled(): void {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('someOtherUser');
		$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);
		$form->setState(Constants::FORM_STATE_ACTIVE);
		$form->setExpires(0);
		$share = new Share();
		$share->setFormId(42);
		$share->setShareType(IShare::TYPE_LINK);
		$this->formMapper->method('findById')->with(42)->willReturn($form);
		$this->shareMapper->method('findPublicShareByHash')->with('abcdefghijklmnop')->willReturn($share);
		$this->configService->method('getAllowPublicLink')->willReturn(false);

		$this->expectException(NoSuchFormException::class);
		$this->formsService->loadFormForSubmission(42, 'abcdefghijklmnop');
	}

	public function testCanSubmitLinkSharingDisabled(): void {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('someOtherUser');
		$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);
		$form->setSubmitMultiple(false);
		$share = new Share();
		$share->setShareType(IShare::TYPE_LINK);
		$this->shareMapper->method('findByForm')->with(42)->willReturn([$share]);
		$this->configService->method('getAllowPublicLink')->willReturn(false);
		$this->submissionMapper->method('hasFormSubmissionsByUser')->willReturn(true);

		$this->assertFalse($this->formsService->canSubmit($form));
	}

	public static function dataCanSeeQuestions() {
		return [
			'opened, submit permission' => [0, 'someOtherUser', ['submit'], true],
			'not yet open, owner' => [time() + 3600, 'currentUser', [], true],
			'not yet open, submit permission' => [time() + 3600, 'someOtherUser', ['submit'], false],
			'not yet open, edit permission' => [time() + 3600, 'someOtherUser', ['submit', 'edit'], true],
			'not yet open, results permission' => [time() + 3600, 'someOtherUser', ['submit', 'results'], true],
		];
	}

	#[DataProvider('dataCanSeeQuestions')]
	public function testCanSeeQuestions(int $opens, string $ownerId, array $permissions, bool $expected) {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId($ownerId);
		$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);
		$form->setOpens($opens);

		$share = new Share();
		$share->setFormId(42);
		$share->setShareType(IShare::TYPE_USER);
		$share->setShareWith('currentUser');
		$share->setPermissions($permissions);
		$this->shareMapper->method('findByForm')
			->with(42)
			->willReturn([$share]);

		$this->assertSame($expected, $this->formsService->canSeeQuestions($form));
	}

	public function testGetFormHidesQuestionsBeforeOpening() {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('someOtherUser');
		$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);
		$form->setExpires(0);
		$form->setOpens(time() + 3600);
		$form->setSubmitMultiple(true);

		$share = new Share();
		$share->setFormId(42);
		$share->setShareType(IShare::TYPE_USER);
		$share->setShareWith('currentUser');
		$share->setPermissions(['submit']);
		$this->shareMapper->method('findByForm')
			->with(42)
			->willReturn([$share]);

		$this->questionMapper->expects($this->never())->method('findByForm');

		$this->assertSame([], $this->formsService->getForm($form)['questions']);
	}

	public static function dataGetShareDisplayName() {
		return [
			'userShare' => [
				'share' => [
					'shareType' => IShare::TYPE_USER,
					'shareWith' => 'user1',
				],
				'expected' => 'user1 UserDisplayname',
			],
			'groupShare' => [
				'share' => [
					'shareType' => IShare::TYPE_GROUP,
					'shareWith' => 'group1',
				],
				'expected' => 'group1 GroupDisplayname',
			],
			'circleShare' => [
				'share' => [
					'shareType' => IShare::TYPE_CIRCLE,
					'shareWith' => 'circle1',
				],
				'expected' => 'circle1 CircleDisplayname',
			],
			'otherShare' => [
				'share' => [
					'shareType' => IShare::TYPE_LINK,
					'shareWith' => 'abcdefg',
				],
				'expected' => '',
			],
		];
	}

	#[DataProvider('dataGetShareDisplayName')]
	public function testGetShareDisplayName(array $share, string $expected) {
		$user = $this->createMock(IUser::class);
		$user->expects($share['shareType'] === IShare::TYPE_USER ? $this->once() : $this->never())
			->method('getDisplayName')
			->willReturn($share['shareWith'] . ' UserDisplayname');
		$this->userManager->expects($share['shareType'] === IShare::TYPE_USER ? $this->once() : $this->never())
			->method('get')
			->with($share['shareWith'])
			->willReturn($user);

		$group = $this->createMock(IGroup::class);
		$group->expects($share['shareType'] === IShare::TYPE_GROUP ? $this->once() : $this->never())
			->method('getDisplayName')
			->willReturn($share['shareWith'] . ' GroupDisplayname');
		$this->groupManager->expects($share['shareType'] === IShare::TYPE_GROUP ? $this->once() : $this->never())
			->method('get')
			->with($share['shareWith'])
			->willReturn($group);

		$circle = $this->createMock(Circle::class);
		$circle->expects($share['shareType'] === IShare::TYPE_CIRCLE ? $this->once() : $this->never())
			->method('getDisplayName')
			->willReturn($share['shareWith'] . ' CircleDisplayname');
		$this->circlesService->expects($share['shareType'] === IShare::TYPE_CIRCLE ? $this->once() : $this->never())
			->method('getCircle')
			->with($share['shareWith'])
			->willReturn($circle);

		$this->assertEquals($expected, $this->formsService->getShareDisplayName($share));
	}

	public function testGetCircleShareDisplayName_circlesDisabled() {
		$this->circlesService->expects($this->once())
			->method('getCircle')
			->willReturn(null);

		$share = [
			'shareType' => IShare::TYPE_CIRCLE,
			'shareWith' => 'circle1',
		];

		$this->assertEquals('', $this->formsService->getShareDisplayName($share));
	}

	public static function dataNotifyNewShares() {
		return [
			'newUserShare' => [
				'shareType' => IShare::TYPE_USER,
				'shareWith' => 'someUser',
				'expectedMethod' => 'publishNewShare',
			],
			'newGroupShare' => [
				'shareType' => IShare::TYPE_GROUP,
				'shareWith' => 'someGroup',
				'expectedMethod' => 'publishNewGroupShare',
			],
			'newCircleShare' => [
				'shareType' => IShare::TYPE_CIRCLE,
				'shareWith' => 'someCircle',
				'expectedMethod' => 'publishNewCircleShare',
			]
		];
	}

	/**
	 * @param int $shareType
	 * @param string $shareWith
	 * @param string $expectedMethod that will be called on activityManager.
	 */
	#[DataProvider('dataNotifyNewShares')]
	public function testNotifyNewShares(int $shareType, string $shareWith, string $expectedMethod) {
		$form = $this->createMock(Form::class);
		$share = new Share();
		$share->setShareType($shareType);
		$share->setShareWith($shareWith);

		$this->activityManager->expects($this->once())
			->method($expectedMethod)
			->with($form, $shareWith);

		$this->formsService->notifyNewShares($form, $share);
	}

	public static function dataNotifyNewSubmission() {
		return [
			'no-shares' => [
				[],
				0
			],
			'one-share' => [
				[[
					'shareWith' => 'user',
					'shareType' => IShare::TYPE_USER,
					'permissions' => [ Constants::PERMISSION_RESULTS ]
				]],
				1
			],
			'one-invalid-share' => [
				[[
					'shareWith' => 'user',
					'shareType' => IShare::TYPE_USER,
					'permissions' => [ Constants::PERMISSION_SUBMIT ]
				]],
				0
			],
			'mixed-shares' => [
				[
					[
						'shareWith' => 'user',
						'shareType' => IShare::TYPE_USER,
						'permissions' => [ Constants::PERMISSION_SUBMIT ]
					],
					[
						'shareWith' => 'user2',
						'shareType' => IShare::TYPE_USER,
						'permissions' => [ Constants::PERMISSION_RESULTS ]
					]
				],
				1
			],
			'group-share' => [
				[[
					'shareWith' => 'sharedGroup',
					'shareType' => IShare::TYPE_GROUP,
					'permissions' => [ Constants::PERMISSION_RESULTS ]
				]],
				2
			],
			'circle-share' => [
				[[
					'shareWith' => 'sharedCircle',
					'shareType' => IShare::TYPE_CIRCLE,
					'permissions' => [ Constants::PERMISSION_RESULTS ]
				]],
				2
			],
			'overlapping-share' => [
				[
					[
						'shareWith' => 'user2',
						'shareType' => IShare::TYPE_USER,
						'permissions' => [ Constants::PERMISSION_RESULTS ]
					],
					[
						'shareWith' => 'sharedGroup',
						'shareType' => IShare::TYPE_GROUP,
						'permissions' => [ Constants::PERMISSION_RESULTS ]
					],
					[
						'shareWith' => 'sharedCircle',
						'shareType' => IShare::TYPE_CIRCLE,
						'permissions' => [ Constants::PERMISSION_RESULTS ]
					]
				],
				2
			]
		];
	}

	/**
	 * Test creating notifications for new submissions
	 */
	#[DataProvider('dataNotifyNewSubmission')]
	public function testNotifyNewSubmission($shares, $shareNotifications) {
		$owner = 'ownerUser';
		$submitter = 'someUser';
		$submission = new Submission();
		$submission->setUserId($submitter);

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		$eventDispatcher = $this->createMock(IEventDispatcher::class);

		$formsService = $this->getMockBuilder(FormsService::class)
			->onlyMethods(['getShares'])
			->setConstructorArgs([
				$userSession,
				$this->activityManager,
				$this->formMapper,
				$this->optionMapper,
				$this->questionMapper,
				$this->shareMapper,
				$this->submissionMapper,
				$this->configService,
				$this->groupManager,
				$this->userManager,
				$this->secureRandom,
				$this->circlesService,
				$this->filePathHelper,
				$this->rootFolder,
				$this->l10n,
				$this->logger,
				$eventDispatcher,
				$this->confirmationEmailService,
				$this->userMountCache,
			])
			->getMock();

		$form = Form::fromParams(['id' => 42, 'ownerId' => $owner]);

		$formsService->method('getShares')->willReturn($shares);

		$this->activityManager->expects($this->once())
			->method('publishNewSubmission')
			->with($form, $submitter);

		// If shares contain group or circle entries, mock resolution to user ids
		foreach ($shares as $share) {
			if (($share['shareType'] ?? null) === IShare::TYPE_GROUP) {
				$sharedUsers = ['ownerUser', 'user1', 'user2'];
				$users = array_map(function ($name) {
					$user = $this->createMock(IUser::class);
					$user->method('getUID')->willReturn($name);
					return $user;
				}, $sharedUsers);
				$group = $this->createMock(IGroup::class);
				$group->method('getUsers')->willReturn($users);
				$this->groupManager->expects($this->once())->method('get')->with($share['shareWith'])->willReturn($group);
			}
			if (($share['shareType'] ?? null) === IShare::TYPE_CIRCLE) {
				$this->circlesService->expects($this->once())->method('getCircleUsers')->with($share['shareWith'])->willReturn(['ownerUser', 'user1', 'user2']);
			}
		}

		$this->activityManager->expects($this->exactly($shareNotifications))
			->method('publishNewSharedSubmission');

		$eventDispatcher->expects($this->exactly(1))->method('dispatchTyped')->withAnyParameters();

		$this->confirmationEmailService->expects($this->once())->method('send')->with($form, $submission);

		$formsService->notifyNewSubmission($form, $submission);
	}

	/**
	 * @param array $extraSettings input settings
	 * @param string $questionType question type
	 * @param bool $expected expected return value
	 */
	#[DataProvider('dataAreExtraSettingsValid')]
	public function testAreExtraSettingsValid(array $extraSettings, string $questionType, bool $expected) {
		$this->assertEquals($expected, $this->formsService->areExtraSettingsValid($extraSettings, $questionType));
	}

	#[DataProvider('dataIsDatePollSlot')]
	public function testIsDatePollSlot(string $text, bool $expected) {
		$this->assertSame($expected, $this->formsService->isDatePollSlot($text));
	}

	public static function dataIsDatePollSlot(): array {
		return [
			'unix timestamp' => ['1794906000', true],
			'epoch' => ['0', true],
			'leading zero' => ['01794906000', false],
			'date and time' => ['2026-11-17 10:00', false],
			'negative' => ['-1', false],
			'words' => ['Monday 10:00', false],
			'past year 9999' => ['253402300800', false],
			'empty' => ['', false],
		];
	}

	public function testFormatDatePollSlotUsesTheGivenTimezone(): void {
		$this->assertSame('2026-11-17 10:00 Europe/Berlin', $this->formsService->formatDatePollSlot('1794906000', 'Europe/Berlin'));
		$this->assertSame('2026-11-17 18:00 Asia/Tokyo', $this->formsService->formatDatePollSlot('1794906000', 'Asia/Tokyo'));
		$this->assertSame('not a slot', $this->formsService->formatDatePollSlot('not a slot', 'Europe/Berlin'));
		$this->assertSame('2026-11-17 09:00 UTC', $this->formsService->formatDatePollSlot('1794906000', 'Not/AZone'));
	}

	public function testAreExtraSettingsValidNormalizesLegacyDateLimitsAsUtcDates(): void {
		$previousTimezone = date_default_timezone_get();
		date_default_timezone_set('America/Los_Angeles');

		try {
			$this->assertTrue($this->formsService->areExtraSettingsValid([
				'dateMin' => 1742860800,
				'dateMax' => 1742860800,
			], Constants::ANSWER_TYPE_DATE));
		} finally {
			date_default_timezone_set($previousTimezone);
		}
	}

	/**
	 * An old timezone name is accepted only when this PHP can load it, and a raw offset is not.
	 */
	private static function datePollTimeZoneAccepted(string $timeZone): bool {
		try {
			$name = (new \DateTimeZone($timeZone))->getName();
		} catch (\Exception) {
			return false;
		}

		return preg_match('/^[+-]\d{2}:\d{2}$/', $name) !== 1;
	}

	public static function dataAreExtraSettingsValid() {
		return [
			'empty-extra-settings' => [
				'extraSettings' => [],
				'questionType' => Constants::ANSWER_TYPE_LONG,
				'expected' => true
			],
			'invalid key' => [
				'extraSettings' => [
					'some' => 'value'
				],
				'questionType' => Constants::ANSWER_TYPE_LONG,
				'expected' => false
			],
			'valid key' => [
				'extraSettings' => [
					'shuffleOptions' => true
				],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLE,
				'expected' => true
			],
			'valid-options-limit' => [
				'extraSettings' => [
					'optionsLimitMax' => 3,
					'optionsLimitMin' => 2,
				],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLE,
				'expected' => true
			],
			'valid-options-limit-min' => [
				'extraSettings' => [
					'optionsLimitMin' => 4,
				],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLE,
				'expected' => true
			],
			'valid-options-limit-max' => [
				'extraSettings' => [
					'optionsLimitMax' => 2,
				],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLE,
				'expected' => true
			],
			'invalid-options-limit' => [
				// max < min
				'extraSettings' => [
					'optionsLimitMax' => 2,
					'optionsLimitMin' => 4,
				],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLE,
				'expected' => false
			],
			'invalid-settings-type' => [
				'extraSettings' => [
					'optionsLimitMax' => 'hello',
					'optionsLimitMin' => false,
				],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLE,
				'expected' => false
			],
			'invalid subtype' => [
				'extraSettings' => [
					'validationType' => 'iban',
				],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'valid-custom-regex' => [
				'extraSettings' => [
					'validationType' => 'regex',
					'validationRegex' => '/^[a-z]{3,}/m'
				],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'valid-custom-empty-regex' => [
				'extraSettings' => [
					'validationType' => 'regex',
					'validationRegex' => ''
				],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'invalid-custom-regex-modifier' => [
				'extraSettings' => [
					'validationType' => 'regex',
					'validationRegex' => '/^[a-z]{3,}/gm'
				],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-custom-regex' => [
				'extraSettings' => [
					'validationType' => 'regex',
					'validationRegex' => '['
				],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-custom-regex-delimiters' => [
				'extraSettings' => [
					'validationType' => 'regex',
					'validationRegex' => '/1/2/'
				],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-custom-regex-pattern' => [
				'extraSettings' => [
					'validationType' => 'regex',
					'validationRegex' => '/' . '[/'
				],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-custom-regex-type' => [
				'extraSettings' => [
					'validationType' => 'regex',
					'validationRegex' => 112
				],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-custom-missing-regex' => [
				'extraSettings' => [
					'validationType' => 'regex',
				],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'valid-date-settings' => [
				'extraSettings' => [
					'dateMin' => 1234567890,
					'dateMax' => null,
				],
				'questionType' => Constants::ANSWER_TYPE_DATE,
				'expected' => true
			],
			'valid-date-settings-string' => [
				'extraSettings' => [
					'dateMin' => '2026-08-20',
					'dateMax' => '2026-08-25',
				],
				'questionType' => Constants::ANSWER_TYPE_DATE,
				'expected' => true
			],
			'invalid-date-settings' => [
				'extraSettings' => [
					'dateMin' => 'today',
					'dateMax2' => null,
				],
				'questionType' => Constants::ANSWER_TYPE_DATE,
				'expected' => false
			],
			'invalid-date-settings-overlap' => [
				'extraSettings' => [
					'dateMin' => '2026-08-25',
					'dateMax' => '2026-08-20',
				],
				'questionType' => Constants::ANSWER_TYPE_DATE,
				'expected' => false
			],
			'invalid-date-limits' => [
				// max < min
				'extraSettings' => [
					'dateMin' => 1234567890,
					'dateMax' => 1234567889,
				],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLE,
				'expected' => false
			],
			'valid-time-settings' => [
				'extraSettings' => [
					'timeMin' => '12:34',
					'timeMax' => null,
				],
				'questionType' => Constants::ANSWER_TYPE_TIME,
				'expected' => true
			],
			'invalid-time-settings' => [
				'extraSettings' => [
					'timeMin' => 'today',
					'timeMax2' => null,
				],
				'questionType' => Constants::ANSWER_TYPE_TIME,
				'expected' => false
			],
			'invalid-time-limits' => [
				// max < min
				'extraSettings' => [
					'dateMin' => '12:34',
					'dateMax' => '12:33',
				],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLE,
				'expected' => false
			],
			'valid-dropdown-settings' => [
				'extraSettings' => [
					'shuffleOptions' => false,
				],
				'questionType' => Constants::ANSWER_TYPE_DROPDOWN,
				'expected' => true
			],
			'invalid-dropdown-settings' => [
				'extraSettings' => [
					'shuffleOptions' => true,
					'someInvalidOption' => true
				],
				'questionType' => Constants::ANSWER_TYPE_DROPDOWN,
				'expected' => false
			],
			'valid-linearscale-settings' => [
				'extraSettings' => [
					'optionsLowest' => 0,
					'optionsHighest' => 5,
					'optionsLabelLowest' => 'disagree',
					'optionsLabelHighest' => 'agree'
				],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => true
			],
			'grid-cell-type' => [
				'extraSettings' => ['questionType' => Constants::ANSWER_GRID_TYPE_NUMBER],
				'questionType' => Constants::ANSWER_TYPE_GRID,
				'expected' => true
			],
			'grid-without-cell-type' => [
				'extraSettings' => ['columns' => [], 'rows' => []],
				'questionType' => Constants::ANSWER_TYPE_GRID,
				'expected' => true
			],
			'grid-unknown-cell-type' => [
				'extraSettings' => ['questionType' => 'rating'],
				'questionType' => Constants::ANSWER_TYPE_GRID,
				'expected' => false
			],
			'invalid-linearscale-settings' => [
				'extraSettings' => [
					'optionsLowest' => 1,
					'optionsHighest' => 10,
					'optionsLabelLowest' => 'disagree',
					'optionsLabelHighest' => 'agree',
					'someInvalidOption' => true
				],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false
			],
			'outofrange-linearscale-settings' => [
				'extraSettings' => [
					'optionsLowest' => 3,
					'optionsHighest' => 11,
				],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false
			],
			'linearscale-unknown-subtype' => [
				'extraSettings' => ['questionType' => 'stars'],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false
			],
			'linearscale-subtype-not-a-string' => [
				'extraSettings' => ['questionType' => null],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false
			],
			'rating-default-settings' => [
				'extraSettings' => ['questionType' => 'rating'],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => true
			],
			'rating-valid-settings' => [
				'extraSettings' => [
					'questionType' => 'rating',
					'optionsLowest' => 1,
					'optionsHighest' => 10,
					'ratingIcon' => 'heart',
				],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => true
			],
			'rating-default-icon' => [
				'extraSettings' => ['questionType' => 'rating', 'ratingIcon' => null],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => true
			],
			'rating-starting-at-zero' => [
				'extraSettings' => ['questionType' => 'rating', 'optionsLowest' => 0],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false
			],
			'rating-top-above-limit' => [
				'extraSettings' => ['questionType' => 'rating', 'optionsHighest' => 11],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false
			],
			'rating-top-below-limit' => [
				'extraSettings' => ['questionType' => 'rating', 'optionsHighest' => 1],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false
			],
			'rating-unknown-icon' => [
				'extraSettings' => ['questionType' => 'rating', 'ratingIcon' => 'smiley'],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false
			],
			'rating-lowest-label' => [
				'extraSettings' => ['questionType' => 'rating', 'optionsLabelLowest' => 'Poor'],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false
			],
			'rating-highest-label' => [
				'extraSettings' => ['questionType' => 'rating', 'optionsLabelHighest' => 'Great'],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false
			],
			'rating-cleared-labels' => [
				'extraSettings' => ['questionType' => 'rating', 'optionsLabelLowest' => null, 'optionsLabelHighest' => null],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => true
			],
			'rating-icon-without-rating-subtype' => [
				'extraSettings' => ['ratingIcon' => 'star'],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false
			],
			'rating-icon-on-another-type' => [
				'extraSettings' => ['ratingIcon' => 'star'],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'promoter-linearscale' => [
				'extraSettings' => [
					'questionType' => 'promoter',
					'optionsLowest' => 0,
					'optionsHighest' => 10,
				],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => true
			],
			'promoter-linearscale-with-labels' => [
				'extraSettings' => [
					'questionType' => 'promoter',
					'optionsLowest' => 0,
					'optionsHighest' => 10,
					'optionsLabelLowest' => 'unlikely',
					'optionsLabelHighest' => 'likely',
				],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => true
			],
			'promoter-linearscale-default-range' => [
				'extraSettings' => [
					'questionType' => 'promoter',
				],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false
			],
			'promoter-linearscale-1-10' => [
				'extraSettings' => [
					'questionType' => 'promoter',
					'optionsLowest' => 1,
					'optionsHighest' => 10,
				],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false
			],
			'promoter-linearscale-0-9' => [
				'extraSettings' => [
					'questionType' => 'promoter',
					'optionsLowest' => 0,
					'optionsHighest' => 9,
				],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false
			],
			'promoter-linearscale-range-cleared' => [
				'extraSettings' => [
					'questionType' => 'promoter',
					'optionsLowest' => null,
					'optionsHighest' => null,
				],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false
			],
			'plain-linearscale-0-10' => [
				'extraSettings' => [
					'optionsLowest' => 0,
					'optionsHighest' => 10,
				],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => true
			],
			'valid-datepoll-settings' => [
				'extraSettings' => [
					'allowMaybe' => true,
					'yesLimitPerPerson' => 1,
					'yesLimitPerSlot' => 3,
				],
				'questionType' => Constants::ANSWER_TYPE_DATEPOLL,
				'expected' => true
			],
			'valid-datepoll-unlimited' => [
				'extraSettings' => [
					'allowMaybe' => false,
					'yesLimitPerPerson' => null,
					'yesLimitPerSlot' => null,
				],
				'questionType' => Constants::ANSWER_TYPE_DATEPOLL,
				'expected' => true
			],
			'valid-datepoll-timezone' => [
				'extraSettings' => [
					'timeZone' => 'Europe/Berlin',
				],
				'questionType' => Constants::ANSWER_TYPE_DATEPOLL,
				'expected' => true
			],
			'valid-datepoll-timezone-alias' => [
				'extraSettings' => [
					'timeZone' => 'Asia/Calcutta',
				],
				'questionType' => Constants::ANSWER_TYPE_DATEPOLL,
				// Ubuntu keeps this old name in tzdata-legacy, which CI does not install.
				'expected' => self::datePollTimeZoneAccepted('Asia/Calcutta'),
			],
			'invalid-datepoll-timezone' => [
				'extraSettings' => [
					'timeZone' => 'Europe/Nowhere',
				],
				'questionType' => Constants::ANSWER_TYPE_DATEPOLL,
				'expected' => false
			],
			'invalid-datepoll-timezone-offset' => [
				'extraSettings' => [
					'timeZone' => '+02:00',
				],
				'questionType' => Constants::ANSWER_TYPE_DATEPOLL,
				'expected' => false
			],
			'invalid-datepoll-timezone-type' => [
				'extraSettings' => [
					'timeZone' => 1,
				],
				'questionType' => Constants::ANSWER_TYPE_DATEPOLL,
				'expected' => false
			],
			'invalid-datepoll-limit' => [
				'extraSettings' => [
					'yesLimitPerPerson' => 0,
					'yesLimitPerSlot' => -1,
				],
				'questionType' => Constants::ANSWER_TYPE_DATEPOLL,
				'expected' => false
			],
			'invalid-datepoll-settings' => [
				'extraSettings' => [
					'allowMaybe' => 'yes',
					'yesLimitPerPerson' => '1',
				],
				'questionType' => Constants::ANSWER_TYPE_DATEPOLL,
				'expected' => false
			],
			'unknown-datepoll-setting' => [
				'extraSettings' => [
					'allowMaybe' => true,
					'someInvalidOption' => true,
				],
				'questionType' => Constants::ANSWER_TYPE_DATEPOLL,
				'expected' => false
			],
		];
	}

	public function testGetFilePathThrowsAnException() {
		$form = new Form();
		$form->setFileId(100);
		$form->setOwnerId('user1');

		$folder = $this->createUserFolderMock();
		$folder->expects($this->once())
			->method('getById')
			->with(100)
			->willReturn([]);

		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('user1')
			->willReturn($folder);

		$this->expectException(NotFoundException::class);
		$this->formsService->getFilePath($form);
	}

	public static function dataUnlinkFileOfRevokedShare(): array {
		return [
			'user share of file owner' => [IShare::TYPE_USER, 'collaborator', 'collaborator', [], true],
			'group share containing file owner' => [IShare::TYPE_GROUP, 'group1', 'collaborator', [], true],
			'team share containing file owner' => [IShare::TYPE_CIRCLE, 'team1', 'collaborator', [], true],
			'file owned by form owner' => [IShare::TYPE_USER, 'collaborator', 'owner', [], false],
			'file owner not covered by share' => [IShare::TYPE_USER, 'collaborator', 'other', [], false],
			'file owner keeps results through other share' => [IShare::TYPE_USER, 'collaborator', 'collaborator', [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS], false],
			'file owner keeps other share without results' => [IShare::TYPE_USER, 'collaborator', 'collaborator', [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EDIT], true],
		];
	}

	#[DataProvider('dataUnlinkFileOfRevokedShare')]
	public function testUnlinkFileOfRevokedShare(int $shareType, string $shareWith, string $fileOwnerId, array $remainingGroupSharePermissions, bool $unlinked): void {
		$form = new Form();
		$form->setId(5);
		$form->setOwnerId('owner');
		$form->setFileId(100);
		$form->setFileFormat('csv');

		$share = new Share();
		$share->setFormId(5);
		$share->setShareType($shareType);
		$share->setShareWith($shareWith);
		$share->setPermissions([Constants::PERMISSION_SUBMIT]);

		$fileOwner = $this->createMock(IUser::class);
		$fileOwner->method('getUID')->willReturn($fileOwnerId);
		$node = $this->createMock(File::class);
		$node->method('getOwner')->willReturn($fileOwner);
		$mountUser = $this->createMock(IUser::class);
		$mountUser->method('getUID')->willReturn('recipient');
		$mount = $this->createMock(ICachedMountFileInfo::class);
		$mount->method('getUser')->willReturn($mountUser);
		$this->userMountCache->expects($this->once())
			->method('getMountsForFileId')
			->with(100)
			->willReturn([$mount]);
		$userFolder = $this->createUserFolderMock();
		$userFolder->expects($this->once())
			->method('getFirstNodeById')
			->with(100)
			->willReturn($node);
		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('recipient')
			->willReturn($userFolder);

		$this->groupManager->method('isInGroup')
			->willReturnCallback(fn (string $userId, string $groupId) => $userId === 'collaborator' && in_array($groupId, ['group1', 'group2'], true));
		$this->circlesService->method('isUserInCircle')
			->willReturnCallback(fn (string $circleId, string $userId) => $circleId === 'team1' && $userId === 'collaborator');

		$remainingShares = [];
		if ($remainingGroupSharePermissions !== []) {
			$remainingShare = new Share();
			$remainingShare->setFormId(5);
			$remainingShare->setShareType(IShare::TYPE_GROUP);
			$remainingShare->setShareWith('group2');
			$remainingShare->setPermissions($remainingGroupSharePermissions);
			$remainingShares[] = $remainingShare;
		}
		$this->shareMapper->method('findByForm')
			->with(5)
			->willReturn($remainingShares);

		$this->formsService->unlinkFileOfRevokedShare($form, $share);

		$this->assertSame($unlinked ? null : 100, $form->getFileId());
		$this->assertSame($unlinked ? null : 'csv', $form->getFileFormat());
	}

	public function testUnlinkFileOfRevokedShareWithoutLinkedFile(): void {
		$form = new Form();
		$form->setId(5);
		$form->setOwnerId('owner');

		$share = new Share();
		$share->setFormId(5);
		$share->setShareType(IShare::TYPE_USER);
		$share->setShareWith('collaborator');

		$this->userMountCache->expects($this->never())->method('getMountsForFileId');

		$this->formsService->unlinkFileOfRevokedShare($form, $share);

		$this->assertNull($form->getFileId());
	}

	public function testGetFileNameThrowsAnExceptionForInvalidFormat() {
		$form = new Form();

		$this->expectException(\InvalidArgumentException::class);
		$this->formsService->getFileName($form, 'dummy');
	}

	public function testGetFileNameReplacesNewLines() {
		$form = new Form();
		$form->setTitle("Form \n new line");

		$this->assertSame('Form - new line (responses).xlsx', $this->formsService->getFileName($form, 'xlsx'));
	}

	public function testGetFileName() {
		$form = new Form();
		$form->setTitle('Form 1');

		$this->assertSame('Form 1 (responses).xlsx', $this->formsService->getFileName($form, 'xlsx'));
	}

	public function testGetUploadedFilePath() {
		$form = new Form();
		$form->setId(10);
		$form->setTitle('Form 1');

		$this->assertSame('Forms/10 - Form 1/20/30 - question name',
			$this->formsService->getUploadedFilePath($form, 20, 30, 'question name', 'question text'));
	}

	public static function dataReleaseFormsFolderName(): array {
		return [
			'received share' => [true, false],
			'own folder' => [false, false],
			'other storage' => [false, true],
		];
	}

	#[DataProvider('dataReleaseFormsFolderName')]
	public function testReleaseFormsFolderName(bool $isShared, bool $isMounted): void {
		$formsFolder = $this->createMock(Folder::class);
		$formsFolder->method('isShared')->willReturn($isShared);
		$formsFolder->method('isMounted')->willReturn($isMounted);
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->with('Forms')->willReturn($formsFolder);
		$userFolder->method('getPath')->willReturn('/alice/files');
		$userFolder->method('getNonExistingName')->with('Forms')->willReturn('Forms (2)');

		$formsFolder->expects($isShared ? $this->once() : $this->never())->method('move')->with('/alice/files/Forms (2)');
		if ($isMounted) {
			$this->logger->expects($this->once())->method('warning');
			$this->expectException(OCSBadRequestException::class);
		}

		$this->formsService->releaseFormsFolderName($userFolder);
	}

	public function testGetTemporaryUploadedFilePath() {
		$form = new Form();
		$form->setId(10);
		$form->setTitle('Form 1');

		$question = new Question();
		$question->setId(30);
		$question->setName('question name');

		\OCA\Forms\Service\microtime(1234567.89);

		$this->assertSame('Forms/unsubmitted/1234567.89/10 - Form 1/30 - question name',
			$this->formsService->getTemporaryUploadedFilePath($form, $question));
	}

	public function testGetQuestionsReturnsEmptyArrayWhenNoQuestions(): void {
		$this->questionMapper->method('findByForm')->willReturn([]);

		$result = $this->formsService->getQuestions(1);

		$this->assertEmpty($result);
	}

	public function testGetQuestionsWithVariousQuestionTypes(): void {
		$questionEntities = [
			$this->createQuestionEntity(['id' => 1, 'type' => 'text']),
			$this->createQuestionEntity(['id' => 2, 'type' => Constants::ANSWER_TYPE_FILE, 'extraSettings' => [
				'allowedFileTypes' => ['image', 'x-office/document'],
				'allowedFileExtensions' => ['pdf']
			]])
		];

		$this->questionMapper->method('findByForm')->willReturn($questionEntities);

		$result = $this->formsService->getQuestions(1);

		$this->assertCount(2, $result);
		$this->assertEquals('text', $result[0]['type']);
		$this->assertEquals(Constants::ANSWER_TYPE_FILE, $result[1]['type']);
		$this->assertEquals(['image/*', 'x-office/document', '.pdf'], $result[1]['accept']);
	}

	public function testGetQuestionsHandlesDoesNotExistException(): void {
		$this->questionMapper->method('findByForm')->willThrowException(new DoesNotExistException('test'));

		$result = $this->formsService->getQuestions(1);

		$this->assertEmpty($result);
	}

	public function testCompareDatePollSlotsOrdersByTimeThenId(): void {
		$this->assertSame(-1, $this->formsService->compareDatePollSlots('100', 2, '200', 1));
		$this->assertSame(1, $this->formsService->compareDatePollSlots('200', 1, '100', 2));
		$this->assertSame(-1, $this->formsService->compareDatePollSlots('100', 1, '100', 2));
	}

	private function createQuestionEntity(array $data): MockObject {
		$questionEntity = $this->createMock(Question::class);
		$questionEntity->method('read')->willReturn($data);
		return $questionEntity;
	}

	public static function dataGetPublicShareOfDisabledOwner(): array {
		return [
			'owner enabled' => [true, true, false],
			'owner disabled' => [true, false, true],
			'owner disabled, shares of disabled accounts not hidden' => [false, false, false],
			'owner not found' => [true, null, false],
		];
	}

	#[DataProvider('dataGetPublicShareOfDisabledOwner')]
	public function testGetPublicShareOfDisabledOwner(bool $hideDisabledUserShares, ?bool $ownerEnabled, bool $hidden): void {
		$form = new Form();
		$form->setOwnerId('owner');
		$share = new Share();
		$share->setFormId(42);

		$this->configService->method('getAllowPublicLink')->willReturn(true);
		$this->configService->method('getHideDisabledUserShares')->willReturn($hideDisabledUserShares);
		$this->shareMapper->method('findPublicShareByHash')->with('publicHash')->willReturn($share);
		$this->formMapper->method('findById')->with(42)->willReturn($form);
		$owner = null;
		if ($ownerEnabled !== null) {
			$owner = $this->createMock(IUser::class);
			$owner->method('isEnabled')->willReturn($ownerEnabled);
		}
		$this->userManager->method('get')->with('owner')->willReturn($owner);

		if ($hidden) {
			$this->expectException(DoesNotExistException::class);
		}

		$this->assertSame($share, $this->formsService->getPublicShare('publicHash'));
	}

	public static function dataLoadFormForSubmissionWithPublicLink(): array {
		return [
			'owner enabled' => [true],
			'owner disabled' => [false],
		];
	}

	#[DataProvider('dataLoadFormForSubmissionWithPublicLink')]
	public function testLoadFormForSubmissionWithPublicLink(bool $ownerEnabled): void {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('owner');
		$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);
		$form->setState(Constants::FORM_STATE_ACTIVE);
		$form->setExpires(0);
		$form->setOpens(0);
		$this->formMapper->method('findById')->with(42)->willReturn($form);

		$share = new Share();
		$share->setFormId(42);
		$share->setShareType(IShare::TYPE_LINK);
		$share->setShareWith('publicHash');
		$share->setPermissions([Constants::PERMISSION_SUBMIT]);
		$this->shareMapper->method('findPublicShareByHash')->with('publicHash')->willReturn($share);
		$this->shareMapper->method('findByForm')->with(42)->willReturn([$share]);

		$this->configService->method('getAllowPublicLink')->willReturn(true);
		$this->configService->method('getHideDisabledUserShares')->willReturn(true);
		$owner = $this->createMock(IUser::class);
		$owner->method('isEnabled')->willReturn($ownerEnabled);
		$this->userManager->method('get')->with('owner')->willReturn($owner);

		if (!$ownerEnabled) {
			$this->expectException(NoSuchFormException::class);
		}

		$this->assertSame($form, $this->formsService->loadFormForSubmission(42, 'publicHash'));
	}

	public function testTransferOwnership(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'oldOwner', 'lockedBy' => 'someone', 'lockedUntil' => 0]);
		$newOwner = $this->createMock(IUser::class);
		$newOwner->method('getUID')->willReturn('newOwner');

		$this->formMapper->expects($this->once())->method('update')->with($form);

		$this->formsService->transferOwnership($form, $newOwner);

		$this->assertSame('newOwner', $form->getOwnerId());
		$this->assertNull($form->getLockedBy());
		$this->assertNull($form->getLockedUntil());
	}

	public function testDeleteForm(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'owner']);

		$this->formMapper->expects($this->once())->method('deleteForm')->with($form);

		$this->formsService->deleteForm($form);
	}
}
