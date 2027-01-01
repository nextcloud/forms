<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Controller;

use OCA\Circles\Model\Circle;
use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
use OCA\Forms\Constants;
use OCA\Forms\Controller\ShareApiController;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Share;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Exception\NoSuchFormException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\SubmissionService;
use OCA\Forms\Service\UploadedFilesShareService;
use OCA\Forms\Tests\Unit\AuditLog\AuditEvents;
use OCA\Forms\Tests\Unit\UserFolderMockTrait;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\IMapperException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\ISecureRandom;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;
use Throwable;

interface MapperException extends Throwable, IMapperException {
};

class ShareApiControllerTest extends TestCase {
	use UserFolderMockTrait;

	private ShareApiController $shareApiController;
	private FormMapper|MockObject $formMapper;
	private ShareMapper|MockObject $shareMapper;
	private ConfigService|MockObject $configService;
	private FormsService|MockObject $formsService;
	private IGroupManager|MockObject $groupManager;
	private LoggerInterface|MockObject $logger;
	private IRequest|MockObject $request;
	private IUserManager|MockObject $userManager;
	private ISecureRandom|MockObject $secureRandom;
	private CirclesService|MockObject $circlesService;
	private SubmissionService|MockObject $submissionService;
	private FilePathHelper $filePathHelper;
	private IRootFolder|MockObject $rootFolder;
	private IFilenameValidator|MockObject $filenameValidator;
	private IManager|MockObject $shareManager;
	private UploadedFilesShareService $uploadedFilesShareService;
	private IEventDispatcher|MockObject $eventDispatcher;
	/** @var list<object> */
	private array $dispatchedEvents = [];

	private bool $canEditShare = true;
	/** @var list<string> permissions of the current user on every form */
	private array $permissions = Constants::PERMISSION_ALL;

	public function setUp(): void {
		parent::setUp();

		$this->formMapper = $this->createMock(FormMapper::class);
		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->formsService->method('canEditShare')->willReturnCallback(fn (): bool => $this->canEditShare);
		$this->formsService->method('getPermissions')->willReturnCallback(fn (): array => $this->permissions);
		$this->formsService->method('isOwningTeam')
			->willReturnCallback(fn (Form $form, int $type, string $with): bool => $form->getTeamId() !== null && $type === IShare::TYPE_CIRCLE && $with === $form->getTeamId());
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->request = $this->createMock(IRequest::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->secureRandom = $this->createMock(ISecureRandom::class);
		$this->circlesService = $this->createMock(CirclesService::class);
		$this->submissionService = $this->createMock(SubmissionService::class);

		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->filenameValidator = $this->createMock(IFilenameValidator::class);
		$this->filenameValidator->method('sanitizeFilename')
			->willReturnCallback(static fn (string $fileName, string $replacement): string => str_replace(['/', '\\'], $replacement, trim($fileName)));
		$this->filePathHelper = new FilePathHelper($this->rootFolder, $this->filenameValidator, $this->circlesService, $this->createMock(\OCP\BackgroundJob\IJobList::class));
		$this->shareManager = $this->createMock(IManager::class);
		$this->uploadedFilesShareService = new UploadedFilesShareService(
			$this->filePathHelper,
			$this->shareManager,
			$this->shareMapper,
			$this->createConfiguredMock(IUserSession::class, ['getUser' => $this->createConfiguredMock(IUser::class, ['getUID' => 'currentUser'])]),
			$this->userManager,
			$this->logger,
			$this->createMock(\OCP\BackgroundJob\IJobList::class),
		);

		$this->dispatchedEvents = [];
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (object $event): void {
				$this->dispatchedEvents[] = $event;
			});

		$this->shareApiController = new ShareApiController(
			'forms',
			$this->request,
			$this->formMapper,
			$this->shareMapper,
			$this->configService,
			$this->formsService,
			$this->groupManager,
			$this->logger,
			$this->userManager,
			$this->secureRandom,
			$this->circlesService,
			$this->uploadedFilesShareService,
			new AuditLogger($this->eventDispatcher),
			$this->submissionService,
			'currentUser',
		);
	}

	public static function dataShareCreator(): array {
		return [
			'personal form' => [null, null],
			'team form' => ['team1', 'currentUser'],
		];
	}

	#[DataProvider('dataShareCreator')]
	public function testNewShareStoresItsCreatorOnTeamForms(?string $teamId, ?string $expected): void {
		$this->formsService->method('getFormIfAllowed')->with(5, Constants::FORM_ACTION_SHARE)
			->willReturn(Form::fromParams(['id' => 5, 'ownerId' => 'owner', 'teamId' => $teamId]));
		$this->userManager->method('get')->willReturn($this->createMock(IUser::class));
		$this->shareMapper->expects($this->once())->method('insert')->willReturnCallback(function (Share $share): Share {
			$share->setId(13);
			return $share;
		});

		$data = $this->shareApiController->newShare(5, IShare::TYPE_USER, 'user1')->getData();

		$this->assertSame($expected, $data['createdBy']);
		$this->assertTrue($data['canEdit']);
		$this->assertAuditLogged([[Operation::ShareCreated, 'Share %s of form %s was created', [
			'shareId' => 13,
			'formId' => 5,
			'shareType' => IShare::TYPE_USER,
			'shareWith' => 'user1',
			'permissions' => $data['permissions'],
			...($teamId === null ? [] : ['createdBy' => 'currentUser', 'teamId' => $teamId]),
		]]]);
	}

	public function testNewShareRefusesAPermissionTheUserDoesNotHave(): void {
		$this->permissions = Constants::PERMISSIONS_TEAM_MEMBER;
		$this->formsService->method('getFormIfAllowed')->willReturn(Form::fromParams(['id' => 5, 'teamId' => 'team1']));
		$this->shareMapper->expects($this->never())->method('insert');

		$permissions = [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS, Constants::PERMISSION_RESULTS_DELETE];
		try {
			$this->shareApiController->newShare(5, IShare::TYPE_USER, 'user1', $permissions);
			$this->fail('The share was not refused');
		} catch (OCSForbiddenException) {
			$this->assertAuditLogged([[Operation::ShareRefused, 'Sharing form %s with permissions the user does not have was refused', [
				'formId' => 5,
				'permissions' => $permissions,
				'teamId' => 'team1',
			]]]);
		}
	}

