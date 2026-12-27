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
use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
use OCA\Forms\BackgroundJob\CleanUpFormAccessJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\FavoriteMapper;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormLabelMapper;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Option;
use OCA\Forms\Db\OptionMapper;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Db\Share;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Db\Submission;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Events\FormSubmittedEvent;
use OCA\Forms\Exception\NoSuchFormException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\ConfirmationEmailService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\MediaService;
use OCA\Forms\Service\UploadedFilesShareService;
use OCA\Forms\Tests\Unit\CorrelationIdsTrait;
use OCA\Forms\Tests\Unit\UserFolderMockTrait;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\BackgroundJob\IJobList;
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
use OCP\Search\ISearchQuery;
use OCP\Security\ISecureRandom;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class FormsServiceTest extends TestCase {
	use CorrelationIdsTrait;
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

	/** @var IJobList|MockObject */
	private $jobList;

	/** @var FavoriteMapper|MockObject */
	private $favoriteMapper;

	/** @var FormLabelMapper|MockObject */
	private $formLabelMapper;

	private AuditLogger&MockObject $auditLogger;
	private MediaService&MockObject $mediaService;
	private UploadedFilesShareService&MockObject $uploadedFilesShareService;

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
		$this->jobList = $this->createMock(IJobList::class);
		$this->favoriteMapper = $this->createMock(FavoriteMapper::class);
		$this->formLabelMapper = $this->createMock(FormLabelMapper::class);
		$this->auditLogger = $this->createMock(AuditLogger::class);
		$this->mediaService = $this->createMock(MediaService::class);
		$this->uploadedFilesShareService = $this->createMock(UploadedFilesShareService::class);
		$this->mediaService->method('withCurrentType')
			->willReturnCallback(static fn (array $media): array => str_ends_with($media['url'] ?? '', '/removed') ? [...$media, 'type' => null] : $media);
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
		$this->filePathHelper = new FilePathHelper($this->rootFolder, $this->filenameValidator, $this->circlesService, $this->createMock(\OCP\BackgroundJob\IJobList::class));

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
			$this->jobList,
			$this->favoriteMapper,
			$this->formLabelMapper,
			$this->auditLogger,
			$this->mediaService,
			$this->uploadedFilesShareService,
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
				$this->jobList,
				$this->favoriteMapper,
				$this->formLabelMapper,
				$this->auditLogger,
				$this->mediaService,
				$this->uploadedFilesShareService,
			])
			->getMock();
	}

	public function testCreateEmptyForm(): void {
		$this->secureRandom->method('generate')->willReturn('testHash');

		$form = $this->formsService->createEmptyForm('someUser');
		$this->assertNull($form->getId());
		$this->assertSame('someUser', $form->getOwnerId());
		$this->assertNull($form->getTeamId());
		$this->assertSame('testHash', $form->getHash());
		$this->assertSame('', $form->getTitle());
		$this->assertSame('', $form->getDescription());
		$this->assertSame(['permitAllUsers' => false, 'showToAllUsers' => false], $form->getAccess());
		$this->assertSame([false, false, false, false], [$form->getSubmitMultiple(), $form->getAllowEditSubmissions(), $form->getShowExpiration(), $form->getIsAnonymous()]);
		$this->assertSame([0, 0], [$form->getExpires(), $form->getOpens()]);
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
				'teamId' => null,
				'teamName' => null,
				'isOwner' => true,
				'canShare' => true,
				'canTrash' => true,
				'teamFolderPath' => null,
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
				'hasTeamFolder' => null,
				'submissionCount' => 123,
				'questions' => [
					[
						'id' => 1,
						'correlationId' => '01936b7e-0000-7000-8000-000000000001',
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
								'correlationId' => '01936b7e-0000-7000-8000-000000000011',
								'questionId' => 1,
								'text' => 'Option 1',
								'name' => '',
								'order' => null,
								'optionType' => null,
								'media' => null,
							],
							[
								'id' => 2,
								'correlationId' => '01936b7e-0000-7000-8000-000000000012',
								'questionId' => 1,
								'text' => 'Option 2',
								'name' => '',
								'order' => null,
								'optionType' => null,
								'media' => null,
							]
						],
						'accept' => [],
					],
					[
						'id' => 2,
						'correlationId' => '01936b7e-0000-7000-8000-000000000002',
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
						'createdBy' => null,
						'readOnlyAnswers' => null,
						'displayName' => 'Some User',
						'canEdit' => true,
					]
				],
				'submissionMessage' => null,
				'fileId' => null,
				'fileFormat' => null,
				'fileTechnicalKeys' => false,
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
				'shuffleQuestions' => false,
				'showProgressBar' => false,
				'headerImage' => null,
				'deletedAt' => null,
				'color' => null,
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
		$question1->setCorrelationId('01936b7e-0000-7000-8000-000000000001');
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
		$question2->setCorrelationId('01936b7e-0000-7000-8000-000000000002');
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
		$option1->setCorrelationId('01936b7e-0000-7000-8000-000000000011');
		$option1->setQuestionId(1);
		$option1->setText('Option 1');
		$option2 = new Option();
		$option2->setId(2);
		$option2->setCorrelationId('01936b7e-0000-7000-8000-000000000012');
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

		$this->shareMapper->expects($this->once())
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
				'ownerId' => 'currentUser',
				'ownerDisplayName' => 'currentUser',
				'shareTypes' => [],
				'access' => ['permitAllUsers' => false, 'showToAllUsers' => false],
				'teamId' => null,
				'teamName' => null,
				'isOwner' => true,
				'canShare' => true,
				'canTrash' => true,
				'expires' => 0,
				'opens' => 0,
				'lastUpdated' => 123456789,
				'permissions' => Constants::PERMISSION_ALL,
				'submissionCount' => 123,
				'partial' => true,
				'lockedBy' => null,
				'lockedUntil' => null,
				'favorite' => false,
				'labels' => [],
				'headerImage' => null,
				'deletedAt' => null,
				'color' => null,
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
			->method('countSubmissionsByForms')
			->with([42])
			->willReturn([42 => 123]);

		// Run the test
		$this->assertEquals($expected, $this->formsService->getPartialFormArrays([$form])[0]);
	}

	public static function dataGetPartialFormShared() {
		return [
			'onePartialOwnedForm' => [[
				'id' => 42,
				'hash' => 'abcdefg',
				'title' => 'Form 1',
				'ownerId' => 'otherUser',
				'ownerDisplayName' => 'otherUser',
				'shareTypes' => [],
				'teamId' => null,
				'teamName' => null,
				'isOwner' => false,
				'canShare' => false,
				'canTrash' => false,
				'expires' => 0,
				'opens' => 0,
				'lastUpdated' => 123456789,
				'permissions' => ['results', 'submit'],
				'submissionCount' => 123,
				'state' => 0,
				'partial' => true,
				'lockedBy' => null,
				'lockedUntil' => null,
				'favorite' => false,
				'labels' => [],
				'headerImage' => null,
				'deletedAt' => null,
				'color' => null,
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

		$this->shareMapper->expects($this->once())
			->method('findByForms')
			->with([42])
			->willReturn([42 => [$share]]);
		$this->shareMapper->expects($this->never())->method('findByForm');

		$this->submissionMapper->expects($this->once())
			->method('countSubmissionsByForms')
			->with([42])
			->willReturn([42 => 123]);

		// Run the test
		$this->assertEquals($expected, $this->formsService->getPartialFormArrays([$form])[0]);
	}

	/**
	 * Shared users without results permission get the count of their own
	 * submissions and the `results` permission appended once they submitted.
	 */
	public function testGetPartialFormSharedUserSubmissions() {
		$expected = [
			'id' => 42,
			'hash' => 'abcdefg',
			'title' => 'Form 1',
			'ownerId' => 'otherUser',
			'ownerDisplayName' => 'otherUser',
			'shareTypes' => [],
			'teamId' => null,
			'teamName' => null,
			'isOwner' => false,
			'canShare' => false,
			'canTrash' => false,
			'expires' => 0,
			'opens' => 0,
			'lastUpdated' => 123456789,
			'permissions' => ['submit', 'results'],
			'submissionCount' => 2,
			'state' => 0,
			'partial' => true,
			'lockedBy' => null,
			'lockedUntil' => null,
			'favorite' => false,
			'labels' => [],
			'headerImage' => null,
			'deletedAt' => null,
			'color' => null,
		];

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
		$share->setPermissions([Constants::PERMISSION_SUBMIT]);
		$share->setShareType(IShare::TYPE_USER);
		$share->setShareWith('currentUser');

		$this->shareMapper->expects($this->once())
			->method('findByForms')
			->with([42])
			->willReturn([42 => [$share]]);
		$this->shareMapper->expects($this->never())->method('findByForm');

		$this->submissionMapper->expects($this->exactly(2))
			->method('countSubmissionsByForms')
			->willReturnCallback(function (array $formIds, ?string $userId = null): array {
				if ($userId === null) {
					$this->assertSame([], $formIds);
					return [];
				}
				$this->assertSame([42], $formIds);
				$this->assertSame('currentUser', $userId);
				return [42 => 2];
			});

		$this->assertEquals($expected, $this->formsService->getPartialFormArrays([$form])[0]);
	}

	/**
	 * Submission counts for multiple forms are fetched with a single query per
	 * permission bucket instead of one query per form.
	 */
	public function testGetPartialFormArraysCountsInBulk() {
		$ownedForm = new Form();
		$ownedForm->setId(42);
		$ownedForm->setState(0);
		$ownedForm->setHash('abcdefg');
		$ownedForm->setTitle('Form 1');
		$ownedForm->setOwnerId('currentUser');
		$ownedForm->setExpires(0);
		$ownedForm->setOpens(0);
		$ownedForm->setLastUpdated(123456789);

		$sharedForm = new Form();
		$sharedForm->setId(43);
		$sharedForm->setState(0);
		$sharedForm->setHash('hijklmn');
		$sharedForm->setTitle('Form 2');
		$sharedForm->setOwnerId('otherUser');
		$sharedForm->setExpires(0);
		$sharedForm->setOpens(0);
		$sharedForm->setLastUpdated(123456789);

		$share = new Share();
		$share->setFormId(43);
		$share->setPermissions([Constants::PERMISSION_SUBMIT]);
		$share->setShareType(IShare::TYPE_USER);
		$share->setShareWith('currentUser');

		$this->shareMapper->expects($this->once())
			->method('findShareTypesByForms')
			->with([42])
			->willReturn([42 => [IShare::TYPE_GROUP, IShare::TYPE_LINK]]);
		$this->shareMapper->expects($this->once())
			->method('findByForms')
			->with([43])
			->willReturn([43 => [$share]]);
		$this->userManager->method('getDisplayName')
			->willReturnMap([['otherUser', 'Other User']]);
		$this->shareMapper->expects($this->never())->method('findByForm');

		$this->favoriteMapper->expects($this->once())
			->method('findFormIdsByUser')
			->with('currentUser')
			->willReturn([43]);
		$this->formLabelMapper->expects($this->once())
			->method('findLabelIdsByUser')
			->with('currentUser')
			->willReturn([43 => [5, 7]]);

		$this->submissionMapper->expects($this->exactly(2))
			->method('countSubmissionsByForms')
			->willReturnCallback(function (array $formIds, ?string $userId = null): array {
				if ($userId === null) {
					$this->assertSame([42], $formIds);
					return [42 => 7];
				}
				$this->assertSame('currentUser', $userId);
				$this->assertSame([43], $formIds);
				return [];
			});

		$expected = [
			[
				'id' => 42,
				'hash' => 'abcdefg',
				'title' => 'Form 1',
				'ownerId' => 'currentUser',
				'ownerDisplayName' => 'currentUser',
				'shareTypes' => [IShare::TYPE_GROUP, IShare::TYPE_LINK],
				'access' => ['permitAllUsers' => false, 'showToAllUsers' => false],
				'teamId' => null,
				'teamName' => null,
				'isOwner' => true,
				'canShare' => true,
				'canTrash' => true,
				'expires' => 0,
				'opens' => 0,
				'lastUpdated' => 123456789,
				'permissions' => Constants::PERMISSION_ALL,
				'partial' => true,
				'state' => 0,
				'lockedBy' => null,
				'lockedUntil' => null,
				'favorite' => false,
				'labels' => [],
				'submissionCount' => 7,
				'headerImage' => null,
				'deletedAt' => null,
				'color' => null,
			],
			[
				'id' => 43,
				'hash' => 'hijklmn',
				'title' => 'Form 2',
				'ownerId' => 'otherUser',
				'ownerDisplayName' => 'Other User',
				'shareTypes' => [],
				'teamId' => null,
				'teamName' => null,
				'isOwner' => false,
				'canShare' => false,
				'canTrash' => false,
				'expires' => 0,
				'opens' => 0,
				'lastUpdated' => 123456789,
				'permissions' => ['submit'],
				'partial' => true,
				'state' => 0,
				'lockedBy' => null,
				'lockedUntil' => null,
				'favorite' => true,
				'labels' => [5, 7],
				'headerImage' => null,
				'deletedAt' => null,
				'color' => null,
			],
		];

		$this->assertEquals($expected, $this->formsService->getPartialFormArrays([$ownedForm, $sharedForm]));
	}

	public function testGetPartialFormArraysPermitAllWithoutShares() {
		$form = new Form();
		$form->setId(44);
		$form->setState(0);
		$form->setHash('opqrstu');
		$form->setTitle('Form 3');
		$form->setOwnerId('otherUser');
		$form->setExpires(0);
		$form->setOpens(0);
		$form->setLastUpdated(123456789);
		$form->setAccess(['permitAllUsers' => true, 'showToAllUsers' => false]);

		$this->configService->method('getAllowPermitAll')->willReturn(true);
		$this->shareMapper->expects($this->once())
			->method('findByForms')
			->with([44])
			->willReturn([]);
		$this->shareMapper->expects($this->never())->method('findByForm');
		$this->submissionMapper->method('countSubmissionsByForms')->willReturn([]);

		$this->assertSame(['submit'], $this->formsService->getPartialFormArrays([$form])[0]['permissions']);
	}

	/** @return array<string, array{?int, string, string, list<string>, bool, bool}> level in the team, stored owner, creator, permissions, whether the user has the rights of the owner and may share */
	public static function dataTeamRoles(): array {
		return [
			'owner' => [9, 'currentUser', 'other', Constants::PERMISSION_ALL, true, true],
			'admin' => [8, 'other', 'other', Constants::PERMISSION_ALL, true, true],
			'moderator' => [4, 'other', 'other', Constants::PERMISSION_ALL, false, true],
			'member' => [1, 'other', 'other', Constants::PERMISSIONS_TEAM_MEMBER, false, true],
			'member who created the form' => [1, 'other', 'currentUser', Constants::PERMISSIONS_TEAM_MEMBER, false, true],
			'no member' => [0, 'other', 'other', [], false, false],
			'creator who left' => [0, 'other', 'currentUser', [], false, false],
			'stored owner who left' => [0, 'currentUser', 'currentUser', [], false, false],
			'unknown level' => [null, 'other', 'currentUser', [], false, false],
			'stored owner with unknown level' => [null, 'currentUser', 'other', Constants::PERMISSION_ALL, true, true],
		];
	}

	private function createTeamForm(string $ownerId, ?string $createdBy): Form {
		return Form::fromParams(['id' => 42, 'ownerId' => $ownerId, 'teamId' => 'team1', 'createdBy' => $createdBy, 'accessEnum' => Constants::FORM_ACCESS_NOPUBLICSHARE]);
	}

	#[DataProvider('dataTeamRoles')]
	public function testRolesOnATeamForm(?int $level, string $ownerId, string $createdBy, array $permissions, bool $isOwner, bool $canShare): void {
		$this->circlesService->method('getUserLevel')->with('team1', 'currentUser')->willReturn($level);
		$this->shareMapper->method('findByForm')->willReturn([]);
		$form = $this->createTeamForm($ownerId, $createdBy);

		$this->assertSame($permissions, $this->formsService->getPermissions($form));
		$this->assertSame($isOwner, $this->formsService->isFormOwner($form));
		$this->assertSame($canShare, $this->formsService->canShareForm($form));
		$this->assertSame($isOwner || ($level >= 1 && $createdBy === 'currentUser'), $this->formsService->canTrashForm($form));
		$expectedAccess = $isOwner || $level >= 1 ? true : ($level === null ? null : false);
		$this->assertSame($expectedAccess, $this->formsService->checkUserAccess($form, 'currentUser'));

		foreach (['currentUser' => $canShare, 'other' => $isOwner] as $creator => $canEdit) {
			$share = Share::fromParams(['formId' => 42, 'shareType' => IShare::TYPE_USER, 'shareWith' => 'someone', 'createdBy' => $creator]);
			$this->assertSame($canEdit, $this->formsService->canEditShare($form, $share), 'share of ' . $creator);
		}
		$orphan = Share::fromParams(['formId' => 42, 'shareType' => IShare::TYPE_USER, 'shareWith' => 'someone']);
		$this->assertSame($isOwner, $this->formsService->canEditShare($form, $orphan));
		$teamShare = Share::fromParams(['formId' => 42, 'shareType' => IShare::TYPE_CIRCLE, 'shareWith' => 'team1', 'createdBy' => 'currentUser']);
		$this->assertFalse($this->formsService->canEditShare($form, $teamShare));
	}

	public static function dataFormerCreators(): array {
		$of = static fn (bool $isFormer, ?string $name = null): array => ['createdByFormerMember' => $isFormer, 'creatorDisplayName' => $name];
		return [
			'member' => [8, 'team1', 'user', 'member', $of(false)],
			'left the team' => [8, 'team1', 'user', 'left', $of(true, 'Name of left')],
			'unknown membership' => [8, 'team1', 'user', 'unknown', $of(false)],
			'deleted account' => [8, 'team1', 'user', null, $of(true)],
			'share with the team itself' => [8, 'team1', 'team1', null, $of(false)],
			'current user is no admin' => [4, 'team1', 'user', 'left', []],
			'personal form' => [8, null, 'user', null, []],
		];
	}

	#[DataProvider('dataFormerCreators')]
	public function testOwnerAndAdminsSeeSharesOfFormerMembers(int $level, ?string $teamId, string $shareWith, ?string $creator, array $expected): void {
		$levels = ['currentUser' => $level, 'member' => 1, 'left' => 0, 'unknown' => null];
		$this->circlesService->method('getUserLevel')->willReturnCallback(static fn (string $teamId, string $userId): ?int => $levels[$userId]);
		$this->userManager->method('getDisplayName')->willReturnCallback(static fn (string $userId): string => 'Name of ' . $userId);
		$form = Form::fromParams(['id' => 42, 'ownerId' => 'currentUser', 'teamId' => $teamId]);
		$share = Share::fromParams(['id' => 1, 'formId' => 42, 'shareType' => $shareWith === 'team1' ? IShare::TYPE_CIRCLE : IShare::TYPE_USER, 'shareWith' => $shareWith, 'createdBy' => $creator]);

		$shares = self::invokePrivate($this->formsService, 'getSharesWithEditState', [$form, [$share]]);

		$this->assertSame($expected, array_intersect_key($shares[0], ['createdByFormerMember' => 1, 'creatorDisplayName' => 1]));
	}

	public function testAShareWithAnotherTeamOfATeamFormCanBeChanged(): void {
		$this->circlesService->method('getUserLevel')->willReturn(9);
		$share = Share::fromParams(['formId' => 42, 'shareType' => IShare::TYPE_CIRCLE, 'shareWith' => 'team2']);
		$this->assertTrue($this->formsService->canEditShare($this->createTeamForm('other', null), $share));
	}

	public function testAnEditorOfATeamFormOutsideTheTeamCannotShareIt(): void {
		$this->circlesService->method('getUserLevel')->willReturn(0);
		$share = Share::fromParams(['formId' => 42, 'shareType' => IShare::TYPE_USER, 'shareWith' => 'currentUser', 'permissionsJson' => '["submit","edit"]']);
		$this->shareMapper->method('findByForm')->willReturn([$share]);
		$form = $this->createTeamForm('other', null);
		$this->formMapper->method('findById')->willReturn($form);

		$this->assertSame($form, $this->formsService->getFormIfAllowed(42, Constants::PERMISSION_EDIT));
		$this->expectException(NoSuchFormException::class);
		$this->formsService->getFormIfAllowed(42, Constants::FORM_ACTION_SHARE);
	}

	public static function dataFormActions(): array {
		return [
			[Constants::FORM_ACTION_SHARE, 1, 'other', true],
			[Constants::FORM_ACTION_TRASH, 1, 'other', false],
			[Constants::FORM_ACTION_TRASH, 1, 'currentUser', true],
			['all', 1, 'currentUser', false],
			['all', 4, 'other', false],
			['all', 8, 'other', true],
		];
	}

	#[DataProvider('dataFormActions')]
	public function testGetFormIfAllowedChecksTheActionOnATeamForm(string $action, int $level, string $createdBy, bool $allowed): void {
		$this->circlesService->method('getUserLevel')->willReturn($level);
		$form = $this->createTeamForm('other', $createdBy);
		$this->formMapper->method('findById')->willReturn($form);
		if (!$allowed) {
			$this->expectException(NoSuchFormException::class);
		}
		$this->assertSame($form, $this->formsService->getFormIfAllowed(42, $action));
	}

	public static function dataTeamFormWithoutTeamFolder(): array {
		return [
			'file question' => [Constants::ANSWER_TYPE_FILE, true],
			'no file question' => [Constants::ANSWER_TYPE_SHORT, false],
		];
	}

	#[DataProvider('dataTeamFormWithoutTeamFolder')]
	public function testATeamFormThatCannotStoreFilesIsClosed(string $type, bool $closed): void {
		$this->questionMapper->method('findFormIdsWithType')->with([42], Constants::ANSWER_TYPE_FILE)->willReturn($type === Constants::ANSWER_TYPE_FILE ? [42] : []);
		$this->rootFolder->expects($this->never())->method('getUserFolder');
		$form = Form::fromParams(['id' => 42, 'ownerId' => 'other', 'teamId' => 'team1', 'state' => Constants::FORM_STATE_ACTIVE, 'expires' => 0]);

		$this->assertSame($closed, $this->formsService->hasFormExpired($form));
	}

	public function testFindExpiredFormIdsQueriesTheQuestionsOnce(): void {
		$create = static fn (int $id, ?string $teamId, int $state): Form => Form::fromParams(['id' => $id, 'ownerId' => 'other', 'teamId' => $teamId, 'state' => $state, 'expires' => 0]);
		$this->questionMapper->expects($this->once())->method('findFormIdsWithType')->with([2, 3], Constants::ANSWER_TYPE_FILE)->willReturn([3]);

		$this->assertSame([1, 3], $this->formsService->findExpiredFormIds([
			$create(1, 'team1', Constants::FORM_STATE_CLOSED),
			$create(2, 'team1', Constants::FORM_STATE_ACTIVE),
			$create(3, 'team1', Constants::FORM_STATE_ACTIVE),
			$create(4, null, Constants::FORM_STATE_ACTIVE),
		]));
	}

	public function testUnlinkFileOfRevokedShareKeepsTheFileOfATeamForm(): void {
		$form = Form::fromParams(['id' => 42, 'ownerId' => 'other', 'teamId' => 'team1', 'fileId' => 100, 'fileFormat' => 'csv']);
		$this->rootFolder->expects($this->never())->method('getUserFolder');

		$this->formsService->unlinkFileOfRevokedShare($form, Share::fromParams(['formId' => 42, 'shareType' => IShare::TYPE_USER, 'shareWith' => 'user1']));

		$this->assertSame(100, $form->getFileId());
	}

	public function testPersonalFormsDoNotAskForATeam(): void {
		$this->circlesService->expects($this->never())->method('getUserLevel');
		$form = Form::fromParams(['id' => 42, 'ownerId' => 'currentUser', 'accessEnum' => 0]);
		$this->assertSame(Constants::PERMISSION_ALL, $this->formsService->getPermissions($form));
		$this->assertTrue($this->formsService->canTrashForm($form));
	}

	#[TestWith([[Constants::PERMISSION_SUBMIT], null])]
	#[TestWith([[Constants::PERMISSION_RESULTS], false])]
	#[TestWith([[Constants::PERMISSION_EDIT], false])]
	#[TestWith([[Constants::PERMISSION_EDIT], null, false])]
	public function testTheTeamFolderIsOnlyLookedUpForThoseWhoUseIt(array $permissions, ?bool $expected, bool $isWithoutTeamFolder = true): void {
		$form = Form::fromParams(['id' => 42, 'ownerId' => 'someUser', 'teamId' => 'team1', 'accessEnum' => 0]);
		$this->circlesService->method('isWithoutTeamFolder')->willReturn($isWithoutTeamFolder);
		$this->circlesService->expects($permissions === [Constants::PERMISSION_SUBMIT] ? $this->never() : $this->once())->method('getTeamFolder');

		$info = (new \ReflectionMethod(FormsService::class, 'getTeamFolderInfo'))->invoke($this->formsService, $form, $permissions);

		$this->assertSame(['hasTeamFolder' => $expected, 'teamFolderPath' => null], $info);
	}

	#[TestWith([true, '/Shared/Marketing'])]
	#[TestWith([false, null])]
	public function testTheTeamFolderIsGivenAsTheCurrentUserHasIt(bool $hasAccess, ?string $expected): void {
		$storageFolder = $this->createMock(Folder::class);
		$storageFolder->method('getId')->willReturn(70);
		$storageFolder->method('getPath')->willReturn('/teamOwner/files/Marketing');
		$filePathHelper = $this->createMock(FilePathHelper::class);
		$filePathHelper->method('getStorageFolder')->willReturn($storageFolder);
		$teamFolder = $this->createMock(Folder::class);
		$teamFolder->method('getPath')->willReturn('/currentUser/files/Shared/Marketing');
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('getFirstNodeById')->with(70)->willReturn($hasAccess ? $teamFolder : null);
		$userFolder->method('getRelativePath')->with('/currentUser/files/Shared/Marketing')->willReturn('/Shared/Marketing');
		$this->rootFolder->method('getUserFolder')->with('currentUser')->willReturn($userFolder);
		$currentUser = $this->createMock(IUser::class);
		$currentUser->method('getUID')->willReturn('currentUser');
		$service = (new \ReflectionClass(FormsService::class))->newInstanceWithoutConstructor();
		foreach (['filePathHelper' => $filePathHelper, 'rootFolder' => $this->rootFolder, 'currentUser' => $currentUser] as $name => $value) {
			(new \ReflectionProperty(FormsService::class, $name))->setValue($service, $value);
		}
		$form = Form::fromParams(['id' => 42, 'ownerId' => 'teamOwner', 'teamId' => 'team1', 'accessEnum' => 0]);

		$info = (new \ReflectionMethod(FormsService::class, 'getTeamFolderInfo'))->invoke($service, $form, [Constants::PERMISSION_EDIT]);

		$this->assertSame(['hasTeamFolder' => true, 'teamFolderPath' => $expected], $info);
	}

	public function testGetPublicFormLeavesTheTeamOut(): void {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('someUser');
		$form->setTeamId('team1');
		$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);

		$this->assertSame('team1', $this->formsService->getForm($form)['teamId']);
		$publicForm = $this->formsService->getPublicForm($form);
		foreach (['teamId', 'teamName', 'isOwner', 'canShare', 'canTrash', 'hasTeamFolder', 'teamFolderPath'] as $key) {
			$this->assertArrayNotHasKey($key, $publicForm);
		}
	}

	public function testGetPublicFormDoesNotLookUpTheLinkedFile(): void {
		$form = Form::fromParams(['id' => 42, 'ownerId' => 'someUser', 'fileId' => 7, 'fileFormat' => 'csv']);
		$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);
		$this->rootFolder->expects($this->never())->method('getUserFolder');

		$this->assertArrayNotHasKey('filePath', $this->formsService->getPublicForm($form));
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
				'shuffleQuestions' => false,
				'showProgressBar' => false,
				'headerImage' => null,
				'deletedAt' => null,
				'color' => null,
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

		$this->userManager->expects($this->never())
			->method('get');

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

		$this->shareMapper->expects($this->once())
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

	public function testGetPermissionsIgnoresSharesOfOtherForms() {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('someOtherUser');
		$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);

		$share = new Share();
		$share->setId(1);
		$share->setFormId(43);
		$share->setShareType(IShare::TYPE_USER);
		$share->setShareWith('currentUser');
		$share->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]);

		$this->shareMapper->expects($this->never())
			->method('findByForm');

		$this->assertEquals([], $this->formsService->getPermissions($form, [$share]));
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
			$this->jobList,
			$this->favoriteMapper,
			$this->formLabelMapper,
			$this->auditLogger,
			$this->mediaService,
			$this->uploadedFilesShareService,
		);

		$form = new Form();
		$form->setId(42);

		$this->assertEquals([], $formsService->getPermissions($form));
	}

	public function testGetPartialFormArrays_NotLoggedIn(): void {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);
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
			$this->jobList,
			$this->favoriteMapper,
			$this->formLabelMapper,
			$this->auditLogger,
			$this->mediaService,
			$this->uploadedFilesShareService,
		);
		$this->favoriteMapper->expects($this->never())->method('findFormIdsByUser');
		$this->formLabelMapper->expects($this->never())->method('findLabelIdsByUser');
		$this->submissionMapper->method('countSubmissionsByForms')->willReturn([]);

		$result = $formsService->getPartialFormArrays([self::formOf(42, 'someUser')]);

		$this->assertFalse($result[0]['favorite']);
		$this->assertSame([], $result[0]['labels']);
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
			$this->jobList,
			$this->favoriteMapper,
			$this->formLabelMapper,
			$this->auditLogger,
			$this->mediaService,
			$this->uploadedFilesShareService,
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
			$this->jobList,
			$this->favoriteMapper,
			$this->formLabelMapper,
			$this->auditLogger,
			$this->mediaService,
			$this->uploadedFilesShareService,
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

	public function testGetSharedFormsChecksExpiredFormsInBulk(): void {
		$forms = [];
		foreach ([1 => 0, 2 => 1, 3 => 1, 4 => 1, 5 => 1] as $id => $expired) {
			$form = new Form();
			$form->setId($id);
			$form->setOwnerId('otherUser');
			$form->setState(0);
			$form->setExpires($expired ? 1 : 0);
			$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);
			$forms[$id] = $form;
		}
		$resultsShare = new Share();
		$resultsShare->setFormId(3);
		$resultsShare->setShareType(IShare::TYPE_USER);
		$resultsShare->setShareWith('currentUser');
		$resultsShare->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]);
		$submitShare = new Share();
		$submitShare->setFormId(4);
		$submitShare->setShareType(IShare::TYPE_USER);
		$submitShare->setShareWith('currentUser');
		$submitShare->setPermissions([Constants::PERMISSION_SUBMIT]);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('currentUser');
		$this->groupManager->method('getUserGroupIds')->willReturn([]);
		$this->circlesService->method('getUserTeamIds')->willReturn([]);
		$this->formMapper->method('findSharedForms')->willReturn($forms);
		$this->submissionMapper->expects($this->once())
			->method('countSubmissionsByForms')
			->with([2, 3, 4, 5], 'currentUser')
			->willReturn([2 => 1]);
		$this->submissionMapper->expects($this->never())->method('countSubmissions');
		$this->shareMapper->expects($this->once())
			->method('findByForms')
			->with([2, 3, 4, 5])
			->willReturn([3 => [$resultsShare], 4 => [$submitShare]]);
		$this->shareMapper->expects($this->never())->method('findByForm');

		$this->assertSame([1 => $forms[1], 2 => $forms[2], 3 => $forms[3]], $this->formsService->getSharedForms($user));
	}

	public function testGetSharedFormsWithoutExpiredForms(): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('otherUser');
		$form->setState(0);
		$form->setExpires(0);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('currentUser');
		$this->formMapper->method('findSharedForms')->willReturn([$form]);
		$this->submissionMapper->expects($this->never())->method('countSubmissionsByForms');
		$this->shareMapper->expects($this->never())->method('findByForms');

		$this->assertSame([$form], $this->formsService->getSharedForms($user));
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
		$share->setFormId(42);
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
			$this->jobList,
			$this->favoriteMapper,
			$this->formLabelMapper,
			$this->auditLogger,
			$this->mediaService,
			$this->uploadedFilesShareService,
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

	private static function formOf(int $id, string $ownerId, bool $permitAllUsers = false): Form {
		$form = new Form();
		$form->setId($id);
		$form->setOwnerId($ownerId);
		$form->setState(Constants::FORM_STATE_ACTIVE);
		$form->setExpires(0);
		$form->setAccess([
			'permitAllUsers' => $permitAllUsers,
			'showToAllUsers' => false,
		]);
		return $form;
	}

	private static function shareOf(int $shareType, string $shareWith): Share {
		$share = new Share();
		$share->setShareType($shareType);
		$share->setShareWith($shareWith);
		return $share;
	}

	public static function dataUserHasAccess(): array {
		return [
			'owner' => ['someUser', false, [], null, null, true],
			'all users permitted' => ['otherUser', true, [], null, null, true],
			'user share' => ['otherUser', false, [[IShare::TYPE_USER, 'someUser']], null, null, true],
			'group member' => ['otherUser', false, [[IShare::TYPE_GROUP, 'group']], true, null, true],
			'removed from group' => ['otherUser', false, [[IShare::TYPE_GROUP, 'group']], false, null, false],
			'team member' => ['otherUser', false, [[IShare::TYPE_CIRCLE, 'team']], null, true, true],
			'removed from team' => ['otherUser', false, [[IShare::TYPE_CIRCLE, 'team']], null, false, false],
			'team membership unknown' => ['otherUser', false, [[IShare::TYPE_CIRCLE, 'team']], null, null, null],
			'no share' => ['otherUser', false, [], null, null, false],
			'link share' => ['otherUser', false, [[IShare::TYPE_LINK, 'hash']], null, null, false],
		];
	}

	#[DataProvider('dataUserHasAccess')]
	public function testUserHasAccess(string $ownerId, bool $permitAllUsers, array $shares, ?bool $inGroup, ?bool $inTeam, ?bool $expected): void {
		$form = self::formOf(42, $ownerId, $permitAllUsers);
		$this->configService->method('getAllowPermitAll')->willReturn(true);
		$this->shareMapper->method('findByForm')
			->with(42)
			->willReturn(array_map(fn (array $share) => self::shareOf(...$share), $shares));
		$this->groupManager->method('isInGroup')->with('someUser', 'group')->willReturn((bool)$inGroup);
		$this->circlesService->method('checkUserInCircle')->with('team', 'someUser')->willReturn($inTeam);

		$this->assertSame($expected, $this->formsService->checkUserAccess($form, 'someUser'));
	}

	public function testUserHasAccess_GivenShares(): void {
		$this->shareMapper->expects($this->never())->method('findByForm');

		$this->assertTrue($this->formsService->checkUserAccess(
			self::formOf(42, 'otherUser'),
			'someUser',
			[self::shareOf(IShare::TYPE_USER, 'someUser')],
		));
	}

	public function testUserHasAccess_TeamUnknownButShared(): void {
		$this->shareMapper->expects($this->once())
			->method('findByForm')
			->willReturn([
				self::shareOf(IShare::TYPE_CIRCLE, 'team'),
				self::shareOf(IShare::TYPE_USER, 'someUser'),
			]);
		$this->circlesService->method('checkUserInCircle')->willReturn(null);

		$this->assertTrue($this->formsService->checkUserAccess(self::formOf(42, 'otherUser'), 'someUser'));
	}

	public function testUserHasAccess_PermitAllNotAllowed(): void {
		$this->configService->method('getAllowPermitAll')->willReturn(false);
		$this->shareMapper->method('findByForm')->willReturn([]);

		$this->assertNull($this->formsService->checkUserAccess(self::formOf(42, 'otherUser', true), 'someUser'));
	}

	public function testMembersSeeExpiredFormsOfTheirTeam(): void {
		$form = self::formOf(1, 'otherUser');
		$form->setTeamId('team1');
		$form->setExpires(1);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('currentUser');
		$this->circlesService->method('getUserLevel')->with('team1', 'currentUser')->willReturn(1);
		$this->formMapper->method('findSharedForms')->willReturn([$form]);
		$this->submissionMapper->expects($this->never())->method('countSubmissionsByForms');

		$this->assertSame([$form], $this->formsService->getSharedForms($user));
	}

	/**
	 * Team "admins" gives the current user level 8, team "members" level 1; form 3 was created by the current user
	 *
	 * @return list<Form>
	 */
	private function formsOfTeams(): array {
		$this->circlesService->method('getUserTeamIds')->with('currentUser')->willReturn(['admins', 'members']);
		$this->circlesService->method('getUserLevel')->willReturnCallback(static fn (string $teamId): int => $teamId === 'admins' ? 8 : 1);
		$forms = [self::formOf(1, 'otherUser'), self::formOf(2, 'otherUser'), self::formOf(3, 'otherUser')];
		$forms[0]->setTeamId('admins');
		$forms[1]->setTeamId('members');
		$forms[2]->setTeamId('members');
		$forms[2]->setCreatedBy('currentUser');
		return $forms;
	}

	private static function idsOf(array $forms): array {
		return array_values(array_map(static fn (Form $form): int => $form->getId(), $forms));
	}

	public function testListsTeamFormsByTheRoleInTheTeam(): void {
		$forms = $this->formsOfTeams();
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('currentUser');
		$this->formMapper->expects($this->once())->method('findAllByOwnerId')
			->with('currentUser', null, false, ['admins'])->willReturn([...$forms, self::formOf(4, 'currentUser')]);
		$this->formMapper->method('findSharedForms')->willReturn($forms);

		$this->assertSame([1, 4], self::idsOf($this->formsService->getOwnedForms($user)));
		$this->assertSame([2, 3], self::idsOf($this->formsService->getSharedForms($user)));
	}

	public function testTrashHasTheTeamFormsTheUserMayRestore(): void {
		$this->configService->method('getTrashRetentionDays')->willReturn(30);
		$this->formMapper->expects($this->once())->method('findTrashedByOwnerId')
			->with('currentUser', $this->callback(static fn (int $notBefore): bool => abs(time() - 30 * 86400 - $notBefore) <= 5), ['admins', 'members'])
			->willReturn([...$this->formsOfTeams(), self::formOf(4, 'currentUser')]);

		$this->assertSame([1, 3, 4], self::idsOf($this->formsService->getTrashedForms()));
	}

	public function testSearchFindsATeamFormOnce(): void {
		$forms = $this->formsOfTeams();
		$query = $this->createMock(ISearchQuery::class);
		$query->method('getTerm')->willReturn('Survey');
		$this->formMapper->method('findAllByOwnerId')->with('currentUser', 'Survey')->willReturn($forms);
		$this->formMapper->method('findSharedForms')->willReturn($forms);

		$this->assertSame([1, 2, 3], self::idsOf($this->formsService->search($query)));
	}

	public function testIsFormListed_Owned(): void {
		$this->formMapper->expects($this->never())->method('findSharedForms');

		$this->assertTrue($this->formsService->isFormListed(self::formOf(42, 'currentUser')));
	}

	public function testIsFormListed_Shared(): void {
		$this->formMapper->method('findSharedForms')->willReturn([self::formOf(41, 'otherUser'), self::formOf(42, 'otherUser')]);

		$this->assertTrue($this->formsService->isFormListed(self::formOf(42, 'otherUser')));
	}

	public function testIsFormListed_PermittedButNotShown(): void {
		$this->formMapper->method('findSharedForms')->willReturn([self::formOf(41, 'otherUser')]);

		$this->assertFalse($this->formsService->isFormListed(self::formOf(42, 'otherUser', true)));
	}

	public function testRemoveFormFavoritesAndLabelsWithoutAccess(): void {
		$form = self::formOf(42, 'owner');
		$this->favoriteMapper->expects($this->once())
			->method('findUserIdsByForm')
			->with(42)
			->willReturn(['owner', 'member', 'former']);
		$this->formLabelMapper->expects($this->once())
			->method('findUserIdsByForm')
			->with(42)
			->willReturn(['member', 'labeller']);
		$this->shareMapper->expects($this->once())
			->method('findByForm')
			->with(42)
			->willReturn([self::shareOf(IShare::TYPE_GROUP, 'group')]);
		$this->groupManager->method('isInGroup')
			->willReturnCallback(fn (string $userId) => $userId === 'member');

		$this->favoriteMapper->expects($this->once())
			->method('deleteByFormAndUsers')
			->with(42, ['former', 'labeller']);
		$this->formLabelMapper->expects($this->once())
			->method('deleteByFormAndUsers')
			->with(42, ['former', 'labeller']);

		$this->formsService->removeFormFavoritesAndLabelsWithoutAccess($form, null, null, true);
	}

	public function testRemoveFormFavoritesAndLabelsWithoutAccess_RemovedLinkShare(): void {
		$this->favoriteMapper->method('findUserIdsByForm')->willReturn(['member']);
		$this->formLabelMapper->method('findUserIdsByForm')->willReturn([]);
		$this->shareMapper->expects($this->never())->method('findByForm');
		$this->favoriteMapper->expects($this->never())->method('deleteByFormAndUsers');
		$this->jobList->expects($this->never())->method('add');

		$this->formsService->removeFormFavoritesAndLabelsWithoutAccess(self::formOf(42, 'owner'), self::shareOf(IShare::TYPE_LINK, 'hash'));
	}

	public function testRemoveFormFavoritesAndLabelsWithoutAccess_RemovedUserShare(): void {
		$this->favoriteMapper->method('findUserIdsByForm')->willReturn(['former', 'other']);
		$this->formLabelMapper->method('findUserIdsByForm')->willReturn(['other']);
		$this->shareMapper->method('findByForm')->willReturn([]);
		$this->favoriteMapper->expects($this->once())
			->method('deleteByFormAndUsers')
			->with(42, ['former']);
		$this->formLabelMapper->expects($this->once())
			->method('deleteByFormAndUsers')
			->with(42, ['former']);

		$this->formsService->removeFormFavoritesAndLabelsWithoutAccess(self::formOf(42, 'owner'), self::shareOf(IShare::TYPE_USER, 'former'), null, true);
	}

	public function testRemoveFormFavoritesAndLabelsWithoutAccess_TransferredForm(): void {
		$this->favoriteMapper->method('findUserIdsByForm')->willReturn(['former', 'other']);
		$this->formLabelMapper->method('findUserIdsByForm')->willReturn(['other']);
		$this->shareMapper->method('findByForm')->willReturn([]);
		$this->favoriteMapper->expects($this->once())
			->method('deleteByFormAndUsers')
			->with(42, ['former']);
		$this->formLabelMapper->expects($this->once())
			->method('deleteByFormAndUsers')
			->with(42, ['former']);

		$this->formsService->removeFormFavoritesAndLabelsWithoutAccess(self::formOf(42, 'owner'), null, 'former', true);
	}

	public function testRemoveFormFavoritesAndLabelsWithoutAccess_ErrorLogged(): void {
		$this->favoriteMapper->method('findUserIdsByForm')->willThrowException(new \RuntimeException('database gone'));
		$this->logger->expects($this->once())->method('error');

		$this->formsService->removeFormFavoritesAndLabelsWithoutAccess(self::formOf(42, 'owner'));
	}

	public function testRemoveFormFavoritesAndLabelsWithoutAccess_Queued(): void {
		$this->favoriteMapper->method('findUserIdsByForm')->willReturn(['member']);
		$this->formLabelMapper->method('findUserIdsByForm')->willReturn(['labeller']);
		$this->shareMapper->expects($this->never())->method('findByForm');
		$this->favoriteMapper->expects($this->never())->method('deleteByFormAndUsers');
		$this->formLabelMapper->expects($this->never())->method('deleteByFormAndUsers');
		$this->jobList->expects($this->once())
			->method('add')
			->with(CleanUpFormAccessJob::class, ['formId' => 42, 'shareType' => IShare::TYPE_GROUP, 'shareWith' => 'group', 'userId' => null]);

		$this->formsService->removeFormFavoritesAndLabelsWithoutAccess(self::formOf(42, 'owner'), self::shareOf(IShare::TYPE_GROUP, 'group'));
	}

	public function testRemoveFormFavoritesAndLabelsWithoutAccess_NoRows(): void {
		$this->favoriteMapper->method('findUserIdsByForm')->willReturn([]);
		$this->formLabelMapper->method('findUserIdsByForm')->willReturn([]);
		$this->shareMapper->expects($this->never())->method('findByForm');
		$this->favoriteMapper->expects($this->never())->method('deleteByFormAndUsers');
		$this->formLabelMapper->expects($this->never())->method('deleteByFormAndUsers');
		$this->jobList->expects($this->never())->method('add');

		$this->formsService->removeFormFavoritesAndLabelsWithoutAccess(self::formOf(42, 'owner'));
	}

	public function testRemoveFavoritesAndLabelsWithoutAccess(): void {
		$this->favoriteMapper->method('filterFormIds')->with([40, 41, 42])->willReturn([42]);
		$this->formLabelMapper->method('filterFormIds')->with([40, 41, 42])->willReturn([41, 42]);
		$this->formMapper->method('findById')
			->willReturnCallback(fn (int $id, bool $includeTrashed) => match ([$id, $includeTrashed]) {
				[41, true] => throw new DoesNotExistException('deleted meanwhile'),
				[42, true] => self::formOf(42, 'owner'),
			});
		$this->favoriteMapper->method('findUserIdsByForm')->willReturn(['former', 'other']);
		$this->formLabelMapper->method('findUserIdsByForm')->willReturn([]);
		$this->jobList->expects($this->once())
			->method('add')
			->with(CleanUpFormAccessJob::class, ['formId' => 42, 'shareType' => null, 'shareWith' => null, 'userId' => 'former']);

		$this->formsService->removeFavoritesAndLabelsWithoutAccess([40, 41, 42], 'former');
	}

	public function testRemoveFavoritesAndLabelsWithoutAccess_EveryUser(): void {
		$this->favoriteMapper->method('filterFormIds')->willReturn([42]);
		$this->formMapper->method('findById')->willReturn(self::formOf(42, 'owner'));
		$this->favoriteMapper->method('findUserIdsByForm')->willReturn(['member']);
		$this->formLabelMapper->method('findUserIdsByForm')->willReturn([]);
		$this->jobList->expects($this->once())
			->method('add')
			->with(CleanUpFormAccessJob::class, ['formId' => 42, 'shareType' => null, 'shareWith' => null, 'userId' => null]);

		$this->formsService->removeFavoritesAndLabelsWithoutAccess([42]);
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

	public function testAvailabilityWithTimeSnapshotAndSubmissionLimit(): void {
		$form = Form::fromParams(['state' => Constants::FORM_STATE_ACTIVE, 'opens' => 1000, 'expires' => 1000, 'maxSubmissions' => 2]);
		$this->assertTrue($this->formsService->hasFormOpened($form, 1000));
		$this->assertFalse($this->formsService->hasFormOpened($form, 999));
		$this->assertFalse($this->formsService->hasFormExpired($form, 1000));
		$this->assertTrue($this->formsService->hasFormExpired($form, 1001));
		$this->assertFalse($this->formsService->hasReachedMaxSubmissions($form, 1));
		$this->assertTrue($this->formsService->hasReachedMaxSubmissions($form, 2));
		$form->setMaxSubmissions(null);
		$this->assertFalse($this->formsService->hasReachedMaxSubmissions($form, 2));
		$form->setMaxSubmissions(0);
		$this->assertFalse($this->formsService->hasReachedMaxSubmissions($form, 2));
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

	public static function dataGetPublicResultsShare(): array {
		return [
			'summary permission' => [42, [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY], 0, null],
			'expired form keeps its summary' => [42, [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY], 0, null, time() - 60],
			'no summary permission' => [42, [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EMBED], 0, NoSuchFormException::class],
			'share of another form' => [43, [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY], 0, NoSuchFormException::class],
			'not yet open' => [42, [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY], time() + 3600, OCSForbiddenException::class],
		];
	}

	#[DataProvider('dataGetPublicResultsShare')]
	public function testGetPublicResultsShare(int $shareFormId, array $permissions, int $opens, ?string $exception, int $expires = 0): void {
		$share = new Share();
		$share->setFormId($shareFormId);
		$share->setShareType(IShare::TYPE_LINK);
		$share->setPermissions($permissions);

		$form = new Form();
		$form->setId(42);
		$form->setOpens($opens);
		$form->setExpires($expires);

		$this->configService->method('getAllowPublicLink')->willReturn(true);
		$this->shareMapper->expects($this->once())
			->method('findPublicShareByHash')
			->with('abcdefghijklmnop')
			->willReturn($share);
		$this->formMapper->method('findById')
			->with(42)
			->willReturn($form);

		if ($exception !== null) {
			$this->expectException($exception);
		}

		$this->assertSame($share, $this->formsService->getPublicResultsShare(42, 'abcdefghijklmnop'));
	}

	public function testGetPublicResultsShareUnknownToken(): void {
		$this->configService->method('getAllowPublicLink')->willReturn(true);
		$this->shareMapper->expects($this->once())
			->method('findPublicShareByHash')
			->willThrowException(new DoesNotExistException('not found'));

		$this->expectException(NoSuchFormException::class);
		$this->formsService->getPublicResultsShare(42, 'abcdefghijklmnop');
	}

	public function testGetPublicResultsShareLinkSharingDisabled(): void {
		$share = new Share();
		$share->setFormId(42);
		$share->setShareType(IShare::TYPE_LINK);
		$share->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY]);
		$this->shareMapper->method('findPublicShareByHash')->willReturn($share);
		$this->formMapper->method('findById')->willReturn(new Form());
		$this->configService->method('getAllowPublicLink')->willReturn(false);

		$this->expectException(NoSuchFormException::class);
		$this->formsService->getPublicResultsShare(42, 'abcdefghijklmnop');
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
		$this->configService->method('getAllowPublicLink')->willReturn(false);
		$this->submissionMapper->method('hasFormSubmissionsByUser')->willReturn(true);

		$this->assertFalse($this->formsService->canSubmit($form, [$share]));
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
		$this->shareMapper->expects($this->once())
			->method('findByForm')
			->with(42)
			->willReturn([$share]);

		$this->questionMapper->expects($this->never())->method('findByForm');

		$this->assertSame([], $this->formsService->getForm($form)['questions']);
	}

	public function testGetFormLoadsSharesOnceBeforeOpening() {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('someOtherUser');
		$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);
		$form->setExpires(0);
		$form->setOpens(time() + 3600);
		$form->setSubmitMultiple(false);
		$form->setMaxSubmissions(3);

		$share = new Share();
		$share->setFormId(42);
		$share->setShareType(IShare::TYPE_USER);
		$share->setShareWith('currentUser');
		$share->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]);
		$linkShare = new Share();
		$linkShare->setFormId(42);
		$linkShare->setShareType(IShare::TYPE_LINK);
		$linkShare->setShareWith('abcdefgh');
		$linkShare->setPermissions([Constants::PERMISSION_SUBMIT]);
		$this->shareMapper->expects($this->once())
			->method('findByForm')
			->with(42)
			->willReturn([$share, $linkShare]);

		$this->questionMapper->expects($this->once())
			->method('findByForm')
			->with(42)
			->willReturn([]);
		$this->submissionMapper->expects($this->once())
			->method('countSubmissions')
			->with(42)
			->willReturn(3);

		$result = $this->formsService->getForm($form);
		$this->assertTrue($result['canSubmit']);
		$this->assertSame(3, $result['submissionCount']);
		$this->assertTrue($result['isMaxSubmissionsReached']);
		$this->assertSame([], $result['shares']);
	}

	public function testGetFormListsSharesOnlyForEditors() {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('someOtherUser');
		$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);
		$form->setExpires(0);
		$form->setOpens(0);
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
		$this->shareMapper->expects($this->once())
			->method('findByForm')
			->with(42)
			->willReturn([$share, $linkShare]);
		$this->questionMapper->method('findByForm')->willReturn([]);
		$this->userManager->expects($this->never())->method('get');

		$result = $this->formsService->getForm($form);

		$this->assertSame([Constants::PERMISSION_SUBMIT], $result['permissions']);
		$this->assertSame([], $result['shares']);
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
				$this->jobList,
				$this->favoriteMapper,
				$this->formLabelMapper,
				$this->auditLogger,
				$this->mediaService,
				$this->uploadedFilesShareService,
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

	public function testNotifyNewSubmissionKeepsGoingWhenTheEventFails(): void {
		$submission = new Submission();
		$submission->setUserId('someUser');
		$form = Form::fromParams(['id' => 42, 'ownerId' => 'ownerUser']);
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->method('dispatchTyped')->willThrowException(new \InvalidArgumentException('Background job arguments can\'t exceed 32000 characters (json encoded)'));
		$formsService = $this->createFormsServiceWithoutShares($eventDispatcher);

		$this->logger->expects($this->once())->method('error')->with('Error while dispatching the event of a new submission');
		$this->confirmationEmailService->expects($this->once())->method('send')->with($form, $submission);

		$formsService->notifyNewSubmission($form, $submission);
	}

	public static function dataNotifyNewSubmissionFitsTheWebhookPayload(): array {
		return [
			'short answers stay' => [20, 100, 'a', null, 100, true],
			'long answers are cut' => [10, 5000, 'a', 1024, 1024, true],
			'escaped characters count as written in JSON' => [10, 5000, 'ä', 128, 128, true],
			'too many answers are cut to the shortest length' => [400, 200, 'a', 128, 128, false],
		];
	}

	#[DataProvider('dataNotifyNewSubmissionFitsTheWebhookPayload')]
	public function testNotifyNewSubmissionFitsTheWebhookPayload(int $count, int $length, string $character, ?int $cutTo, int $textLength, bool $fits): void {
		$submission = Submission::fromParams(['id' => 7, 'userId' => 'someUser']);
		$form = Form::fromParams(['id' => 42, 'ownerId' => 'ownerUser']);
		$keyedAnswers = ['answers' => [], 'answersByKey' => []];
		for ($i = 1; $i <= $count; $i++) {
			$text = str_repeat($character, $length);
			$keyedAnswers['answers'][] = ['id' => $i, 'submissionId' => 7, 'questionId' => $i, 'text' => $text];
			$keyedAnswers['answersByKey']['q' . $i] = [['other' => $text]];
		}
		$events = [];
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->method('dispatchTyped')->willReturnCallback(function (FormSubmittedEvent $event) use (&$events): void {
			$events[] = $event;
		});
		$formsService = $this->createFormsServiceWithoutShares($eventDispatcher);

		if ($cutTo === null) {
			$this->logger->expects($this->never())->method('error');
		} else {
			$this->logger->expects($this->once())->method('error')->with(
				'Texts of answers were cut to {length} characters to fit the webhook payload of submission {submissionId} of form {formId}',
				['length' => $cutTo, 'submissionId' => 7, 'formId' => 42],
			);
		}

		$formsService->notifyNewSubmission($form, $submission, $keyedAnswers);

		$this->assertCount(1, $events);
		$payload = $events[0]->getWebhookSerializable();
		$this->assertCount($count, $payload['answers']);
		$this->assertSame($textLength, mb_strlen($payload['answers'][0]['text']));
		$this->assertSame($textLength, mb_strlen($payload['answersByKey']['q1'][0]['other']));
		$this->assertSame($cutTo !== null, str_ends_with($payload['answers'][0]['text'], '…'));
		$this->assertSame(7, $payload['answers'][0]['submissionId']);
		$this->assertSame($fits, strlen(json_encode($payload)) <= 30000);
	}

	private function createFormsServiceWithoutShares(IEventDispatcher $eventDispatcher): FormsService&MockObject {
		$userSession = $this->createMock(IUserSession::class);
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
				$this->jobList,
				$this->favoriteMapper,
				$this->formLabelMapper,
				$this->auditLogger,
				$this->mediaService,
				$this->uploadedFilesShareService,
			])
			->getMock();
		$formsService->method('getShares')->willReturn([]);
		return $formsService;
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
			'line break' => ["1794906000\n", false],
			'empty' => ['', false],
		];
	}

	#[DataProvider('dataIsDatePollDay')]
	public function testIsDatePollDay(string $text, bool $expected) {
		$this->assertSame($expected, $this->formsService->isDatePollSlot($text, true));
	}

	public static function dataIsDatePollDay(): array {
		return [
			'day' => ['2027-03-25', true],
			'leap day' => ['2028-02-29', true],
			'no leap day' => ['2027-02-29', false],
			'month 13' => ['2027-13-01', false],
			'before 1970' => ['1969-12-31', false],
			'timestamp' => ['1794906000', false],
			'date and time' => ['2027-03-25T10:00', false],
			'short year' => ['27-03-25', false],
			'line break' => ["2027-03-25\n", false],
			'empty' => ['', false],
		];
	}

	public function testIsDatePollSlotRejectsADayInAPollWithTimes(): void {
		$this->assertFalse($this->formsService->isDatePollSlot('2027-03-25'));
	}

	public static function dataCompareDatePollSlots(): array {
		return [
			'earlier timestamp with fewer digits' => ['999999999', 2, '1000000000', 1, -1],
			'later timestamp' => ['1800003600', 1, '1800000000', 2, 1],
			'same timestamp by id' => ['1800000000', 2, '1800000000', 1, 1],
			'earlier day' => ['2027-03-25', 2, '2027-04-01', 1, -1],
			'later day in the same year' => ['2027-12-01', 1, '2027-03-25', 2, 1],
			'same day by id' => ['2027-03-25', 1, '2027-03-25', 2, -1],
		];
	}

	#[DataProvider('dataCompareDatePollSlots')]
	public function testCompareDatePollSlots(string $leftText, int $leftId, string $rightText, int $rightId, int $expected): void {
		$this->assertSame($expected, $this->formsService->compareDatePollSlots($leftText, $leftId, $rightText, $rightId) <=> 0);
	}

	public function testFormatDatePollSlotKeepsADay(): void {
		$this->assertSame('2027-03-25', $this->formsService->formatDatePollSlot('2027-03-25', 'Pacific/Honolulu'));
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
			'file: lists of types and extensions' => [
				'extraSettings' => ['allowedFileTypes' => ['image'], 'allowedFileExtensions' => ['pdf', 'odt']],
				'questionType' => Constants::ANSWER_TYPE_FILE,
				'expected' => true,
			],
			'file: extension that is no string' => [
				'extraSettings' => ['allowedFileExtensions' => ['pdf', ['odt']]],
				'questionType' => Constants::ANSWER_TYPE_FILE,
				'expected' => false,
			],
			'file: types as an object' => [
				'extraSettings' => ['allowedFileTypes' => ['a' => 'image']],
				'questionType' => Constants::ANSWER_TYPE_FILE,
				'expected' => false,
			],
			'hidden' => [
				'extraSettings' => ['hidden' => true],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true,
			],
			'not hidden' => [
				'extraSettings' => ['hidden' => false],
				'questionType' => Constants::ANSWER_TYPE_GRID,
				'expected' => true,
			],
			'hidden: wrong type' => [
				'extraSettings' => ['hidden' => 'yes'],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false,
			],
			'jump: next to a question on a text question' => [
				'extraSettings' => ['next' => self::q(5)],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true,
			],
			'jump: next to the end on a long text question' => [
				'extraSettings' => ['next' => 'submit'],
				'questionType' => Constants::ANSWER_TYPE_LONG,
				'expected' => true,
			],
			'jump: next with an unknown word' => [
				'extraSettings' => ['next' => 'end'],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false,
			],
			'jump: next with a negative id' => [
				'extraSettings' => ['next' => -1],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false,
			],
			'jump: next as numeric string' => [
				'extraSettings' => ['next' => '5'],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false,
			],
			'jump: next on date questions' => [
				'extraSettings' => ['next' => self::q(5)],
				'questionType' => Constants::ANSWER_TYPE_DATE,
				'expected' => true,
			],
			'jump: next on time questions' => [
				'extraSettings' => ['next' => 'submit'],
				'questionType' => Constants::ANSWER_TYPE_TIME,
				'expected' => true,
			],
			'jump: next on date poll questions' => [
				'extraSettings' => ['allowMaybe' => true, 'next' => 'submit'],
				'questionType' => Constants::ANSWER_TYPE_DATEPOLL,
				'expected' => true,
			],
			'jump: goTo not offered on date poll questions' => [
				'extraSettings' => ['goTo' => [['option' => self::o(5), 'target' => 'submit']]],
				'questionType' => Constants::ANSWER_TYPE_DATEPOLL,
				'expected' => false,
			],
			'jump: next not offered on datetime questions' => [
				'extraSettings' => ['next' => self::q(5)],
				'questionType' => Constants::ANSWER_TYPE_DATETIME,
				'expected' => false,
			],
			'jump: goTo per option and Other' => [
				'extraSettings' => ['allowOtherAnswer' => true, 'goTo' => [['option' => self::o(11), 'target' => self::q(5)], ['other' => true, 'target' => 'submit']]],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
				'expected' => true,
			],
			'jump: goTo on a dropdown' => [
				'extraSettings' => ['goTo' => [['option' => self::o(11), 'target' => self::q(5)]]],
				'questionType' => Constants::ANSWER_TYPE_DROPDOWN,
				'expected' => true,
			],
			'jump: goTo for Other on a dropdown' => [
				'extraSettings' => ['allowOtherAnswer' => true, 'goTo' => [['other' => true, 'target' => self::q(5)]]],
				'questionType' => Constants::ANSWER_TYPE_DROPDOWN,
				'expected' => false,
			],
			'jump: next not offered on radio questions' => [
				'extraSettings' => ['goTo' => [['option' => self::o(11), 'target' => self::q(5)]], 'next' => self::q(6)],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
				'expected' => false,
			],
			'jump: next not offered on dropdowns' => [
				'extraSettings' => ['next' => self::q(6)],
				'questionType' => Constants::ANSWER_TYPE_DROPDOWN,
				'expected' => false,
			],
			'jump: goTo not offered on text questions' => [
				'extraSettings' => ['goTo' => [['option' => self::o(11), 'target' => self::q(5)]]],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false,
			],
			'jump: next on checkboxes' => [
				'extraSettings' => ['next' => self::q(5)],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLE,
				'expected' => true,
			],
			'jump: goTo per scale value' => [
				'extraSettings' => ['goTo' => [['value' => 1, 'target' => self::q(5)], ['value' => 5, 'target' => 'submit']]],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => true,
			],
			'jump: next not offered on linear scales' => [
				'extraSettings' => ['next' => self::q(6)],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false,
			],
			'jump: goTo with an option on a scale' => [
				'extraSettings' => ['goTo' => [['option' => self::o(11), 'target' => self::q(5)]]],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false,
			],
			'jump: goTo with a value on a radio question' => [
				'extraSettings' => ['goTo' => [['value' => 1, 'target' => self::q(5)]]],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
				'expected' => false,
			],
			'jump: goTo for the values at the ends of all scales' => [
				'extraSettings' => ['goTo' => [['value' => 0, 'target' => self::q(5)], ['value' => 10, 'target' => 'submit']]],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => true,
			],
			'jump: goTo for a value below all scales' => [
				'extraSettings' => ['goTo' => [['value' => -1, 'target' => self::q(5)]]],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false,
			],
			'jump: goTo for a value above all scales' => [
				'extraSettings' => ['goTo' => [['value' => 11, 'target' => self::q(5)]]],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false,
			],
			'jump: two jumps for one scale value' => [
				'extraSettings' => ['goTo' => [['value' => 1, 'target' => self::q(5)], ['value' => 1, 'target' => self::q(6)]]],
				'questionType' => Constants::ANSWER_TYPE_LINEARSCALE,
				'expected' => false,
			],
			'jump: goTo not offered on checkboxes' => [
				'extraSettings' => ['goTo' => [['option' => self::o(11), 'target' => self::q(5)]]],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLE,
				'expected' => false,
			],
			'jump: goTo as object' => [
				'extraSettings' => ['goTo' => ['a' => ['option' => self::o(11), 'target' => self::q(5)]]],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
				'expected' => false,
			],
			'jump: goTo entry without target' => [
				'extraSettings' => ['goTo' => [['option' => self::o(11)]]],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
				'expected' => false,
			],
			'jump: goTo entry with an extra key' => [
				'extraSettings' => ['goTo' => [['option' => self::o(11), 'target' => self::q(5), 'foo' => 1]]],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
				'expected' => false,
			],
			'jump: goTo entry with option id as string' => [
				'extraSettings' => ['goTo' => [['option' => '11', 'target' => self::q(5)]]],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
				'expected' => false,
			],
			'jump: goTo entry with other false' => [
				'extraSettings' => ['goTo' => [['other' => false, 'target' => self::q(5)]]],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
				'expected' => false,
			],
			'jump: goTo with a scalar entry' => [
				'extraSettings' => ['goTo' => [5]],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
				'expected' => false,
			],
			'jump: two jumps for one option' => [
				'extraSettings' => ['goTo' => [['option' => self::o(11), 'target' => self::q(5)], ['option' => self::o(11), 'target' => self::q(6)]]],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
				'expected' => false,
			],
			'jump: two jumps for Other' => [
				'extraSettings' => ['goTo' => [['other' => true, 'target' => self::q(5)], ['other' => true, 'target' => self::q(6)]]],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
				'expected' => false,
			],
			'jump: next on an empty regex short question' => [
				'extraSettings' => ['validationType' => 'regex', 'validationRegex' => '', 'next' => 'end'],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false,
			],
			'content: media with address and description' => [
				'extraSettings' => ['media' => ['url' => 'https://example.com/picture.png', 'alt' => 'A picture', 'type' => null]],
				'questionType' => Constants::ANSWER_TYPE_CONTENT,
				'expected' => true
			],
			'content: media of each type with a jump' => [
				'extraSettings' => ['media' => ['url' => 'https://example.com/clip', 'type' => 'audio'], 'next' => 'submit'],
				'questionType' => Constants::ANSWER_TYPE_CONTENT,
				'expected' => true
			],
			'content: no media' => [
				'extraSettings' => ['media' => null],
				'questionType' => Constants::ANSWER_TYPE_CONTENT,
				'expected' => true
			],
			'content: setting of another type' => [
				'extraSettings' => ['shuffleOptions' => true],
				'questionType' => Constants::ANSWER_TYPE_CONTENT,
				'expected' => false
			],
			'content: media address not a string' => [
				'extraSettings' => ['media' => ['url' => ['not', 'a', 'string']]],
				'questionType' => Constants::ANSWER_TYPE_CONTENT,
				'expected' => false
			],
			'content: unknown media key' => [
				'extraSettings' => ['media' => ['url' => 'https://example.com/clip', 'poster' => 'x']],
				'questionType' => Constants::ANSWER_TYPE_CONTENT,
				'expected' => false
			],
			'content: media address with another scheme' => [
				'extraSettings' => ['media' => ['url' => 'javascript:alert(1)']],
				'questionType' => Constants::ANSWER_TYPE_CONTENT,
				'expected' => false
			],
			'content: unknown media type' => [
				'extraSettings' => ['media' => ['url' => 'https://example.com/clip', 'type' => 'document']],
				'questionType' => Constants::ANSWER_TYPE_CONTENT,
				'expected' => false
			],
			'media on a short question' => [
				'extraSettings' => ['media' => ['url' => 'https://example.com/clip']],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'media on a question without other extra settings' => [
				'extraSettings' => ['media' => ['url' => 'https://example.com/clip', 'type' => 'video']],
				'questionType' => Constants::ANSWER_TYPE_DATETIME,
				'expected' => true
			],
			'invalid media on a short question' => [
				'extraSettings' => ['media' => ['url' => 'ftp://example.com/clip']],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'media on an unknown question type' => [
				'extraSettings' => ['media' => null],
				'questionType' => 'unknown',
				'expected' => false
			],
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
			'valid-length-short' => [
				'extraSettings' => ['lengthMin' => 3, 'lengthMax' => 70],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'valid-length-long' => [
				'extraSettings' => ['lengthMax' => 4096],
				'questionType' => Constants::ANSWER_TYPE_LONG,
				'expected' => true
			],
			'valid-length-multiple' => [
				'extraSettings' => ['allowOtherAnswer' => true, 'lengthMin' => 3, 'lengthMax' => 70],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLE,
				'expected' => true
			],
			'valid-length-multiple-unique' => [
				'extraSettings' => ['allowOtherAnswer' => true, 'lengthMax' => 40],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
				'expected' => true
			],
			'invalid-length-multiple-without-other-answer' => [
				'extraSettings' => ['lengthMin' => 3],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLE,
				'expected' => false
			],
			'invalid-length-multiple-unique-other-answer-off' => [
				'extraSettings' => ['allowOtherAnswer' => false, 'lengthMax' => 40],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
				'expected' => false
			],
			'invalid-length-multiple-min-above-max' => [
				'extraSettings' => ['lengthMin' => 80, 'lengthMax' => 70],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLE,
				'expected' => false
			],
			'invalid-length-multiple-zero' => [
				'extraSettings' => ['lengthMin' => 0],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
				'expected' => false
			],
			'invalid-length-multiple-above-stored-length' => [
				'extraSettings' => ['lengthMax' => 4097],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLE,
				'expected' => false
			],
			'invalid-length-multiple-not-integer' => [
				'extraSettings' => ['lengthMax' => 7.5],
				'questionType' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE,
				'expected' => false
			],
			'invalid-length-min-above-max' => [
				'extraSettings' => ['lengthMin' => 80, 'lengthMax' => 70],
				'questionType' => Constants::ANSWER_TYPE_LONG,
				'expected' => false
			],
			'invalid-length-zero' => [
				'extraSettings' => ['lengthMin' => 0],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-length-above-stored-length' => [
				'extraSettings' => ['lengthMax' => 4097],
				'questionType' => Constants::ANSWER_TYPE_LONG,
				'expected' => false
			],
			'invalid-length-not-integer' => [
				'extraSettings' => ['lengthMax' => 7.5],
				'questionType' => Constants::ANSWER_TYPE_LONG,
				'expected' => false
			],
			'invalid-length-with-validation-type' => [
				'extraSettings' => ['validationType' => 'email', 'lengthMax' => 70],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'valid-number-range' => [
				'extraSettings' => ['validationType' => 'number', 'numberMin' => -1.5, 'numberMax' => 10],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'valid-number-at-least' => [
				'extraSettings' => ['validationType' => 'number', 'numberMin' => 18],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'valid-number-at-most' => [
				'extraSettings' => ['validationType' => 'number', 'numberMax' => 50],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'valid-number-equal' => [
				'extraSettings' => ['validationType' => 'number', 'numberMin' => 7, 'numberMax' => 7],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'invalid-number-min-above-max' => [
				'extraSettings' => ['validationType' => 'number', 'numberMin' => 11, 'numberMax' => 10],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-number-infinite' => [
				'extraSettings' => ['validationType' => 'number', 'numberMin' => 1, 'numberMax' => INF],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-number-range-without-number-type' => [
				'extraSettings' => ['numberMin' => 1],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-number-range-on-long' => [
				'extraSettings' => ['numberMax' => 1],
				'questionType' => Constants::ANSWER_TYPE_LONG,
				'expected' => false
			],
			'valid-url-type' => [
				'extraSettings' => ['validationType' => 'url'],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'valid-number-not-between' => [
				'extraSettings' => ['validationType' => 'number', 'numberMin' => 1, 'numberMax' => 10, 'numberExclude' => true],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'valid-number-not-equal' => [
				'extraSettings' => ['validationType' => 'number', 'numberMin' => 5, 'numberMax' => 5, 'numberExclude' => true],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'invalid-number-exclude-false' => [
				'extraSettings' => ['validationType' => 'number', 'numberMin' => 1, 'numberMax' => 10, 'numberExclude' => false],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'valid-number-less-than' => [
				'extraSettings' => ['validationType' => 'number', 'numberMin' => 1, 'numberExclude' => true],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'valid-number-greater-than' => [
				'extraSettings' => ['validationType' => 'number', 'numberMax' => 0, 'numberExclude' => true],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'invalid-number-exclude-without-bound' => [
				'extraSettings' => ['validationType' => 'number', 'numberExclude' => true],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'valid-number-integer' => [
				'extraSettings' => ['validationType' => 'number', 'numberInteger' => true, 'numberMin' => 1],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'invalid-number-integer-range-without-whole-number' => [
				'extraSettings' => ['validationType' => 'number', 'numberInteger' => true, 'numberMin' => 1.2, 'numberMax' => 1.8],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-number-integer-equal-to-decimal' => [
				'extraSettings' => ['validationType' => 'number', 'numberInteger' => true, 'numberMin' => 2.5, 'numberMax' => 2.5],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'valid-number-integer-not-between-decimals' => [
				'extraSettings' => ['validationType' => 'number', 'numberInteger' => true, 'numberMin' => 1.2, 'numberMax' => 1.8, 'numberExclude' => true],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'invalid-number-integer-false' => [
				'extraSettings' => ['validationType' => 'number', 'numberInteger' => false],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-number-integer-without-number-type' => [
				'extraSettings' => ['numberInteger' => true],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-number-integer-not-boolean' => [
				'extraSettings' => ['validationType' => 'number', 'numberInteger' => 1],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-number-exclude-not-boolean' => [
				'extraSettings' => ['validationType' => 'number', 'numberMin' => 1, 'numberMax' => 10, 'numberExclude' => 'yes'],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'valid-text-contains' => [
				'extraSettings' => ['textContains' => 'Nextcloud', 'textNotContains' => 'spam', 'lengthMax' => 70],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => true
			],
			'invalid-text-contains-empty' => [
				'extraSettings' => ['textContains' => ''],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-text-contains-too-long' => [
				'extraSettings' => ['textNotContains' => str_repeat('a', 4097)],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-text-contains-not-string' => [
				'extraSettings' => ['textContains' => 42],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-text-contains-with-validation-type' => [
				'extraSettings' => ['validationType' => 'email', 'textContains' => '@nextcloud.com'],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-text-contains-excluded-text' => [
				'extraSettings' => ['textContains' => 'Nextcloud GmbH', 'textNotContains' => 'gmbh'],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-text-contains-longer-than-length-max' => [
				'extraSettings' => ['textContains' => 'GmbH', 'lengthMax' => 3],
				'questionType' => Constants::ANSWER_TYPE_SHORT,
				'expected' => false
			],
			'invalid-text-contains-on-long' => [
				'extraSettings' => ['textContains' => 'Nextcloud'],
				'questionType' => Constants::ANSWER_TYPE_LONG,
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
			'valid-datepoll-all-day' => [
				'extraSettings' => [
					'allDay' => true,
				],
				'questionType' => Constants::ANSWER_TYPE_DATEPOLL,
				'expected' => true
			],
			'invalid-datepoll-all-day-type' => [
				'extraSettings' => [
					'allDay' => 'yes',
				],
				'questionType' => Constants::ANSWER_TYPE_DATEPOLL,
				'expected' => false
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
			->method('getFirstNodeById')
			->with(100)
			->willReturn(null);

		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('user1')
			->willReturn($folder);

		$this->expectException(NotFoundException::class);
		$this->formsService->getFilePath($form);
	}

	public function testGetFilePathOfATeamFormWhoseOwnerWasReplaced(): void {
		$file = $this->createMock(File::class);
		$file->method('getPath')->willReturn('/new-owner/files/Marketing/Forms/results.csv');
		$teamFolder = $this->createMock(Folder::class);
		$teamFolder->method('getFirstNodeById')->with(100)->willReturn($file);
		$filePathHelper = $this->createMock(FilePathHelper::class);
		$filePathHelper->method('getStorageFolder')->willReturn($teamFolder);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('getRelativePath')->willReturn('/Marketing/Forms/results.csv');
		$this->rootFolder->expects($this->once())->method('getUserFolder')->with('new-owner')->willReturn($userFolder);
		$service = (new \ReflectionClass(FormsService::class))->newInstanceWithoutConstructor();
		foreach (['filePathHelper' => $filePathHelper, 'rootFolder' => $this->rootFolder] as $name => $value) {
			(new \ReflectionProperty(FormsService::class, $name))->setValue($service, $value);
		}

		$form = Form::fromParams(['fileId' => 100, 'ownerId' => 'old-owner', 'teamId' => 'team']);
		$this->assertSame('/Marketing/Forms/results.csv', $service->getFilePath($form));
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
		$this->circlesService->method('checkUserInCircle')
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

	public static function dataGetFileNameCanBeDownloaded(): array {
		return [
			'tab' => ["Name\tDate", 'Name Date'],
			'fraction' => ['½ Tag', '- Tag'],
			'full-width slash' => ['Ja／Nein', 'Ja-Nein'],
			'other characters' => ['Größe 100 % ²', 'Größe 100 % ²'],
		];
	}

	/**
	 * @dataProvider dataGetFileNameCanBeDownloaded
	 */
	public function testGetFileNameCanBeDownloaded(string $title, string $expected): void {
		$form = new Form();
		$form->setTitle($title);

		$fileName = $this->formsService->getFileName($form, 'xlsx');
		$this->assertSame($expected . ' (responses).xlsx', $fileName);
		$this->assertArrayHasKey('Content-Disposition', (new DataDownloadResponse('', $fileName, ''))->getHeaders());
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

	public function testGetQuestionShapesTheQuestionAsTheQuestionsOfTheForm(): void {
		$this->questionMapper->method('findById')->willReturnMap([
			[2, $this->createQuestionEntity(['id' => 2, 'type' => Constants::ANSWER_TYPE_FILE, 'isRequired' => false, 'extraSettings' => [
				'allowedFileTypes' => ['image'],
				'allowedFileExtensions' => ['pdf'],
			]])],
			[3, $this->createQuestionEntity(['id' => 3, 'type' => Constants::ANSWER_TYPE_MULTIPLE, 'isRequired' => false, 'extraSettings' => ['optionsLimitMin' => 2]])],
		]);
		$this->optionMapper->method('findByQuestion')->willReturn([]);

		$file = $this->formsService->getQuestion(2);
		$choice = $this->formsService->getQuestion(3);

		$this->assertSame(['image/*', '.pdf'], $file['accept']);
		$this->assertFalse($file['isRequired']);
		$this->assertSame([], $choice['accept']);
		$this->assertTrue($choice['isRequired']);
	}

	public function testWithMediaShownToUserDetectsTheTypeOfQuestionMediaAgain(): void {
		$result = $this->formsService->withMediaShownToUser([
			['id' => 1, 'type' => 'text', 'extraSettings' => ['media' => ['url' => 'https://cloud.example/s/removed', 'type' => 'image']], 'options' => []],
			['id' => 2, 'type' => 'text', 'extraSettings' => ['media' => ['url' => 'https://cloud.example/s/Ab12Cd34', 'type' => 'image']], 'options' => []],
			['id' => 3, 'type' => 'text', 'extraSettings' => ['media' => null], 'options' => []],
		], false);

		$this->assertSame(['url' => 'https://cloud.example/s/removed', 'type' => null], $result[0]['extraSettings']['media']);
		$this->assertSame(['url' => 'https://cloud.example/s/Ab12Cd34', 'type' => 'image'], $result[1]['extraSettings']['media']);
		$this->assertNull($result[2]['extraSettings']['media']);
	}

	public static function dataGetFormShowsOnlyImagesOfOptionsToRespondents(): array {
		return [
			'respondent' => ['someOtherUser', [['url' => 'https://cloud.example/s/Ab12Cd34', 'alt' => 'A cat', 'type' => 'image'], null, null, null]],
			'owner' => ['currentUser', [
				['url' => 'https://cloud.example/s/Ab12Cd34', 'alt' => 'A cat', 'type' => 'image'],
				['url' => 'https://cloud.example/s/removed', 'alt' => 'A dog', 'type' => null],
				['url' => 'https://intranet.example/x.png', 'alt' => null, 'type' => null],
				null,
			]],
		];
	}

	/**
	 * @dataProvider dataGetFormShowsOnlyImagesOfOptionsToRespondents
	 */
	public function testGetFormShowsOnlyImagesOfOptionsToRespondents(string $ownerId, array $expected): void {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId($ownerId);
		$form->setAccess(['permitAllUsers' => true, 'showToAllUsers' => true]);
		$form->setExpires(0);
		$form->setOpens(0);
		$form->setSubmitMultiple(true);
		$this->shareMapper->method('findByForm')->willReturn([]);
		$this->questionMapper->method('findByForm')->willReturn([
			$this->createQuestionEntity(['id' => 7, 'type' => Constants::ANSWER_TYPE_MULTIPLEUNIQUE, 'extraSettings' => []]),
		]);
		$options = [];
		foreach ([
			['url' => 'https://cloud.example/s/Ab12Cd34', 'alt' => 'A cat', 'type' => 'image'],
			['url' => 'https://cloud.example/s/removed', 'alt' => 'A dog', 'type' => 'image'],
			['url' => 'https://intranet.example/x.png', 'alt' => null, 'type' => null],
			null,
		] as $index => $media) {
			$option = new Option();
			$option->setId($index + 1);
			$option->setQuestionId(7);
			$option->setText('Option ' . $index);
			$option->setMedia($media);
			$options[] = $option;
		}
		$this->optionMapper->method('findByQuestions')->willReturn($options);

		$result = $this->formsService->getForm($form);

		$this->assertSame($expected, array_column($result['questions'][0]['options'], 'media'));
	}

	public static function dataWithMediaShownToUser(): array {
		return [
			'respondent' => [false, null, null],
			'editor' => [true, ['url' => 'https://intranet.example/x.png', 'alt' => null, 'type' => null], ['url' => 'https://cloud.example/s/removed', 'alt' => 'A dog', 'type' => null]],
		];
	}

	/**
	 * @dataProvider dataWithMediaShownToUser
	 */
	public function testWithMediaShownToUser(bool $canEdit, ?array $expectedLink, ?array $expectedRemoved): void {
		$image = ['url' => 'https://cloud.example/s/Ab12Cd34', 'alt' => 'A cat', 'type' => 'image'];
		$questions = [['id' => 7, 'extraSettings' => [], 'options' => [
			['id' => 1, 'media' => $image],
			['id' => 2, 'media' => ['url' => 'https://intranet.example/x.png', 'alt' => null, 'type' => null]],
			['id' => 3, 'media' => ['url' => 'https://cloud.example/s/removed', 'alt' => 'A dog', 'type' => 'image']],
			['id' => 4, 'media' => null],
		]]];

		$result = $this->formsService->withMediaShownToUser($questions, $canEdit);

		$this->assertSame([$image, $expectedLink, $expectedRemoved, null], array_column($result[0]['options'], 'media'));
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

	public static function dataAreJumpsOfForm(): array {
		return [
			'targets of the form, a deleted one included' => [['next' => self::q(2)], true],
			'the end of the form' => [['goTo' => [['other' => true, 'target' => 'submit']]], true],
			'a question of another form' => [['next' => self::q(9)], false],
			'a goTo target of another form' => [['goTo' => [['option' => self::o(11), 'target' => self::q(9)]]], false],
			'a database id of a question of the form' => [['next' => 2], false],
		];
	}

	#[DataProvider('dataAreJumpsOfForm')]
	public function testAreJumpsOfForm(array $extraSettings, bool $expected): void {
		$questions = [];
		foreach ([[1, 1], [2, 0], [3, 2]] as [$id, $order]) {
			$question = new Question();
			$question->setId($id);
			$question->setCorrelationId(self::q($id));
			$question->setOrder($order);
			$questions[] = $question;
		}

		$this->assertSame($expected, $this->formsService->areJumpsOfForm($extraSettings, $questions));
	}

	public static function dataRemoveJumpsOfMissingOptions(): array {
		return [
			'options of the question' => [['goTo' => [['option' => self::o(11), 'target' => self::q(3)], ['other' => true, 'target' => 'submit']]], null],
			'no jumps per option' => [['next' => self::q(3)], null],
			'an option that no longer exists' => [
				['allowOtherAnswer' => true, 'goTo' => [['option' => self::o(13), 'target' => self::q(3)], ['option' => self::o(11), 'target' => 'submit'], ['other' => true, 'target' => self::q(3)]]],
				['allowOtherAnswer' => true, 'goTo' => [['option' => self::o(11), 'target' => 'submit'], ['other' => true, 'target' => self::q(3)]]],
			],
			'an option of another question' => [['goTo' => [['option' => self::o(12), 'target' => self::q(3)]]], ['goTo' => []]],
		];
	}

	#[DataProvider('dataRemoveJumpsOfMissingOptions')]
	public function testRemoveJumpsOfMissingOptions(array $extraSettings, ?array $expected): void {
		$question = new Question();
		$question->setId(1);
		$question->setExtraSettings($extraSettings);
		$option = new Option();
		$option->setId(11);
		$option->setCorrelationId(self::o(11));
		$this->optionMapper->method('findByQuestion')->with(1)->willReturn([$option]);

		$this->assertSame($expected !== null, $this->formsService->removeJumpsOfMissingOptions($question));
		$this->assertSame($expected ?? $extraSettings, $question->getExtraSettings());
	}

	public static function dataCountQuestionsOutsideSections(): array {
		return [
			'no questions' => [[], 0],
			'no sections' => [['short', 'long'], 0],
			'a section first' => [['section', 'short', 'section'], 0],
			'questions before the first section' => [['short', 'long', 'section', 'short'], 2],
		];
	}

	/**
	 * @dataProvider dataCountQuestionsOutsideSections
	 */
	public function testCountQuestionsOutsideSections(array $types, int $expected): void {
		$this->assertSame($expected, FormsService::countQuestionsOutsideSections($types));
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

	public static function dataGetPublicShareOfTeamForm(): array {
		return [
			'creator enabled, owner of the team disabled' => ['creator', true, false],
			'creator disabled' => ['creator', false, true],
			'creator unknown' => [null, false, false],
		];
	}

	#[DataProvider('dataGetPublicShareOfTeamForm')]
	public function testGetPublicShareOfTeamForm(?string $createdBy, bool $creatorEnabled, bool $hidden): void {
		$share = Share::fromParams(['formId' => 42, 'createdBy' => $createdBy]);
		$this->configService->method('getAllowPublicLink')->willReturn(true);
		$this->configService->method('getHideDisabledUserShares')->willReturn(true);
		$this->shareMapper->method('findPublicShareByHash')->willReturn($share);
		$this->formMapper->method('findById')->willReturn(Form::fromParams(['id' => 42, 'ownerId' => 'teamOwner', 'teamId' => 'team1']));
		$this->userManager->method('get')->willReturnCallback(function (string $userId) use ($creatorEnabled): IUser {
			$user = $this->createMock(IUser::class);
			$user->method('isEnabled')->willReturn($userId === 'creator' && $creatorEnabled);
			return $user;
		});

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
		$this->auditLogger->expects($this->once())->method('log')->with(
			Operation::FormOwnerTransferred,
			'Ownership of form %s was transferred from "%s" to "%s"',
			['formId' => 7, 'oldOwnerId' => 'oldOwner', 'newOwnerId' => 'newOwner'],
		);
		$this->favoriteMapper->method('findUserIdsByForm')->with(7)->willReturn(['oldOwner']);
		$this->formLabelMapper->method('findUserIdsByForm')->with(7)->willReturn([]);
		$this->jobList->expects($this->once())->method('add')->with(CleanUpFormAccessJob::class, [
			'formId' => 7,
			'shareType' => null,
			'shareWith' => null,
			'userId' => 'oldOwner',
		]);

		$this->formsService->transferOwnership($form, $newOwner);

		$this->assertSame('newOwner', $form->getOwnerId());
		$this->assertNull($form->getLockedBy());
		$this->assertNull($form->getLockedUntil());
	}

	public function testDeleteForm(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'owner']);

		$this->formMapper->expects($this->once())->method('deleteForm')->with($form);
		$this->auditLogger->expects($this->once())->method('log')->with(
			Operation::FormDeleted,
			'Form %s of "%s" was deleted',
			['formId' => 7, 'ownerId' => 'owner', 'cause' => 'user', 'teamId' => null],
		);

		$this->formsService->deleteForm($form);
	}

	public function testDeleteFormLogsItsShares(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'owner', 'teamId' => 'team1']);
		$share = Share::fromParams(['id' => 3, 'formId' => 7]);
		$deleted = false;
		$this->shareMapper->expects($this->once())->method('findByForm')->with(7)
			->willReturnCallback(function () use (&$deleted, $share): array {
				return $deleted ? [] : [$share];
			});
		$this->formMapper->method('deleteForm')->willReturnCallback(function () use (&$deleted): void {
			$deleted = true;
		});
		$this->auditLogger->expects($this->once())->method('logShare')
			->with(Operation::ShareDeleted, 'Share %s of form %s was deleted with the form', $share, ['teamId' => 'team1']);

		$this->formsService->deleteForm($form);
	}

	public static function dataDeleteSharesWith(): array {
		return [
			'user' => [IShare::TYPE_USER, 'Share %s of form %s was deleted with the user it was for'],
			'group' => [IShare::TYPE_GROUP, 'Share %s of form %s was deleted with the group it was for'],
		];
	}

	#[DataProvider('dataDeleteSharesWith')]
	public function testDeleteSharesWithLogsEveryShare(int $shareType, string $message): void {
		$shares = [Share::fromParams(['id' => 1, 'formId' => 41]), Share::fromParams(['id' => 2, 'formId' => 42])];
		$this->shareMapper->method('findByShareWith')->with($shareType, 'someone')->willReturn($shares);
		$this->shareMapper->expects($this->once())->method('deleteByShareWith')->with($shareType, 'someone');
		$this->formMapper->method('findTeamIds')->with([41, 42])->willReturn([42 => 'team1']);
		$logged = [];
		$this->auditLogger->expects($this->exactly(2))->method('logShare')
			->willReturnCallback(function (...$arguments) use (&$logged): void {
				$logged[] = $arguments;
			});

		$this->assertSame([41, 42], $this->formsService->deleteSharesWith($shareType, 'someone'));
		$this->assertSame([
			[Operation::ShareDeleted, $message, $shares[0], ['teamId' => null]],
			[Operation::ShareDeleted, $message, $shares[1], ['teamId' => 'team1']],
		], $logged);
	}

	public function testDeleteFormAfterRetention(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'owner', 'deletedAt' => 1000]);
		$this->configService->method('getTrashRetentionDays')->willReturn(14);

		$this->formMapper->expects($this->once())->method('deleteForm')->with($form);
		$this->auditLogger->expects($this->once())->method('log')->with(
			Operation::FormDeleted,
			'Form %s of "%s" was deleted permanently after %s days in the trash',
			['formId' => 7, 'ownerId' => 'owner', 'days' => 14, 'cause' => 'retention', 'teamId' => null],
		);

		$this->formsService->deleteForm($form, Constants::FORM_DELETE_CAUSE_RETENTION);
	}

	public function testObtainFormLock(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'currentUser', 'lockedBy' => 'otherUser', 'lockedUntil' => time() - 1]);

		$this->formsService->obtainFormLock($form);

		$this->assertSame('currentUser', $form->getLockedBy());
		$this->assertEqualsWithDelta(time() + 15 * 60, $form->getLockedUntil(), 5);
	}

	public function testObtainFormLockLockedByOtherUser(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'currentUser', 'lockedBy' => 'otherUser', 'lockedUntil' => 0]);

		$this->expectException(OCSForbiddenException::class);
		$this->formsService->obtainFormLock($form);
	}

	public function testAFormWhoseFilesAreMovedIsLockedForEveryone(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'currentUser']);
		$form->lockForMovingFiles();

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('The files of the form are being moved');
		$this->formsService->checkFormLock($form);
	}

	#[TestWith([null, null, 'currentUser', null])]
	#[TestWith([null, 0, null, null])]
	#[TestWith(['otherUser', 0, null, OCSForbiddenException::class])]
	public function testObtainFormLockToRemoveAccess(?string $lockedBy, ?int $lockedUntil, ?string $newLockedBy, ?string $exception): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'currentUser', 'lockedBy' => $lockedBy, 'lockedUntil' => $lockedUntil]);
		if ($exception !== null) {
			$this->expectException($exception);
		}

		$this->formsService->obtainFormLockToRemoveAccess($form);

		$this->assertSame($newLockedBy, $form->getLockedBy());
	}

	public function testAFormWhoseFilesAreMovedIsTrashedAndRestoredWithItsLock(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'currentUser']);
		$form->lockForMovingFiles();
		$this->formMapper->method('restoreFromTrash')->willReturn(true);
		$this->uploadedFilesShareService->expects($this->once())->method('removeAllForForm')->with($form);
		$this->uploadedFilesShareService->expects($this->never())->method('addAllForForm');

		$this->formsService->moveFormToTrash($form);
		$this->assertNotNull($form->getDeletedAt());
		$this->formsService->restoreForm($form);

		$this->assertNull($form->getDeletedAt());
		$this->assertTrue($form->isMovingFiles());
	}

	public function testTransferOwnershipIsRefusedWhileFilesAreMoved(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'currentUser']);
		$form->lockForMovingFiles();
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('The files of the form are being moved');
		$this->formsService->transferOwnership($form, $this->createMock(IUser::class));
	}

	public function testMoveFormToTrash(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'currentUser']);
		$this->configService->method('getTrashRetentionDays')->willReturn(30);

		$this->formMapper->expects($this->once())->method('update')->with($form);
		$this->uploadedFilesShareService->expects($this->once())->method('removeAllForForm')->with($form);
		$this->auditLogger->expects($this->once())->method('log')->with(
			Operation::FormTrashed,
			'Form %s of "%s" was moved to the trash',
			$this->callback(fn (array $parameters): bool => $parameters['formId'] === 7
				&& $parameters['ownerId'] === 'currentUser'
				&& $parameters['deletedPermanentlyAfter'] === $form->getDeletedAt() + 30 * 86400),
		);

		$this->formsService->moveFormToTrash($form);

		$this->assertEqualsWithDelta(time(), $form->getDeletedAt(), 5);
		$this->assertNull($form->getLockedBy());
	}

	public function testMoveFormToTrashLockedByOtherUser(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'currentUser', 'lockedBy' => 'otherUser', 'lockedUntil' => time() + 600]);

		$this->formMapper->expects($this->never())->method('update');
		$this->uploadedFilesShareService->expects($this->never())->method('removeAllForForm');
		$this->auditLogger->expects($this->never())->method('log');

		$this->expectException(OCSForbiddenException::class);
		$this->formsService->moveFormToTrash($form);
	}

	public function testMoveFormToTrashWithExpiredLockOfOtherUser(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'currentUser', 'lockedBy' => 'otherUser', 'lockedUntil' => time() - 1]);

		$this->formMapper->expects($this->once())->method('update')->with($form);

		$this->formsService->moveFormToTrash($form);

		$this->assertNotNull($form->getDeletedAt());
	}

	public static function dataDeleteLinksOfDisabledCreator(): array {
		return [
			'link of a disabled user' => [IShare::TYPE_LINK, false, true, true],
			'link of an enabled user' => [IShare::TYPE_LINK, true, true, false],
			'links of disabled users work' => [IShare::TYPE_LINK, false, false, false],
			'share with a user' => [IShare::TYPE_USER, false, true, false],
		];
	}

	#[DataProvider('dataDeleteLinksOfDisabledCreator')]
	public function testDeleteLinksOfDisabledCreator(int $shareType, bool $isEnabled, bool $isHidden, bool $isDeleted): void {
		$share = Share::fromParams(['id' => 1, 'formId' => 7, 'shareType' => $shareType, 'shareWith' => 'target', 'createdBy' => 'gone']);
		$this->shareMapper->method('findByCreator')->with('gone')->willReturn([$share]);
		$this->formMapper->method('findTeamIds')->willReturn([7 => 'team1']);
		$this->configService->method('getHideDisabledUserShares')->willReturn($isHidden);
		$this->userManager->method('get')->with('gone')->willReturn($this->createConfiguredMock(IUser::class, ['isEnabled' => $isEnabled]));
		$this->shareMapper->expects($isDeleted ? $this->once() : $this->never())->method('delete')->with($share);
		$this->auditLogger->expects($isDeleted ? $this->once() : $this->never())->method('logShare')
			->with(Operation::ShareDeleted, $this->anything(), $share, ['teamId' => 'team1']);

		$this->formsService->deleteLinksOfDisabledCreator('gone');
	}

	public function testClearCreator(): void {
		$share = Share::fromParams(['id' => 1, 'formId' => 7, 'shareType' => IShare::TYPE_USER, 'shareWith' => 'alice', 'createdBy' => 'gone']);
		$this->formMapper->expects($this->once())->method('clearCreator')->with('gone');
		$this->formMapper->method('findTeamIds')->with([7])->willReturn([7 => 'team1']);
		$this->shareMapper->method('findByCreator')->with('gone')->willReturn([$share]);
		$this->shareMapper->expects($this->once())->method('update')->with($share);
		$this->auditLogger->expects($this->once())->method('logShare')
			->with(Operation::ShareUpdated, $this->anything(), $share, ['previousCreatedBy' => 'gone', 'teamId' => 'team1']);

		$this->formsService->clearCreator('gone');

		$this->assertNull($share->getCreatedBy());
	}

	public function testRestoreForm(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'currentUser', 'deletedAt' => 1000, 'state' => Constants::FORM_STATE_ARCHIVED]);
		$this->configService->method('getTrashRetentionDays')->willReturn(30);
		$this->formMapper->expects($this->once())->method('restoreFromTrash')
			->with(7, 1000, $this->callback(fn (int $notBefore): bool => abs(time() - 30 * 86400 - $notBefore) <= 5))
			->willReturn(true);
		$this->uploadedFilesShareService->expects($this->once())->method('addAllForForm')->with($form);
		$this->auditLogger->expects($this->once())->method('log')->with(
			Operation::FormRestored,
			'Form %s of "%s" was restored from the trash',
			['formId' => 7, 'ownerId' => 'currentUser'],
		);

		$this->formsService->restoreForm($form);

		$this->assertNull($form->getDeletedAt());
		$this->assertSame(Constants::FORM_STATE_ARCHIVED, $form->getState());
	}

	public function testRestoreFormLockedByOtherUser(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'currentUser', 'deletedAt' => 1000, 'lockedBy' => 'otherUser', 'lockedUntil' => 0]);

		$this->formMapper->expects($this->never())->method('restoreFromTrash');

		$this->expectException(OCSForbiddenException::class);
		$this->formsService->restoreForm($form);
	}

	public function testRestoreFormChangedSinceLoading(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'currentUser', 'deletedAt' => 1000]);

		$this->formMapper->expects($this->once())->method('restoreFromTrash')->willReturn(false);
		$this->uploadedFilesShareService->expects($this->never())->method('addAllForForm');
		$this->auditLogger->expects($this->never())->method('log');

		$this->expectException(OCSNotFoundException::class);
		$this->formsService->restoreForm($form);
	}

	public function testGetPermanentDeletionTime(): void {
		$this->configService->method('getTrashRetentionDays')->willReturn(2);

		$this->assertNull($this->formsService->getPermanentDeletionTime(Form::fromParams(['id' => 7])));
		$this->assertSame(1000 + 2 * 86400, $this->formsService->getPermanentDeletionTime(Form::fromParams(['id' => 7, 'deletedAt' => 1000])));
	}

	public function testGetFormIfAllowedLeavesOutTrashedForms(): void {
		$this->formMapper->expects($this->once())
			->method('findById')
			->with(7, false)
			->willThrowException(new DoesNotExistException('not found'));

		$this->expectException(NoSuchFormException::class);
		$this->expectExceptionCode(Http::STATUS_NOT_FOUND);
		$this->formsService->getFormIfAllowed(7, Constants::PERMISSION_SUBMIT);
	}

	public function testGetFormIfAllowedReturnsTrashedFormToOwner(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'currentUser', 'deletedAt' => 1000]);
		$this->formMapper->method('findById')->with(7, true)->willReturn($form);

		$this->assertSame($form, $this->formsService->getFormIfAllowed(7, Constants::PERMISSION_SUBMIT, true));
	}

	public function testGetFormIfAllowedHidesTrashedFormFromOtherUsers(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'owner', 'deletedAt' => 1000, 'access' => ['permitAllUsers' => true, 'showToAllUsers' => false]]);
		$this->formMapper->method('findById')->with(7, true)->willReturn($form);
		$this->shareMapper->method('findByForm')->willReturn([]);
		$this->configService->method('getAllowPermitAll')->willReturn(true);

		$this->expectException(NoSuchFormException::class);
		$this->expectExceptionCode(Http::STATUS_NOT_FOUND);
		$this->expectExceptionMessage('Could not find form');
		$this->formsService->getFormIfAllowed(7, Constants::PERMISSION_SUBMIT, true);
	}

	public static function dataGetReadOnlyAnswers(): array {
		return [
			'link of the form' => ['token', 5, [1 => ['A']]],
			'link of another form' => ['token', 6, []],
			'unknown link' => ['unknown', 5, []],
			'no link' => ['', 5, []],
		];
	}

	#[DataProvider('dataGetReadOnlyAnswers')]
	public function testGetReadOnlyAnswers(string $hash, int $formId, array $expected): void {
		$share = new Share();
		$share->setFormId(5);
		$share->setReadOnlyAnswers([1 => ['A']]);
		$this->configService->method('getAllowPublicLink')->willReturn(true);
		$this->shareMapper->method('findPublicShareByHash')
			->willReturnCallback(static fn (string $hash): Share => $hash === 'token' ? $share : throw new DoesNotExistException('not found'));

		$this->assertSame($expected, $this->formsService->getReadOnlyAnswers($formId, $hash));
	}
}
