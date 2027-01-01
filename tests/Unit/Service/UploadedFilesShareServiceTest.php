<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\Share;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\UploadedFilesShareService;
use OCA\Forms\Tests\Unit\UserFolderMockTrait;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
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

	protected function setUp(): void {
		parent::setUp();

		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->shareManager = $this->createMock(IManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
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
			'personal form' => [null, null, 'editor', ['editor']],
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
		$filePathHelper->method('hasStorage')->willReturn(true);
		$this->shareManager->method('newShare')->willReturn($this->createMock(IShare::class));
		$this->shareManager->expects($this->once())->method('createShare')->willThrowException(new \RuntimeException());
		$service = new UploadedFilesShareService($filePathHelper, $this->shareManager, $this->shareMapper, $this->userSession, $this->userManager, $this->logger);

		$service->addForCollaborator(
			Form::fromParams(['id' => 2, 'ownerId' => 'owner', 'teamId' => $teamId]),
			Share::fromParams(['shareType' => IShare::TYPE_CIRCLE, 'shareWith' => 'reviewers', 'createdBy' => $createdBy]),
		);

		$this->assertSame($expected, $users);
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