	public static function dataKeptPermissions(): array {
		return ['kept' => [[Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS, Constants::PERMISSION_RESULTS_DELETE], true], 'granted' => [[Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS], false]];
	}

	#[DataProvider('dataKeptPermissions')]
	public function testUpdateShareKeepsAPermissionTheUserDoesNotHave(array $previous, bool $allowed): void {
		$this->permissions = Constants::PERMISSIONS_TEAM_MEMBER;
		$this->formsService->method('getFormIfAllowed')->willReturn(Form::fromParams(['id' => 5, 'teamId' => 'team1']));
		$share = Share::fromParams(['id' => 8, 'formId' => 5, 'shareType' => IShare::TYPE_USER, 'shareWith' => 'user1', 'createdBy' => 'currentUser']);
		$share->setPermissions($previous);
		$this->shareMapper->method('findById')->willReturn($share);
		$this->shareMapper->expects($allowed ? $this->once() : $this->never())->method('update')->willReturnArgument(0);

		if (!$allowed) {
			$this->expectException(OCSForbiddenException::class);
		}
		$this->shareApiController->updateShare(5, 8, ['permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS, Constants::PERMISSION_RESULTS_DELETE]]);
	}

	#[TestWith([IShare::TYPE_CIRCLE, 'team1'])]
	#[TestWith([IShare::TYPE_USER, 'currentUser'])]
	public function testNewShareRefusesTheTeamThatOwnsTheFormAndOneself(int $shareType, string $shareWith): void {
		$this->formsService->method('getFormIfAllowed')->willReturn(Form::fromParams(['id' => 5, 'teamId' => 'team1']));
		$this->userManager->method('get')->willReturn($this->createMock(IUser::class));
		$this->shareMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->shareApiController->newShare(5, $shareType, $shareWith);
	}

	public static function dataChangesOfAShare(): array {
		return [
			'permissions' => [['permissions' => [Constants::PERMISSION_SUBMIT]]],
			'token' => [['token' => 'abcdefgh12345678']],
			'read-only answers' => [['readOnlyAnswers' => null]],
			'deletion' => [null],
		];
	}

	#[DataProvider('dataChangesOfAShare')]
	public function testRefusesToChangeAShareOfSomeoneElse(?array $keyValuePairs): void {
		$this->canEditShare = false;
		$this->configService->method('getAllowCustomPublicToken')->willReturn(true);
		$this->formsService->method('getFormIfAllowed')->willReturn(Form::fromParams(['id' => 5, 'teamId' => 'team1']));
		$this->shareMapper->method('findById')->willReturn(Share::fromParams(['id' => 8, 'formId' => 5, 'shareType' => IShare::TYPE_LINK, 'shareWith' => 'hash', 'createdBy' => 'other']));
		$this->shareMapper->expects($this->never())->method('update');
		$this->shareMapper->expects($this->never())->method('delete');

		try {
			$keyValuePairs === null
				? $this->shareApiController->deleteShare(5, 8)
				: $this->shareApiController->updateShare(5, 8, $keyValuePairs);
			$this->fail('The change was not refused');
		} catch (OCSForbiddenException) {
			$this->assertAuditLogged([[Operation::ShareRefused, 'Changing share %s of form %s was refused', [
				'shareId' => 8,
				'formId' => 5,
				'shareType' => IShare::TYPE_LINK,
				'permissions' => [Constants::PERMISSION_SUBMIT],
				'createdBy' => 'other',
				'teamId' => 'team1',
			]]]);
		}
	}

	public function testUpdateShareRefusesAPermissionTheUserDoesNotHave(): void {
		$this->permissions = Constants::PERMISSIONS_TEAM_MEMBER;
		$this->formsService->method('getFormIfAllowed')->willReturn(Form::fromParams(['id' => 5, 'teamId' => 'team1']));
		$this->shareMapper->method('findById')->willReturn(Share::fromParams(['id' => 8, 'formId' => 5, 'shareType' => IShare::TYPE_USER, 'shareWith' => 'user1', 'createdBy' => 'currentUser']));
		$this->shareMapper->expects($this->never())->method('update');

		$this->expectException(OCSForbiddenException::class);
		$this->shareApiController->updateShare(5, 8, ['permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS, Constants::PERMISSION_RESULTS_DELETE]]);
	}

	public static function dataChangesWhileFilesAreMoved(): array {
		$results = [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS];
		return [
			'results removed' => [['permissions' => [Constants::PERMISSION_SUBMIT]], true, 1],
			'results kept' => [['permissions' => $results], true, 0],
			'permission added' => [['permissions' => [...$results, Constants::PERMISSION_EDIT]], false, 0],
			'read-only answers' => [['readOnlyAnswers' => null], false, 0],
			'permissions and read-only answers' => [['permissions' => [Constants::PERMISSION_SUBMIT], 'readOnlyAnswers' => null], false, 0],
			'deletion' => [null, true, 1],
		];
	}

	#[DataProvider('dataChangesWhileFilesAreMoved')]
	public function testOnlyAccessIsRemovedWhileFilesAreMoved(?array $keyValuePairs, bool $isAllowed, int $removedFilesShares): void {
		$form = Form::fromParams(['id' => 5, 'ownerId' => 'currentUser']);
		$form->lockForMovingFiles();
		$share = Share::fromParams(['id' => 8, 'formId' => 5, 'shareType' => IShare::TYPE_USER, 'shareWith' => 'user1']);
		$share->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS, Constants::PERMISSION_RESULTS_DELETE]);
		$this->formsService->method('getFormIfAllowed')->willReturn($form);
		$this->formsService->method('obtainFormLock')->willThrowException(new OCSForbiddenException('locked'));
		$this->formsService->expects($isAllowed ? $this->once() : $this->never())->method('obtainFormLockToRemoveAccess')->with($form);
		$this->shareMapper->method('findById')->willReturn($share);
		$this->shareMapper->method('update')->willReturnArgument(0);
		$this->shareManager->expects($this->never())->method('newShare');
		$this->rootFolder->expects($this->exactly($removedFilesShares))->method('getUserFolder')->with('currentUser');

		if (!$isAllowed) {
			$this->expectException(OCSForbiddenException::class);
		}
		$keyValuePairs === null
			? $this->shareApiController->deleteShare(5, 8)
			: $this->shareApiController->updateShare(5, 8, $keyValuePairs);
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

	public static function dataValidNewShare() {
		return [
			'newUserShare' => [
				'shareType' => IShare::TYPE_USER,
				'shareWith' => 'user1',
				'permissions' => [Constants::PERMISSION_SUBMIT],
				'expected' => [
					'id' => 13,
					'formId' => 5,
					'shareType' => 0,
					'shareWith' => 'user1',
					'permissions' => [Constants::PERMISSION_SUBMIT],
					'createdBy' => null,
					'readOnlyAnswers' => null,
					'displayName' => 'user1 DisplayName',
					'canEdit' => true,
				]
			],
			'newGroupShare' => [
				'shareType' => IShare::TYPE_GROUP,
				'shareWith' => 'group1',
				'permissions' => [Constants::PERMISSION_RESULTS, Constants::PERMISSION_SUBMIT],
				'expected' => [
					'id' => 13,
					'formId' => 5,
					'shareType' => 1,
					'shareWith' => 'group1',
					'permissions' => [Constants::PERMISSION_RESULTS, Constants::PERMISSION_SUBMIT],
					'createdBy' => null,
					'readOnlyAnswers' => null,
					'displayName' => 'group1 DisplayName',
					'canEdit' => true,
				]
			],
			'newCircleShare' => [
				'shareType' => IShare::TYPE_CIRCLE,
				'shareWith' => 'circle1',
				'permissions' => [Constants::PERMISSION_RESULTS, Constants::PERMISSION_SUBMIT],
				'expected' => [
					'id' => 13,
					'formId' => 5,
					'shareType' => 7,
					'shareWith' => 'circle1',
					'permissions' => [Constants::PERMISSION_RESULTS, Constants::PERMISSION_SUBMIT],
					'createdBy' => null,
					'readOnlyAnswers' => null,
					'displayName' => 'circle1 DisplayName',
					'canEdit' => true,
				]
			],
		];
	}
	/**
	 * Test valid shares
	 * @dataProvider dataValidNewShare
	 *
	 * @param int $shareType
	 * @param string $shareWith
	 * @param array $expected
	 */
	public function testValidNewShare(int $shareType, string $shareWith, array $permissions, array $expected) {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with('5')
			->willReturn($form);

		$this->userManager->expects($shareType === IShare::TYPE_USER ? $this->once() : $this->never())
			->method('get')
			->with($shareWith)
			->willReturn($this->createMock(IUser::class));

		$this->groupManager->expects($shareType === IShare::TYPE_GROUP ? $this->once() : $this->never())
			->method('get')
			->with($shareWith)
			->willReturn($this->createMock(IGroup::class));

		$this->circlesService->expects($shareType === IShare::TYPE_CIRCLE ? $this->once() : $this->never())
			->method('isCirclesEnabled')
			->willReturn(true);
		$this->circlesService->expects($shareType === IShare::TYPE_CIRCLE ? $this->once() : $this->never())
			->method('getVisibleCircle')
			->with($shareWith)
			->willReturn($this->createMock(Circle::class));

		$grantsResults = in_array(Constants::PERMISSION_RESULTS, $permissions, true);
		$uploadFolder = $this->createMock(Folder::class);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('get')->willReturn($uploadFolder);
		$this->rootFolder->expects($grantsResults ? $this->once() : $this->never())
			->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);
		$folderShare = $this->createMock(IShare::class);
		$folderShare->expects($grantsResults ? $this->once() : $this->never())
			->method('setSharedWith')
			->with($shareWith);
		$this->shareManager->method('newShare')->willReturn($folderShare);
		$this->shareManager->expects($grantsResults ? $this->once() : $this->never())
			->method('createShare')
			->with($folderShare);

		$share = new Share();
		$share->setFormId(5);
		$share->setShareType($shareType);
		$share->setShareWith($shareWith);
		$share->setPermissions($permissions);
		$shareWithId = clone $share;
		$shareWithId->setId(13);
		$this->shareMapper->expects($this->once())
			->method('insert')
			->with($share)
			->willReturn($shareWithId);

		$this->formsService->expects($this->once())
			->method('getShareDisplayName')
			->with($shareWithId->read())
			->willReturn($shareWith . ' DisplayName');

		// Share Form '5' to 'user1' of share-type 'user=0'
		$expectedResponse = new DataResponse($expected, Http::STATUS_CREATED);
		$this->assertEquals($expectedResponse, $this->shareApiController->newShare(5, $shareType, $shareWith, $permissions));
		$this->assertAuditLogged([
			[Operation::ShareCreated, 'Share %s of form %s was created', [
				'shareId' => 13,
				'formId' => 5,
				'shareType' => $shareType,
				'shareWith' => $shareWith,
				'permissions' => $permissions,
			]],
		]);
	}

	public static function dataNewLinkShare() {
		return [
			'newLinkShare' => [
				'shareType' => IShare::TYPE_LINK,
				'shareWith' => '',
				'permissions' => [Constants::PERMISSION_SUBMIT],
				'exception' => null,
				'expected' => [
					'id' => 13,
					'formId' => 5,
					'shareType' => 3,
					'shareWith' => 'abcdefgh',
					'permissions' => [Constants::PERMISSION_SUBMIT],
					'createdBy' => null,
					'readOnlyAnswers' => null,
					'displayName' => '',
					'canEdit' => true,
				]
			],
			'invalid-permissions' => [
				'shareType' => IShare::TYPE_LINK,
				'shareWith' => '',
				// Creating a new share must fail as PERMISSION_RESULTS is not allowed for link shares
				'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS],
				'exception' => '\OCP\AppFramework\OCS\OCSBadRequestException',
				'expected' => []
			],
			'keyed-permissions' => [
				'shareType' => IShare::TYPE_LINK,
				'shareWith' => '',
				'permissions' => [1 => Constants::PERMISSION_SUBMIT],
				'exception' => OCSBadRequestException::class,
				'expected' => []
			],
		];
	}
	/**
	 * Test valid Link shares
	 * @dataProvider dataNewLinkShare
	 *
	 * @param int $shareType
	 * @param string $shareWith
	 * @param array $expected
	 */
	public function testNewLinkShare(int $shareType, string $shareWith, array $permissions, ?string $exception, array $expected) {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with('5')
			->willReturn($form);

		$this->secureRandom->expects($this->any())
			->method('generate')
			->willReturn('abcdefgh');

		$share = new Share();
		$share->setFormId(5);
		$share->setPermissions([Constants::PERMISSION_SUBMIT]);
		$share->setShareType($shareType);
		if ($shareWith === '') {
			$share->setShareWith('abcdefgh');
		} else {
			$share->setShareWith($shareWith);
		}
		$shareWithId = clone $share;
		$shareWithId->setId(13);
		$this->shareMapper->expects($exception === null ? $this->once() : $this->any())
			->method('insert')
			->with($share)
			->willReturn($shareWithId);

		$this->configService->expects($exception === null ? $this->once() : $this->any())
			->method('getAllowPublicLink')
			->willReturn(true);

		$this->formsService->expects($exception === null ? $this->once() : $this->any())
			->method('getShareDisplayName')
			->with($shareWithId->read())
			->willReturn('');

		$this->shareMapper->expects($exception === null ? $this->once() : $this->any())
			->method('findPublicShareByHash')
			->will($this->throwException(new DoesNotExistException('Not found.')));

		if ($exception === null) {
			// Share the form.
			$expectedResponse = new DataResponse($expected, Http::STATUS_CREATED);
			$this->assertEquals($expectedResponse, $this->shareApiController->newShare(5, $shareType, $shareWith, $permissions));
			$this->assertAuditLogged([
				[Operation::ShareCreated, 'Share %s of form %s was created', [
					'shareId' => 13,
					'formId' => 5,
					'shareType' => IShare::TYPE_LINK,
					'permissions' => $permissions,
				]],
			]);
		} else {
			$this->expectNoAuditLog();
			$this->expectException($exception);
			$this->shareApiController->newShare(5, $shareType, $shareWith, $permissions);
		}
	}

	/**
	 * Test a random link hash, that is already existing.
	 */
	public function testNewLinkShare_ExistingHash() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with('5')
			->willReturn($form);

		$this->configService->expects($this->once())
			->method('getAllowPublicLink')
			->willReturn(true);

		$this->secureRandom->expects($this->any())
			->method('generate')
			->willReturn('abcdefgh');

		$this->shareMapper->expects($this->once())
			->method('findPublicShareByHash')
			->with('abcdefgh')
			->willReturn(new Share());

		$this->shareMapper->expects($this->never())
			->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->shareApiController->newShare(5, IShare::TYPE_LINK, '');
	}

	/**
	 * Test a random link hash, that is already existing.
	 */
	public function testNewLinkShare_PublicLinkNotAllowed() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->configService->expects($this->once())
			->method('getAllowPublicLink')
			->willReturn(false);

		$this->shareMapper->expects($this->never())
			->method('insert');

		$this->expectException(OCSForbiddenException::class);
		$this->shareApiController->newShare(5, IShare::TYPE_LINK, '');
	}

