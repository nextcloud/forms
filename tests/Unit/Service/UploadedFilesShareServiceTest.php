<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\BackgroundJob\RemoveFilesShareJob;
use OCA\Forms\BackgroundJob\ReshareTeamFilesJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\Share;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\UploadedFilesShareService;
use OCA\Forms\Tests\Unit\UserFolderMockTrait;
use OCP\BackgroundJob\IJobList;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\IAttributes;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class UploadedFilesShareServiceTest extends TestCase {
	use UserFolderMockTrait;

	private UploadedFilesShareService $service;
	private ShareMapper|MockObject $shareMapper;
	private IRootFolder|MockObject $rootFolder;
	private IManager|MockObject $shareManager;
	private IUserSession|MockObject $userSession;
	private IUserManager|MockObject $userManager;
	private LoggerInterface|MockObject $logger;
	private IJobList&MockObject $jobList;

	protected function setUp(): void {
		parent::setUp();

		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->shareManager = $this->createMock(IManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->jobList = $this->createMock(IJobList::class);
		$fileNameValidator = $this->createMock(IFilenameValidator::class);
		$fileNameValidator->method('sanitizeFilename')->willReturnArgument(0);
		$filePathHelper = new FilePathHelper(
			$this->rootFolder,
			$fileNameValidator,
			$this->createMock(\OCA\Forms\Service\CirclesService::class),
			$this->createMock(\OCP\BackgroundJob\IJobList::class),
		);

		$this->service = new UploadedFilesShareService(
			$filePathHelper,
			$this->shareManager,
			$this->shareMapper,
			$this->userSession,
			$this->userManager,
			$this->logger,
			$this->jobList,
		);
	}

	/**
	 * @return array{0: Folder&MockObject, 1: Folder&MockObject}
	 */
	private function mockFormsFolderWithChildren(string $ownerId, array $children): array {
		$formsFolder = $this->createMock(Folder::class);
		$formsFolder->method('getDirectoryListing')->willReturn($children);

		$userFolder = $this->createUserFolderMock();
		$userFolder->method('get')->with(Constants::FILES_FOLDER)->willReturn($formsFolder);

		$this->rootFolder->method('getUserFolder')->with($ownerId)->willReturn($userFolder);

		return [$userFolder, $formsFolder];
	}

	public function testRemoveAllForFormCleansUpResultsShares(): void {
		$form = new Form();
		$form->setId(2);
		$form->setTitle('test');
		$form->setOwnerId('alice');

		$resultsShare = new Share();
		$resultsShare->setShareType(IShare::TYPE_USER);
		$resultsShare->setShareWith('bob');
		$resultsShare->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]);

		$submitOnlyShare = new Share();
		$submitOnlyShare->setShareType(IShare::TYPE_USER);
		$submitOnlyShare->setShareWith('carol');
		$submitOnlyShare->setPermissions([Constants::PERMISSION_SUBMIT]);

		$this->shareMapper->expects($this->once())
			->method('findByForm')
			->with(2)
			->willReturn([$resultsShare, $submitOnlyShare]);

		$folder = $this->createMock(Folder::class);
		$folder->method('getName')->willReturn('2 - test');
		$this->mockFormsFolderWithChildren('alice', [$folder]);

		$fileShare = $this->createMock(IShare::class);
		$fileShare->method('getSharedWith')->willReturn('bob');
		$this->shareManager->expects($this->once())
			->method('getSharesBy')
			->with('alice', IShare::TYPE_USER, $folder, false, -1, 0, false)
			->willReturn([$fileShare]);
		$this->shareManager->expects($this->once())
			->method('deleteShare')
			->with($fileShare);

		$this->service->removeAllForForm($form);
	}

	public static function dataUserWhoShares(): array {
		return [
			'creator of the share' => ['team1', 'creator', 'respondent', ['creator', 'respondent']],
			'owner of the team' => ['team1', null, null, ['owner', null]],
			'personal form in a job' => [null, null, null, ['owner', null]],
			'first upload to a personal form' => [null, null, 'respondent', ['owner', 'respondent']],
		];
	}

	#[DataProvider('dataUserWhoShares')]
	public function testTheFilesAreSharedByAUserWhoKnowsTheTeam(?string $teamId, ?string $createdBy, ?string $currentUserId, array $expected): void {
		$getUser = function (?string $userId): ?IUser {
			if ($userId === null) {
				return null;
			}
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($userId);
			return $user;
		};
		$this->userSession->method('getUser')->willReturn($getUser($currentUserId));
		$this->userManager->method('get')->willReturnCallback($getUser);
		$users = [];
		$this->userSession->method('setVolatileActiveUser')->willReturnCallback(static function (?IUser $user) use (&$users): void {
			$users[] = $user?->getUID();
		});
		$filePathHelper = $this->createMock(FilePathHelper::class);
		$this->shareManager->method('newShare')->willReturn($this->createMock(IShare::class));
		$this->shareManager->expects($this->once())->method('createShare')->willThrowException(new \RuntimeException());
		$service = new UploadedFilesShareService($filePathHelper, $this->shareManager, $this->shareMapper, $this->userSession, $this->userManager, $this->logger, $this->jobList);

		$service->addForCollaborator(
			Form::fromParams(['id' => 2, 'ownerId' => 'owner', 'teamId' => $teamId]),
			Share::fromParams(['shareType' => IShare::TYPE_CIRCLE, 'shareWith' => 'reviewers', 'createdBy' => $createdBy]),
		);

		$this->assertSame($expected, $users);
	}

	#[TestWith([true, ['bob', 'dave']])]
	#[TestWith([false, ['dave']])]
	public function testTheFirstFolderIsSharedWithAllWhoSeeTheResults(bool $isFirst, array $expected): void {
		$form = Form::fromParams(['id' => 2, 'title' => 'test', 'ownerId' => 'alice', 'teamId' => 'team1']);
		$shares = [];
		foreach (['bob' => Constants::PERMISSION_RESULTS, 'carol' => Constants::PERMISSION_SUBMIT, 'dave' => Constants::PERMISSION_RESULTS] as $userId => $permission) {
			$share = Share::fromParams(['shareType' => IShare::TYPE_USER, 'shareWith' => $userId]);
			$share->setPermissions([$permission]);
			$shares[] = $share;
		}
		$this->shareMapper->method('findByForm')->with(2)->willReturn($shares);
		$filePathHelper = $this->createMock(FilePathHelper::class);
		$filePathHelper->method('lacksTeamUploadFolder')->willReturn($isFirst);
		$sharedWith = [];
		$this->shareManager->method('newShare')->willReturnCallback(function () use (&$sharedWith): IShare {
			$folderShare = $this->createMock(IShare::class);
			$folderShare->method('setSharedWith')->willReturnCallback(static function (string $userId) use (&$sharedWith, $folderShare): IShare {
				$sharedWith[] = $userId;
				return $folderShare;
			});
			return $folderShare;
		});
		$service = new UploadedFilesShareService($filePathHelper, $this->shareManager, $this->shareMapper, $this->userSession, $this->userManager, $this->logger, $this->jobList);

		$service->addForCollaborator($form, $shares[2]);

		$this->assertSame($expected, $sharedWith);
	}

	public function testTheFilesShareIsRemovedLaterIfTheTeamFolderIsNotAvailable(): void {
		$filePathHelper = $this->createMock(FilePathHelper::class);
		$filePathHelper->method('getAllFormFolders')->willThrowException(new TeamFolderNotAvailableException());
		$this->jobList->expects($this->once())->method('add')
			->with(RemoveFilesShareJob::class, ['formId' => 2, 'shareType' => IShare::TYPE_USER, 'shareWith' => 'carol', 'sharedBy' => 'owner', 'attempt' => 1]);
		$service = new UploadedFilesShareService($filePathHelper, $this->shareManager, $this->shareMapper, $this->userSession, $this->userManager, $this->logger, $this->jobList);

		$service->removeForCollaborator(Form::fromParams(['id' => 2, 'ownerId' => 'owner', 'teamId' => 'team1']), Share::fromParams(['shareType' => IShare::TYPE_USER, 'shareWith' => 'carol']));
	}

	public function testSharesOfMembersWithMoreThanReadAccessStay(): void {
		$createShare = function (int $permissions): IShare {
			$share = $this->createMock(IShare::class);
			$share->method('getSharedWith')->willReturn('carol');
			$share->method('getPermissions')->willReturn($permissions);
			return $share;
		};
		$shares = [$createShare(\OCP\Constants::PERMISSION_ALL), $createShare(\OCP\Constants::PERMISSION_READ)];
		$folder = $this->createMock(Folder::class);
		$this->shareManager->method('getSharesBy')->willReturnCallback(static fn (string $userId, int $shareType, ?Folder $path): array => $path === $folder ? $shares : []);
		$this->shareManager->expects($this->once())->method('deleteShare')->with($this->identicalTo($shares[1]));
		$filePathHelper = $this->createMock(FilePathHelper::class);
		$filePathHelper->method('getAllFormFolders')->willReturn([$folder]);
		$service = new UploadedFilesShareService($filePathHelper, $this->shareManager, $this->shareMapper, $this->userSession, $this->userManager, $this->logger, $this->jobList);

		$service->removeForCollaborator(Form::fromParams(['id' => 2, 'ownerId' => 'owner', 'teamId' => 'team1']), Share::fromParams(['shareType' => IShare::TYPE_USER, 'shareWith' => 'carol']));
	}

	public function testTheFilesAreSharedLaterIfTheTeamFolderIsNotAvailable(): void {
		$filePathHelper = $this->createMock(FilePathHelper::class);
		$filePathHelper->method('getStorageFolder')->willThrowException(new TeamFolderNotAvailableException());
		$this->jobList->expects($this->once())->method('add')->with(ReshareTeamFilesJob::class, ['teamId' => 'team1', 'previousOwnerIds' => [], 'attempt' => 1]);
		$this->shareManager->expects($this->never())->method('createShare');
		$service = new UploadedFilesShareService($filePathHelper, $this->shareManager, $this->shareMapper, $this->userSession, $this->userManager, $this->logger, $this->jobList);

		$service->addForCollaborator(Form::fromParams(['id' => 2, 'ownerId' => 'owner', 'teamId' => 'team1']), Share::fromParams(['shareType' => IShare::TYPE_USER, 'shareWith' => 'carol']));
	}

	public static function dataStorageOfSharedFolder(): array {
		return [
			'renamed folder' => [true],
			'unlinked team folder' => [false],
		];
	}

	#[DataProvider('dataStorageOfSharedFolder')]
	public function testSharesOfATeamFormAreRemovedWhereverTheirFolderIs(bool $isAvailable): void {
		$createShare = function (string $sharedWith, ?string $formId): IShare {
			$attributes = $this->createMock(IAttributes::class);
			$attributes->method('getAttribute')->with('forms', 'formId')->willReturn($formId);
			$share = $this->createMock(IShare::class);
			$share->method('getSharedWith')->willReturn($sharedWith);
			$share->method('getAttributes')->willReturn($attributes);
			return $share;
		};
		$created = $createShare('carol', '2');
		$withoutAttributes = $this->createMock(IShare::class);
		$withoutAttributes->method('getSharedWith')->willReturn('carol');
		$shares = [$created, $createShare('dave', '2'), $createShare('carol', '22'), $createShare('carol', null), $withoutAttributes];
		$this->shareManager->method('getSharesBy')->with('owner', IShare::TYPE_USER, null, false, -1, 0, false)->willReturn($shares);
		$this->shareManager->expects($this->once())->method('deleteShare')->with($this->identicalTo($created));
		$filePathHelper = $this->createMock(FilePathHelper::class);
		if ($isAvailable) {
			$filePathHelper->method('getAllFormFolders')->willReturn([]);
		} else {
			$filePathHelper->method('getAllFormFolders')->willThrowException(new TeamFolderNotAvailableException());
		}
		$service = new UploadedFilesShareService($filePathHelper, $this->shareManager, $this->shareMapper, $this->userSession, $this->userManager, $this->logger, $this->jobList);

		$service->removeForCollaborator(Form::fromParams(['id' => 2, 'ownerId' => 'owner', 'teamId' => 'team1']), Share::fromParams(['shareType' => IShare::TYPE_USER, 'shareWith' => 'carol']));
	}

	public function testSharesOfATeamFormAreLoadedOnceForAllCollaborators(): void {
		$filesShares = array_map(function (string $sharedWith): IShare {
			$attributes = $this->createConfiguredMock(IAttributes::class, ['getAttribute' => '2']);
			return $this->createConfiguredMock(IShare::class, ['getSharedWith' => $sharedWith, 'getAttributes' => $attributes]);
		}, ['bob', 'carol']);
		$this->shareMapper->method('findByForm')->willReturn(array_map(static function (string $shareWith): Share {
			$share = Share::fromParams(['shareType' => IShare::TYPE_USER, 'shareWith' => $shareWith]);
			$share->setPermissions([Constants::PERMISSION_RESULTS]);
			return $share;
		}, ['bob', 'carol']));
		$form = Form::fromParams(['id' => 2, 'ownerId' => 'owner', 'teamId' => 'team1']);
		$filePathHelper = $this->createConfiguredMock(FilePathHelper::class, ['getSourcesOfPendingMoves' => [$form], 'getAllFormFolders' => []]);
		$this->shareManager->expects($this->once())->method('getSharesBy')->with('owner', IShare::TYPE_USER, null, false, -1, 0, false)->willReturn($filesShares);
		$deleted = [];
		$this->shareManager->method('deleteShare')->willReturnCallback(static function (IShare $share) use (&$deleted): void {
			$deleted[] = $share;
		});
		$service = new UploadedFilesShareService($filePathHelper, $this->shareManager, $this->shareMapper, $this->userSession, $this->userManager, $this->logger, $this->jobList);

		$service->removeAllForForm($form);

		$this->assertSame($filesShares, $deleted);
	}

	public function testTheFilesAreNotSharedByAUserWhoMayNotShareFiles(): void {
		$filePathHelper = $this->createMock(FilePathHelper::class);
		$this->shareManager->method('sharingDisabledForUser')->with('creator')->willReturn(true);
		$this->shareManager->expects($this->never())->method('createShare');
		$service = new UploadedFilesShareService($filePathHelper, $this->shareManager, $this->shareMapper, $this->userSession, $this->userManager, $this->logger, $this->jobList);

		$service->addForCollaborator(
			Form::fromParams(['id' => 2, 'ownerId' => 'owner', 'teamId' => 'team1']),
			Share::fromParams(['shareType' => IShare::TYPE_USER, 'shareWith' => 'carol', 'createdBy' => 'creator']),
		);
	}

	#[TestWith([[Constants::PERMISSION_SUBMIT], null, true])]
	#[TestWith([[Constants::PERMISSION_RESULTS], null, false])]
	#[TestWith([[Constants::PERMISSION_RESULTS], 1000, true])]
	public function testRemoveForFormerCollaborator(array $permissions, ?int $deletedAt, bool $isRemoved): void {
		$share = Share::fromParams(['shareType' => IShare::TYPE_USER, 'shareWith' => 'carol']);
		$share->setPermissions($permissions);
		$this->shareMapper->method('findByForm')->with(2)->willReturn([$share]);
		$this->mockFormsFolderWithChildren('alice', [$this->createNamedFolder('2 - test')]);
		$fileShare = $this->createMock(IShare::class);
		$fileShare->method('getSharedWith')->willReturn('carol');
		$this->shareManager->method('getSharesBy')->willReturn([$fileShare]);
		$this->shareManager->expects($isRemoved ? $this->once() : $this->never())->method('deleteShare')->with($fileShare);

		$this->service->removeForFormerCollaborator(Form::fromParams(['id' => 2, 'ownerId' => 'alice', 'deletedAt' => $deletedAt]), IShare::TYPE_USER, 'carol', 'alice');
	}

	private function createNamedFolder(string $name): Folder {
		$folder = $this->createMock(Folder::class);
		$folder->method('getName')->willReturn($name);
		return $folder;
	}

	public function testRemoveAllForFormOfAPreviousOwner(): void {
		$form = Form::fromParams(['id' => 2, 'title' => 'test', 'ownerId' => 'alice']);
		$share = Share::fromParams(['shareType' => IShare::TYPE_USER, 'shareWith' => 'bob']);
		$share->setPermissions([Constants::PERMISSION_RESULTS]);
		$this->shareMapper->method('findByForm')->willReturn([$share]);
		$folder = $this->createMock(Folder::class);
		$folder->method('getName')->willReturn('2 - test');
		$this->mockFormsFolderWithChildren('alice', [$folder]);
		$this->shareManager->expects($this->once())->method('getSharesBy')->with('previous', IShare::TYPE_USER, $folder, false, -1, 0, false)->willReturn([]);

		$this->service->removeAllForForm($form, 'previous');
	}

	public function testRemoveForCollaboratorRevokesSharesOnRenamedFormFolder(): void {
		$form = new Form();
		$form->setId(19);
		$form->setTitle('T2');
		$form->setOwnerId('alice');

		$share = new Share();
		$share->setShareType(IShare::TYPE_USER);
		$share->setShareWith('carol');
		$share->setPermissions([Constants::PERMISSION_RESULTS]);

		$oldTitleFolder = $this->createMock(Folder::class);
		$oldTitleFolder->method('getName')->willReturn('19 - T1');
		$this->mockFormsFolderWithChildren('alice', [$oldTitleFolder]);

		$fileShare = $this->createMock(IShare::class);
		$fileShare->method('getSharedWith')->willReturn('carol');
		$this->shareManager->expects($this->once())
			->method('getSharesBy')
			->with('alice', IShare::TYPE_USER, $oldTitleFolder, false, -1, 0, false)
			->willReturn([$fileShare]);
		$this->shareManager->expects($this->once())
			->method('deleteShare')
			->with($fileShare);

		$this->service->removeForCollaborator($form, $share);
	}

	public function testTheFilesShareIsAlsoRemovedFromFilesThatWaitToBeMoved(): void {
		$form = Form::fromParams(['id' => 2, 'ownerId' => 'alice']);
		$source = Form::fromParams(['id' => 2, 'ownerId' => 'previous']);
		$folders = ['alice' => $this->createNamedFolder('2 - new'), 'previous' => $this->createNamedFolder('2 - old')];
		$filePathHelper = $this->createMock(FilePathHelper::class);
		$filePathHelper->method('getSourcesOfPendingMoves')->with($form)->willReturn([$source]);
		$filePathHelper->method('getAllFormFolders')->willReturnCallback(static fn (Form $of): array => [$folders[$of->getOwnerId()]]);
		$service = new UploadedFilesShareService($filePathHelper, $this->shareManager, $this->shareMapper, $this->userSession, $this->userManager, $this->logger, $this->jobList);
		$filesShare = $this->createConfiguredMock(IShare::class, ['getSharedWith' => 'bob']);
		$this->shareManager->method('getSharesBy')->willReturnCallback(static fn (string $userId, int $shareType, Folder $folder): array => $userId === 'previous' && $folder === $folders['previous'] ? [$filesShare] : []);
		$this->shareManager->expects($this->once())->method('deleteShare')->with($filesShare);

		$service->removeForCollaborator($form, Share::fromParams(['shareType' => IShare::TYPE_USER, 'shareWith' => 'bob']));
	}

	public function testTheTeamThatOwnsTheFormHasNoFilesShare(): void {
		$form = Form::fromParams(['id' => 2, 'ownerId' => 'owner', 'teamId' => 'team1']);
		$share = Share::fromParams(['shareType' => IShare::TYPE_CIRCLE, 'shareWith' => 'team1']);
		$this->shareManager->expects($this->never())->method('getSharesBy');
		$this->shareManager->expects($this->never())->method('createShare');

		$this->service->addForCollaborator($form, $share);
		$this->service->removeForCollaborator($form, $share);
	}

	public function testRemoveForCollaboratorSkipsShareTypesWithoutFilesShare(): void {
		$form = new Form();
		$form->setId(2);
		$form->setTitle('test');
		$form->setOwnerId('alice');

		$linkShare = new Share();
		$linkShare->setShareType(IShare::TYPE_LINK);
		$linkShare->setPermissions([Constants::PERMISSION_RESULTS]);

		$this->rootFolder->expects($this->never())->method('getUserFolder');
		$this->shareManager->expects($this->never())->method('getSharesBy');

		$this->service->removeForCollaborator($form, $linkShare);
	}

	public function testRemoveForCollaboratorIgnoresMissingUploadedFilesFolder(): void {
		$form = new Form();
		$form->setId(2);
		$form->setTitle('test');
		$form->setOwnerId('alice');

		$share = new Share();
		$share->setShareType(IShare::TYPE_USER);
		$share->setShareWith('bob');
		$share->setPermissions([Constants::PERMISSION_RESULTS]);

		$this->mockFormsFolderWithChildren('alice', []);
		$this->shareManager->expects($this->never())->method('getSharesBy');

		$this->service->removeForCollaborator($form, $share);
	}

	public static function dataAddForCollaborator(): array {
		return [
			'existing folder, user share' => [true, IShare::TYPE_USER, 'bob'],
			'missing folder, group share' => [false, IShare::TYPE_GROUP, 'staff'],
			'existing folder, team share' => [true, IShare::TYPE_CIRCLE, 'team1'],
		];
	}

	/**
	 * @dataProvider dataAddForCollaborator
	 */
	public function testAddForCollaboratorSharesUploadFolderReadOnly(bool $folderExists, int $shareType, string $shareWith): void {
		$form = new Form();
		$form->setId(2);
		$form->setTitle('test');
		$form->setOwnerId('alice');

		$formShare = new Share();
		$formShare->setShareType($shareType);
		$formShare->setShareWith($shareWith);
		$formShare->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]);

		$uploadFolder = $this->createMock(Folder::class);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('get')->willReturnCallback(function (string $path) use ($folderExists, $uploadFolder) {
			if ($path === Constants::FILES_FOLDER) {
				return $this->createMock(Folder::class);
			}
			$this->assertSame(Constants::FILES_FOLDER . '/2 - test', $path);
			if (!$folderExists) {
				throw new NotFoundException();
			}
			return $uploadFolder;
		});
		if ($folderExists) {
			$userFolder->expects($this->never())->method('newFolder');
		} else {
			$userFolder->expects($this->once())->method('newFolder')->with(Constants::FILES_FOLDER . '/2 - test')->willReturn($uploadFolder);
		}
		$this->rootFolder->expects($this->once())->method('getUserFolder')->with('alice')->willReturn($userFolder);

		$folderShare = $this->createMock(IShare::class);
		$folderShare->expects($this->once())->method('setShareType')->with($shareType);
		$folderShare->expects($this->once())->method('setSharedWith')->with($shareWith);
		$folderShare->expects($this->once())->method('setSharedBy')->with('alice');
		$folderShare->expects($this->once())->method('setShareOwner')->with('alice');
		$folderShare->expects($this->once())->method('setPermissions')->with(\OCP\Constants::PERMISSION_READ);
		$folderShare->expects($this->once())->method('setNode')->with($uploadFolder);
		$attributes = $this->createMock(IAttributes::class);
		$attributes->expects($this->once())->method('setAttribute')->with('forms', 'formId', '2')->willReturnSelf();
		$folderShare->method('newAttributes')->willReturn($attributes);
		$folderShare->expects($this->once())->method('setAttributes')->with($attributes);
		$this->shareManager->expects($this->once())->method('newShare')->willReturn($folderShare);
		$this->shareManager->expects($this->once())->method('createShare')->with($folderShare);

		$this->service->addForCollaborator($form, $formShare);
	}

	public function testAddForCollaboratorMovesReceivedShareOffTheFormsFolderName(): void {
		$form = new Form();
		$form->setId(2);
		$form->setTitle('test');
		$form->setOwnerId('alice');

		$formShare = new Share();
		$formShare->setShareType(IShare::TYPE_USER);
		$formShare->setShareWith('bob');
		$formShare->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]);

		$receivedShare = $this->createMock(Folder::class);
		$receivedShare->method('isShared')->willReturn(true);
		$uploadFolder = $this->createMock(Folder::class);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('getPath')->willReturn('/alice/files');
		$userFolder->method('getNonExistingName')->with(Constants::FILES_FOLDER)->willReturn('Forms (2)');
		$moved = false;
		$receivedShare->expects($this->once())
			->method('move')
			->with('/alice/files/Forms (2)')
			->willReturnCallback(function () use (&$moved, $receivedShare) {
				$moved = true;
				return $receivedShare;
			});
		$userFolder->method('get')->willReturnCallback(function (string $path) use (&$moved, $receivedShare) {
			if ($path === Constants::FILES_FOLDER && !$moved) {
				return $receivedShare;
			}
			throw new NotFoundException();
		});
		$userFolder->expects($this->once())
			->method('newFolder')
			->with(Constants::FILES_FOLDER . '/2 - test')
			->willReturnCallback(function () use (&$moved, $uploadFolder) {
				$this->assertTrue($moved, 'The received share must be moved before the upload folder is created');
				return $uploadFolder;
			});
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);

		$folderShare = $this->createMock(IShare::class);
		$folderShare->expects($this->once())->method('setNode')->with($uploadFolder);
		$this->shareManager->method('newShare')->willReturn($folderShare);
		$this->shareManager->expects($this->once())->method('createShare')->with($folderShare);

		$this->service->addForCollaborator($form, $formShare);
	}

	public function testAddForCollaboratorLogsAndKeepsGoingWhenTheFilesShareIsRefused(): void {
		$form = new Form();
		$form->setId(2);
		$form->setTitle('test');
		$form->setOwnerId('alice');

		$formShare = new Share();
		$formShare->setShareType(IShare::TYPE_USER);
		$formShare->setShareWith('bob');
		$formShare->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]);

		$userFolder = $this->createUserFolderMock();
		$userFolder->method('get')->willReturn($this->createMock(Folder::class));
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);
		$this->shareManager->method('newShare')->willReturn($this->createMock(IShare::class));
		$this->shareManager->expects($this->once())->method('createShare')->willThrowException(new \Exception('Sharing refused'));
		$this->logger->expects($this->once())->method('warning')->with('Failed to create uploaded files share for form');

		$this->service->addForCollaborator($form, $formShare);
	}

	public function testAddForCollaboratorSkipsShareTypesWithoutFilesShare(): void {
		$form = new Form();
		$form->setId(2);
		$form->setTitle('test');
		$form->setOwnerId('alice');

		$linkShare = new Share();
		$linkShare->setShareType(IShare::TYPE_LINK);
		$linkShare->setPermissions([Constants::PERMISSION_SUBMIT]);

		$this->rootFolder->expects($this->never())->method('getUserFolder');
		$this->shareManager->expects($this->never())->method('createShare');

		$this->service->addForCollaborator($form, $linkShare);
	}
}