	/**
	 * Test an unused (but existing) Share-Type
	 */
	public function testBadShareType() {
		$this->expectException(OCSBadRequestException::class);

		// Share Form '5' to 'user1' of share-type 'deck_user=13'
		$this->shareApiController->newShare(5, 13, 'user1');
	}

	/**
	 * Test unknown user
	 */
	public function testBadUserShare() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with('5')
			->willReturn($form);

		$this->userManager->expects($this->once())
			->method('get')
			->with('noUser')
			->willReturn(null);

		$this->expectException(OCSBadRequestException::class);

		// Share Form '5' to 'noUser' of share-type 'user=0'
		$this->shareApiController->newShare(5, 0, 'noUser');
	}

	/**
	 * Test unknown group
	 */
	public function testBadGroupShare() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with('5')
			->willReturn($form);

		$this->groupManager->expects($this->once())
			->method('get')
			->with('noGroup')
			->willReturn(null);

		$this->expectException(OCSBadRequestException::class);

		// Share Form '5' to 'noGroup' of share-type 'group=1'
		$this->shareApiController->newShare(5, 1, 'noGroup');
	}

	/**
	 * Test unknown circle
	 */
	public function testBadCircleShare() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with('5')
			->willReturn($form);

		$this->circlesService->expects($this->once())
			->method('isCirclesEnabled')
			->willReturn(true);
		$this->circlesService->expects($this->never())
			->method('getCircle');
		$this->circlesService->expects($this->once())
			->method('getVisibleCircle')
			->with('noCircle')
			->willReturn(null);
		$this->shareMapper->expects($this->never())
			->method('insert');

		$this->expectException(OCSBadRequestException::class);

		// Share Form '5' to 'noCircle'
		$this->shareApiController->newShare(5, IShare::TYPE_CIRCLE, 'noCircle');
	}

	/**
	 * Sharing to circle while circles are disabled
	 */
	public function testCirclesShare_circlesAppDisabled() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with('5')
			->willReturn($form);

		$this->circlesService->expects($this->once())
			->method('isCirclesEnabled')
			->willReturn(false);

		$this->expectException(OCSBadRequestException::class);

		// Share Form '5' to 'noCircle'
		$this->shareApiController->newShare(5, IShare::TYPE_CIRCLE, 'noCircle');
	}

	/**
	 * Sharing a non-existing form.
	 */
	public function testShareUnknownForm() {
		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with('5')
			->willThrowException(new OCSNotFoundException('Form not found'));
		;

		$this->expectException(OCSNotFoundException::class);
		$this->shareApiController->newShare(5, 0, 'user1');
	}

	/**
	 * Share form of other owner
	 */
	public function testShareForeignForm() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('someOtherUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with('5')
			->willThrowException(new NoSuchFormException('This form is not owned by the current user'));

		$this->expectException(NoSuchFormException::class);
		$this->shareApiController->newShare(5, 0, 'user1');
	}

	/**
	 * Delete a share.
	 */
	public function testDeleteShare() {
		$share = new Share();
		$share->setId(8);
		$share->setFormId(5);
		$this->shareMapper->expects($this->once())
			->method('findById')
			->with('8')
			->willReturn($share);

		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');
		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with('5')
			->willReturn($form);

		$this->shareMapper->expects($this->once())
			->method('delete')
			->with($share);
		$this->formsService->expects($this->once())
			->method('unlinkFileOfRevokedShare')
			->with($form, $share);
		$this->formsService->expects($this->once())
			->method('removeFormFavoritesAndLabelsWithoutAccess')
			->with($form, $share);

		$response = new DataResponse(8);
		$this->assertEquals($response, $this->shareApiController->deleteShare(5, 8));
		$this->assertAuditLogged([
			[Operation::ShareDeleted, 'Share %s of form %s was deleted', [
				'shareId' => 8,
				'formId' => 5,
				'permissions' => [Constants::PERMISSION_SUBMIT],
			]],
		]);
	}

	/**
	 * Delete share that had results permission — Files share must be cleaned up.
	 */
	public function testDeleteShare_cleansUpFileShare(): void {
		$share = new Share();
		$share->setId(8);
		$share->setFormId(5);
		$share->setShareType(IShare::TYPE_USER);
		$share->setShareWith('collaborator');
		$share->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]);

		$this->shareMapper->expects($this->once())
			->method('findById')
			->with('8')
			->willReturn($share);

		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');
		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with('5')
			->willReturn($form);

		// Mock the uploaded files folder lookup by form id
		$folder = $this->createMock(Folder::class);
		$folder->method('getName')->willReturn('5 - form');
		$formsFolder = $this->createMock(Folder::class);
		$formsFolder->method('getDirectoryListing')->willReturn([$folder]);

		$userFolder = $this->createUserFolderMock();
		$userFolder->expects($this->once())
			->method('get')
			->with(Constants::FILES_FOLDER)
			->willReturn($formsFolder);

		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		// Mock finding and deleting the matching Files share
		$fileShare = $this->createMock(IShare::class);
		$fileShare->method('getSharedWith')->willReturn('collaborator');
		$this->shareManager->expects($this->once())
			->method('getSharesBy')
			->with('currentUser', IShare::TYPE_USER, $folder)
			->willReturn([$fileShare]);
		$this->shareManager->expects($this->once())
			->method('deleteShare')
			->with($fileShare);

		$this->shareMapper->expects($this->once())
			->method('delete')
			->with($share);

		$response = new DataResponse(8);
		$this->assertEquals($response, $this->shareApiController->deleteShare(5, 8));
	}

	/**
	 * Delete share without results permission — no file share cleanup needed.
	 */
	public function testDeleteShare_noResultsPermission_skipsFileShareCleanup(): void {
		$share = new Share();
		$share->setId(8);
		$share->setFormId(5);
		$share->setShareType(IShare::TYPE_USER);
		$share->setShareWith('collaborator');
		$share->setPermissions([Constants::PERMISSION_SUBMIT]);

		$this->shareMapper->expects($this->once())
			->method('findById')
			->with('8')
			->willReturn($share);

		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');
		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with('5')
			->willReturn($form);

		// No file share interactions expected
		$this->shareManager->expects($this->never())->method('getSharesBy');
		$this->shareManager->expects($this->never())->method('deleteShare');

		$this->shareMapper->expects($this->once())
			->method('delete')
			->with($share);

		$response = new DataResponse(8);
		$this->assertEquals($response, $this->shareApiController->deleteShare(5, 8));
	}

	/**
	 * Delete Non-existing share.
	 */
	public function testDeleteUnknownShare() {
		$this->shareMapper->expects($this->once())
			->method('findById')
			->with('8')
			->will($this->throwException(new DoesNotExistException('Share not found')));
		;

		$this->expectException(OCSNotFoundException::class);
		$this->shareApiController->deleteShare(1, 8);
	}

	/**
	 * Delete share from form of other owner.
	 */
	public function testDeleteForeignShare() {
		$share = new Share();
		$share->setId(8);
		$share->setFormId(5);

		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('someOtherUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with('5')
			->willThrowException(new NoSuchFormException('This form is not owned by the current user'));

		$this->expectNoAuditLog();
		$this->expectException(NoSuchFormException::class);
		$this->shareApiController->deleteShare(5, 8);
	}

	public static function dataUpdateShare() {
		return [
			'valid-permissions' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => 0,
					'shareWith' => 'user1',
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => [Constants::PERMISSION_RESULTS, Constants::PERMISSION_SUBMIT]
				],
				'expected' => 1,
				'exception' => null
			],
			'valid-permissions-share-delete' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => 0,
					'shareWith' => 'user1',
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => [Constants::PERMISSION_RESULTS, Constants::PERMISSION_RESULTS_DELETE, Constants::PERMISSION_SUBMIT]
				],
				'expected' => 1,
				'exception' => null
			],
			'revoke-results' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => 0,
					'shareWith' => 'user1',
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'expected' => 1,
				'exception' => null,
				'unlinksFile' => true,
			],
			'link-share-allows-embed' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => IShare::TYPE_LINK,
					'shareWith' => 'somehash',
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EMBED]
				],
				'expected' => 1,
				'exception' => null,
			],
			'link-share-allows-results-summary' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => IShare::TYPE_LINK,
					'shareWith' => 'somehash',
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY]
				],
				'expected' => 1,
				'exception' => null,
			],
			'link-share-allows-embed-and-results-summary' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => IShare::TYPE_LINK,
					'shareWith' => 'somehash',
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EMBED]
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EMBED, Constants::PERMISSION_RESULTS_SUMMARY]
				],
				'expected' => 1,
				'exception' => null,
			],
			'link-share-allows-results-responses' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => IShare::TYPE_LINK,
					'shareWith' => 'somehash',
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY]
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY, Constants::PERMISSION_RESULTS_RESPONSES]
				],
				'expected' => 1,
				'exception' => null,
			],
			'link-share-rejects-results-responses-without-summary' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => IShare::TYPE_LINK,
					'shareWith' => 'somehash',
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_RESPONSES]
				],
				'expected' => null,
				'exception' => OCSBadRequestException::class,
			],
			'rejects-keyed-permissions' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => IShare::TYPE_LINK,
					'shareWith' => 'somehash',
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => [1 => Constants::PERMISSION_SUBMIT]
				],
				'expected' => null,
				'exception' => OCSBadRequestException::class,
			],
			'user-share-rejects-results-responses' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => IShare::TYPE_USER,
					'shareWith' => 'user1',
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY, Constants::PERMISSION_RESULTS_RESPONSES]
				],
				'expected' => null,
				'exception' => OCSBadRequestException::class,
			],
			'link-share-rejects-results' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => IShare::TYPE_LINK,
					'shareWith' => 'somehash',
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY, Constants::PERMISSION_RESULTS]
				],
				'expected' => null,
				'exception' => OCSBadRequestException::class,
			],
			'user-share-rejects-results-summary' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => IShare::TYPE_USER,
					'shareWith' => 'user1',
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_SUMMARY]
				],
				'expected' => null,
				'exception' => OCSBadRequestException::class,
			],
			'no-permission' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => 0,
					'shareWith' => 'user1',
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => []
				],
				'expected' => null,
				'exception' => OCSBadRequestException::class,
			],
			'invalid-permission-missing-submit' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => 0,
					'shareWith' => 'user1',
					'permissions' => [Constants::PERMISSION_SUBMIT],
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => [Constants::PERMISSION_RESULTS_DELETE],
				],
				'expected' => null,
				'exception' => OCSBadRequestException::class,
			],
			// PERMISSION_RESULTS_DELETE is only allowed if PERMISSION_RESULTS is set
			'invalid-permission-missing-results' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => 0,
					'shareWith' => 'user1',
					'permissions' => [Constants::PERMISSION_SUBMIT],
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS_DELETE],
				],
				'expected' => null,
				'exception' => OCSBadRequestException::class,
			],
			'invalid-permission' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => 0,
					'shareWith' => 'user1',
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'formOwner' => 'currentUser',
				'keyValuePairs' => [
					'permissions' => ['invalid']
				],
				'expected' => null,
				'exception' => OCSBadRequestException::class,
			],
			'invalid-share-type-permission' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => IShare::TYPE_LINK,
					'shareWith' => 'somehash',
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'formOwner' => 'currentUser',
				// PERMISSION_RESULTS is not allowed for TYPE_LINK
				'keyValuePairs' => [
					'permissions' => [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]
				],
				'expected' => null,
				'exception' => OCSBadRequestException::class,
			],
			'form-not-owned' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => IShare::TYPE_LINK,
					'shareWith' => 'somehash',
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'formOwner' => 'otherUser',
				'keyValuePairs' => ['permissions' => [Constants::PERMISSION_SUBMIT]],
				'expected' => null,
				'exception' => NoSuchFormException::class,
			],
			'empty-key-value-pairs' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => IShare::TYPE_LINK,
					'shareWith' => 'somehash',
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'formOwner' => 'otherUser',
				'keyValuePairs' => [],
				'expected' => null,
				'exception' => OCSForbiddenException::class,
			],
			'invalid-key-value-pairs' => [
				'share' => [
					'id' => 1,
					'formId' => 5,
					'shareType' => IShare::TYPE_LINK,
					'shareWith' => 'somehash',
					'permissions' => [Constants::PERMISSION_SUBMIT]
				],
				'formOwner' => 'otherUser',
				'keyValuePairs' => ['formId' => 6],
				'expected' => null,
				'exception' => OCSForbiddenException::class,
			],
		];
	}
	/**
	 * Test update a share
	 * @dataProvider dataUpdateShare
	 */
	public function testUpdateShare(array $share, string $formOwner, array $keyValuePairs, ?int $expected, ?string $exception, bool $unlinksFile = false) {
		$form = new Form();
		$form->setId($share['formId']);
		$form->setOwnerId($formOwner);

		if ($exception === NoSuchFormException::class) {
			$this->formsService->expects($this->once())
				->method('getFormIfAllowed')
				->with($share['formId'])
				->willThrowException(new NoSuchFormException('This form is not owned by the current user'));
		} else {
			$this->formsService->expects($this->once())
				->method('getFormIfAllowed')
				->with($share['formId'])
				->willReturn($form);
		}

		$this->userManager->expects($this->any())
			->method('get')
			->with('otherUser')
			->willReturn($this->createMock(IUser::class));

		$userFolder = $this->createUserFolderMock();

		$file = $this->createMock(File::class);
		$file->expects($this->any())
			->method('getId')
			->willReturn(100);

		$folder = $this->createMock(Folder::class);
		$folder->expects($this->any())
			->method('newFile')
			->willReturn($file);

		$userFolder->expects($this->any())
			->method('get')
			->willReturn($folder);

		// Set expectations on the rootFolder
		$this->rootFolder->expects($this->any())
			->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		$this->shareManager->expects($this->any())
			->method('newShare')
			->willReturn($this->createMock(IShare::class));

		$shareEntity = new Share();
		$shareEntity->setId($share['id']);
		$shareEntity->setFormId($share['formId']);
		$shareEntity->setShareType($share['shareType']);
		$shareEntity->setShareWith($share['shareWith']);
		$shareEntity->setPermissions($share['permissions']);

		if ($exception !== NoSuchFormException::class) {
			$this->shareMapper->expects($this->once())
				->method('findById')
				->with($share['id'])
				->willReturn($shareEntity);
		}

		$this->shareMapper->expects($exception === null ? $this->once() : $this->any())
			->method('update')
			->with($shareEntity)
			->willReturnCallback(fn ($arg) => $arg);

		$this->formsService->expects($unlinksFile ? $this->once() : $this->never())
			->method('unlinkFileOfRevokedShare')
			->with($form, $shareEntity);

		if ($exception === null) {
			$expectedResponse = new DataResponse($expected);
			$this->assertEquals($expectedResponse, $this->shareApiController->updateShare($share['formId'], $share['id'], $keyValuePairs));
			$this->assertAuditLogged([
				[Operation::ShareUpdated, 'Share %s of form %s was updated', [
					'shareId' => $share['id'],
					'formId' => $share['formId'],
					'shareType' => $share['shareType'],
					...($share['shareType'] === IShare::TYPE_LINK ? [] : ['shareWith' => $share['shareWith']]),
					'permissions' => $keyValuePairs['permissions'],
					'tokenChanged' => false,
					'readOnlyAnswersChanged' => false,
				]],
			]);
		} else {
			$this->expectNoAuditLog();
			$this->expectException($exception);
			$this->shareApiController->updateShare($share['formId'], $share['id'], $keyValuePairs);
		}
	}

	/**
	 * Test update a share that does not exist
	 */
	public function testUpdateShare_NotExistingShare() {
		$exception = $this->createMock(MapperException::class);

		$this->shareMapper->expects($this->once())
			->method('findById')
			->with(1337)
			->will($this->throwException($exception));

		$this->logger->expects($this->exactly(2))
			->method('debug');

		$this->expectException(OCSNotFoundException::class);
		$this->shareApiController->updateShare(1, 1337, [Constants::PERMISSION_SUBMIT]);
	}

	/**
	 * Test update a share
	 */
	public function testUpdateShare_NotExistingForm() {
		$share = new Share();
		$share->setId(1337);
		$share->setFormId(7331);
		$share->setShareType(3);
		$share->setShareWith('hash');
		$share->setPermissions([]);

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(7331)
			->willThrowException(new NoSuchFormException('Could not find form'));

		$this->expectException(NoSuchFormException::class);
		$this->shareApiController->updateShare(7331, 1337, [Constants::PERMISSION_SUBMIT]);
	}

	public function testUpdateShareToken() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->configService->expects($this->once())
			->method('getAllowCustomPublicToken')
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(5)
			->willReturn($form);

		$share = new Share();
		$share->setId(8);
		$share->setFormId(5);
		$share->setShareType(IShare::TYPE_LINK);
		$share->setShareWith('abcdefgh');
		$share->setPermissions([Constants::PERMISSION_SUBMIT]);

		$this->shareMapper->expects($this->once())
			->method('findById')
			->with(8)
			->willReturn($share);

		$this->shareMapper->expects($this->once())
			->method('findPublicShareByHash')
			->with('tokenabcd')
			->willThrowException(new DoesNotExistException('Not found'));

		$this->shareMapper->expects($this->once())
			->method('update')
			->willReturnCallback(function (Share $updatedShare) {
				$this->assertSame('tokenabcd', $updatedShare->getShareWith());
				return $updatedShare;
			});

		$response = $this->shareApiController->updateShare(5, 8, ['token' => 'tokenabcd']);
		$this->assertSame(8, $response->getData());
		$this->assertTrue($response->isThrottled());
		$this->assertAuditLogged([
			[Operation::ShareUpdated, 'Share %s of form %s was updated', [
				'shareId' => 8,
				'formId' => 5,
				'shareType' => IShare::TYPE_LINK,
				'permissions' => [Constants::PERMISSION_SUBMIT],
				'tokenChanged' => true,
				'readOnlyAnswersChanged' => false,
			]],
		]);
	}

	public function testUpdateShareIsBruteForceProtected(): void {
		$attributes = (new \ReflectionMethod(ShareApiController::class, 'updateShare'))->getAttributes(BruteForceProtection::class);

		$this->assertCount(1, $attributes);
		$this->assertSame('share', $attributes[0]->newInstance()->getAction());
	}

	public function testUpdateShareToken_CustomTokensDisabled() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(5)
			->willReturn($form);

		$share = new Share();
		$share->setId(8);
		$share->setFormId(5);
		$share->setShareType(IShare::TYPE_LINK);
		$share->setShareWith('abcdefgh');

		$this->shareMapper->expects($this->once())
			->method('findById')
			->with(8)
			->willReturn($share);

		$this->configService->expects($this->once())
			->method('getAllowCustomPublicToken')
			->willReturn(false);

		$this->expectException(OCSForbiddenException::class);
		$this->shareApiController->updateShare(5, 8, ['token' => 'tokenabcd']);
	}

	public function testUpdateShareToken_NonStringToken() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->configService->expects($this->once())
			->method('getAllowCustomPublicToken')
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(5)
			->willReturn($form);

		$share = new Share();
		$share->setId(8);
		$share->setFormId(5);
		$share->setShareType(IShare::TYPE_LINK);
		$share->setShareWith('abcdefgh');

		$this->shareMapper->expects($this->once())
			->method('findById')
			->with(8)
			->willReturn($share);

		$this->shareMapper->expects($this->never())
			->method('findPublicShareByHash');

		$this->expectException(OCSBadRequestException::class);
		$this->shareApiController->updateShare(5, 8, ['token' => 123]);
	}

	public function testUpdateShareToken_ForbiddenForNonLinkShare() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->configService->expects($this->once())
			->method('getAllowCustomPublicToken')
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(5)
			->willReturn($form);

		$share = new Share();
		$share->setId(8);
		$share->setFormId(5);
		$share->setShareType(IShare::TYPE_USER);
		$share->setShareWith('user1');

		$this->shareMapper->expects($this->once())
			->method('findById')
			->with(8)
			->willReturn($share);

		$this->expectException(OCSForbiddenException::class);
		$this->shareApiController->updateShare(5, 8, ['token' => 'tokenabcd']);
	}

	public function testUpdateShareToken_DuplicateHash() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->configService->expects($this->once())
			->method('getAllowCustomPublicToken')
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(5)
			->willReturn($form);

		$currentShare = new Share();
		$currentShare->setId(8);
		$currentShare->setFormId(5);
		$currentShare->setShareType(IShare::TYPE_LINK);
		$currentShare->setShareWith('abcdefgh');

		$existingShare = new Share();
		$existingShare->setId(9);
		$existingShare->setFormId(5);
		$existingShare->setShareType(IShare::TYPE_LINK);
		$existingShare->setShareWith('tokenabcd');

		$this->shareMapper->expects($this->once())
			->method('findById')
			->with(8)
			->willReturn($currentShare);

		$this->shareMapper->expects($this->once())
			->method('findPublicShareByHash')
			->with('tokenabcd')
			->willReturn($existingShare);

		$this->expectException(OCSBadRequestException::class);
		$this->shareApiController->updateShare(5, 8, ['token' => 'tokenabcd']);
	}

	public function testUpdateShareToken_InvalidToken() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->configService->expects($this->once())
			->method('getAllowCustomPublicToken')
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(5)
			->willReturn($form);

		$share = new Share();
		$share->setId(8);
		$share->setFormId(5);
		$share->setShareType(IShare::TYPE_LINK);
		$share->setShareWith('abcdefgh');

		$this->shareMapper->expects($this->once())
			->method('findById')
			->with(8)
			->willReturn($share);

		$this->shareMapper->expects($this->never())
			->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->shareApiController->updateShare(5, 8, ['token' => 'invalid-token']);
	}

	public function testUpdateShareToken_WhitespaceToken() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->configService->expects($this->once())
			->method('getAllowCustomPublicToken')
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(5)
			->willReturn($form);

		$share = new Share();
		$share->setId(8);
		$share->setFormId(5);
		$share->setShareType(IShare::TYPE_LINK);
		$share->setShareWith('abcdefgh');

		$this->shareMapper->expects($this->once())
			->method('findById')
			->with(8)
			->willReturn($share);

		$this->shareMapper->expects($this->never())
			->method('findPublicShareByHash');

		$this->expectException(OCSBadRequestException::class);
		$this->shareApiController->updateShare(5, 8, ['token' => ' customtoken ']);
	}

	public function testUpdateShareToken_SameTokenReturnsEarly() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->configService->expects($this->once())
			->method('getAllowCustomPublicToken')
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(5)
			->willReturn($form);

		$share = new Share();
		$share->setId(8);
		$share->setFormId(5);
		$share->setShareType(IShare::TYPE_LINK);
		$share->setShareWith('sameToken123');

		$this->shareMapper->expects($this->once())
			->method('findById')
			->with(8)
			->willReturn($share);

		$this->shareMapper->expects($this->never())
			->method('findPublicShareByHash');
		$this->shareMapper->expects($this->never())
			->method('update');
		$this->formsService->expects($this->never())
			->method('obtainFormLock');
		$this->expectNoAuditLog();

		$this->assertEquals(new DataResponse(8), $this->shareApiController->updateShare(5, 8, ['token' => 'sameToken123']));
	}

	public function testUpdateShareToken_ForeignShare() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->configService->expects($this->never())
			->method('getAllowCustomPublicToken')
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(5)
			->willReturn($form);

		$share = new Share();
		$share->setId(8);
		$share->setFormId(6);
		$share->setShareType(IShare::TYPE_LINK);
		$share->setShareWith('abcdefgh');

		$this->shareMapper->expects($this->once())
			->method('findById')
			->with(8)
			->willReturn($share);

		$this->expectException(OCSBadRequestException::class);
		$this->shareApiController->updateShare(5, 8, ['token' => 'customtoken123']);
	}

	public function testUpdateShareToken_ShareNotFound() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->configService->expects($this->never())
			->method('getAllowCustomPublicToken')
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(5)
			->willReturn($form);

		$this->shareMapper->expects($this->once())
			->method('findById')
			->with(8)
			->willThrowException(new DoesNotExistException('missing'));

		$this->expectException(OCSNotFoundException::class);
		$this->shareApiController->updateShare(5, 8, ['token' => 'customtoken123']);
	}

	public function testUpdateShareToken_ArchivedForm() {
		$form = new Form();
		$form->setId('5');
		$form->setOwnerId('currentUser');

		$this->configService->expects($this->never())
			->method('getAllowCustomPublicToken')
			->willReturn(true);

		$this->formsService->expects($this->once())
			->method('getFormIfAllowed')
			->with(5)
			->willReturn($form);
		$this->formsService->expects($this->once())
			->method('isFormArchived')
			->with($form)
			->willReturn(true);

		$this->shareMapper->expects($this->never())
			->method('findById');

		$this->expectException(OCSForbiddenException::class);
		$this->shareApiController->updateShare(5, 8, ['token' => 'customtoken123']);
	}

	private function linkShare(int $shareType = IShare::TYPE_LINK): Share {
		$share = new Share();
		$share->setId(8);
		$share->setFormId(5);
		$share->setShareType($shareType);
		$share->setShareWith('abcdefgh');
		$share->setPermissions([Constants::PERMISSION_SUBMIT]);

		$form = new Form();
		$form->setId(5);
		$form->setOwnerId('currentUser');
		$this->formsService->method('getFormIfAllowed')->with(5)->willReturn($form);
		$this->formsService->method('getQuestions')->with(5)->willReturn([['id' => 1], ['id' => 2]]);
		$this->shareMapper->method('findById')->with(8)->willReturn($share);
		return $share;
	}

	public static function dataUpdateShareReadOnlyAnswers(): array {
		return [
			'answers' => [[1 => ['A'], 2 => [7 => '9']], '{"1":["A"],"2":{"7":"9"}}', [1 => ['A'], 2 => [7 => '9']]],
			'empty' => [[], null, null],
			'null' => [null, null, null],
		];
	}

	/**
	 * @dataProvider dataUpdateShareReadOnlyAnswers
	 */
	public function testUpdateShareReadOnlyAnswers(?array $answers, ?string $json, ?array $read): void {
		$share = $this->linkShare();
		$share->setReadOnlyAnswers([1 => ['old']]);
		$this->submissionService->method('getInvalidReadOnlyAnswers')->willReturn([]);
		$this->shareMapper->expects($this->once())->method('update')->willReturnArgument(0);

		$this->shareApiController->updateShare(5, 8, ['readOnlyAnswers' => $answers]);

		$this->assertSame($json, $share->getReadOnlyAnswersJson());
		$this->assertSame($read, $share->read()['readOnlyAnswers']);
		$this->assertSame([Constants::PERMISSION_SUBMIT], $share->getPermissions());
	}

	public static function dataInvalidReadOnlyAnswers(): array {
		return [
			'no list of answers' => ['A', IShare::TYPE_LINK, []],
			'share with a user' => [[1 => ['A']], IShare::TYPE_USER, []],
			'unknown question' => [[3 => ['A']], IShare::TYPE_LINK, []],
			'invalid answer' => [[1 => ['A']], IShare::TYPE_LINK, [1]],
		];
	}

	/**
	 * @dataProvider dataInvalidReadOnlyAnswers
	 */
	public function testUpdateShareInvalidReadOnlyAnswers(mixed $answers, int $shareType, array $invalid): void {
		$this->linkShare($shareType);
		$this->submissionService->method('getInvalidReadOnlyAnswers')->willReturn($invalid);
		$this->shareMapper->expects($this->never())->method('update');

		$this->expectException(OCSBadRequestException::class);
		$this->shareApiController->updateShare(5, 8, ['readOnlyAnswers' => $answers]);
	}

	public function testNewShareInvalidReadOnlyAnswers(): void {
		$this->linkShare();
		$this->configService->method('getAllowPublicLink')->willReturn(true);
		$this->submissionService->method('getInvalidReadOnlyAnswers')->willReturn([1]);
		$this->shareMapper->expects($this->never())->method('insert');

		$this->expectException(OCSBadRequestException::class);
		$this->shareApiController->newShare(5, IShare::TYPE_LINK, readOnlyAnswers: [1 => ['A']]);
	}
}
