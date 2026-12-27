<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Helper;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Tests\Unit\UserFolderMockTrait;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Teams\TeamFolder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class FilePathHelperTest extends TestCase {
	use UserFolderMockTrait;

	private FilePathHelper $filePathHelper;
	private IFilenameValidator|MockObject $filenameValidator;
	private IRootFolder|MockObject $rootFolder;
	private CirclesService|MockObject $circlesService;
	private Form $form;

	public function setUp(): void {
		parent::setUp();
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->circlesService = $this->createMock(CirclesService::class);
		$this->form = Form::fromParams(['id' => 42, 'ownerId' => 'user1', 'title' => 'Form']);
		$this->filenameValidator = $this->createMock(IFilenameValidator::class);
		$this->filenameValidator->method('sanitizeFilename')
			->willReturnCallback(static fn (string $fileName, string $replacement): string => str_replace(['/', '\\'], $replacement, trim($fileName)));
		$this->filePathHelper = new FilePathHelper($this->rootFolder, $this->filenameValidator, $this->circlesService);
	}

	private function createTeamForm(?string $mountPoint = 'Marketing'): Form {
		$folder = null;
		if ($mountPoint !== null) {
			if (!class_exists(TeamFolder::class)) {
				$this->markTestSkipped('Team folders are available since Nextcloud 35');
			}
			$folder = new TeamFolder(1, $mountPoint, null);
		}
		$this->circlesService->method('getTeamFolder')->with('team1')->willReturn($folder);
		return Form::fromParams(['id' => 42, 'ownerId' => 'user1', 'teamId' => 'team1', 'title' => 'Form']);
	}

	public function testFilesOfATeamFormAreInTheTeamFolder(): void {
		$form = $this->createTeamForm();
		$userFolder = $this->createUserFolderMock();
		$teamFolder = $this->createMock(Folder::class);
		$teamFolder->method('getPath')->willReturn('/user1/files/Marketing');
		$teamFolder->method('getMountPoint')->willReturn(self::createStubMount('group', '/user1/files/Marketing/'));
		$formsFolder = $this->createMock(Folder::class);
		$formsFolder->method('isMounted')->willReturn(true);
		$uploadFolder = $this->createMock(Folder::class);
		$this->rootFolder->method('getUserFolder')->with('user1')->willReturn($userFolder);
		$userFolder->method('get')->with('Marketing')->willReturn($teamFolder);
		$teamFolder->method('get')->willReturnMap([[Constants::FILES_FOLDER, $formsFolder], ['Forms/42 - Form', $uploadFolder]]);
		$teamFolder->method('getFirstNodeById')->willReturnMap([[7, $formsFolder], [8, null]]);
		$formsFolder->expects($this->never())->method('move');

		$this->assertSame($teamFolder, $this->filePathHelper->getStorageFolder($form));
		$this->assertTrue($this->filePathHelper->hasStorage($form));
		$this->assertSame($formsFolder, $this->filePathHelper->getFormsFolder($form));
		$this->assertSame($uploadFolder, $this->filePathHelper->getUploadFolder($form, 'Forms/42 - Form'));
		$this->assertTrue($this->filePathHelper->isInStorage($form, 7));
		$this->assertFalse($this->filePathHelper->isInStorage($form, 8));
	}

	public function testATeamFormWithoutTeamFolderHasNoStorage(): void {
		$this->circlesService->method('isWithoutTeamFolder')->willReturn(true);
		$form = $this->createTeamForm(null);
		$this->rootFolder->method('getUserFolder')->willReturn($this->createUserFolderMock());

		$this->assertFalse($this->filePathHelper->hasStorage($form));
		$this->assertFalse($this->filePathHelper->isInStorage($form, 7));
		$this->assertNull($this->filePathHelper->getFormsFolder($form));
		$this->assertSame([], $this->filePathHelper->getAllFormFolders($form));
		$this->expectException(NotFoundException::class);
		$this->filePathHelper->getUploadFolder($form, 'Forms/42 - Form');
	}

	public function testATeamFormOfAMissingOwnerHasNoStorage(): void {
		$this->circlesService->method('isWithoutTeamFolder')->willReturn(true);
		$form = $this->createTeamForm(null);
		$this->rootFolder->method('getUserFolder')->willThrowException(new \Exception('no user'));

		$this->assertFalse($this->filePathHelper->hasStorage($form));
		$this->assertFalse($this->filePathHelper->isInStorage($form, 7));
		$this->assertNull($this->filePathHelper->getFormsFolder($form));
	}

	private static function createStubMount(string $type, string $mountPoint): IMountPoint {
		$mount = self::createStub(IMountPoint::class);
		$mount->method('getMountType')->willReturn($type);
		$mount->method('getMountPoint')->willReturn($mountPoint);
		return $mount;
	}

	/** @return array<string, array{bool, ?string, class-string<\Throwable>}> whether the team is known to have no folder, the team, the exception */
	public static function dataMissingStorage(): array {
		return [
			'team without folder' => [true, 'team1', NotFoundException::class],
			'team folder not available' => [false, 'team1', TeamFolderNotAvailableException::class],
			'personal form of a deleted user' => [false, null, NotFoundException::class],
		];
	}

	#[DataProvider('dataMissingStorage')]
	public function testTellsMissingFromUnavailableStorage(bool $isWithoutTeamFolder, ?string $teamId, string $exception): void {
		$this->circlesService->method('isWithoutTeamFolder')->willReturn($isWithoutTeamFolder);
		$this->rootFolder->method('getUserFolder')->willThrowException(new \Exception('no user'));
		$form = Form::fromParams(['id' => 42, 'ownerId' => 'user1', 'teamId' => $teamId, 'title' => 'Form']);

		foreach (['getStorageFolder', 'getAllFormFolders'] as $method) {
			$thrown = null;
			try {
				$this->filePathHelper->$method($form);
			} catch (NotFoundException $e) {
				$thrown = $e::class;
			}
			$isReported = $method === 'getStorageFolder' || $exception === TeamFolderNotAvailableException::class;
			$this->assertSame($isReported ? $exception : null, $thrown, $method);
		}
		$this->filePathHelper->syncFormUploadFolderName($form);
	}

	public static function dataOtherFolders(): array {
		return [
			'own folder' => ['', '/user1/'],
			'external storage' => ['external', '/user1/files/Marketing/'],
			'folder in another team folder' => ['group', '/user1/files/'],
		];
	}

	#[DataProvider('dataOtherFolders')]
	public function testAnotherFolderWithTheNameOfTheTeamFolderIsNoStorage(string $mountType, string $mountPoint): void {
		$form = $this->createTeamForm();
		$userFolder = $this->createUserFolderMock();
		$folder = $this->createMock(Folder::class);
		$folder->method('getPath')->willReturn('/user1/files/Marketing');
		$folder->method('getMountPoint')->willReturn(self::createStubMount($mountType, $mountPoint));
		$userFolder->method('get')->willReturn($folder);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$this->assertFalse($this->filePathHelper->hasStorage($form));
	}

	public function testNormalizeFileName() {
		$this->assertEquals('test-file-name', $this->filePathHelper->normalizeFileName('test/file/name'));
		$this->assertEquals('test-file-name', $this->filePathHelper->normalizeFileName('test\file\name'));
		$this->assertEquals('test file name', $this->filePathHelper->normalizeFileName('test file name'));
		$this->assertEquals('test', $this->filePathHelper->normalizeFileName('  test  '));
	}

	public function testGetFormUploadedFilesFolderPath() {
		$form = new Form();
		$form->setId(42);
		$form->setTitle('My Form');

		$expected = implode('/', [
			Constants::FILES_FOLDER,
			'42 - My Form',
		]);

		$this->assertEquals($expected, $this->filePathHelper->getFormUploadedFilesFolderPath($form));
	}

	public function testGetUploadedFilePath() {
		$form = new Form();
		$form->setId(42);
		$form->setTitle('My Form');

		$expected = implode('/', [
			implode('/', [
				Constants::FILES_FOLDER,
				'42 - My Form',
			]),
			123,
			'10 - Question Name',
		]);

		$this->assertEquals($expected, $this->filePathHelper->getUploadedFilePath($form, 123, 10, 'Question Name', 'Question Text'));
	}

	public function testGetUploadedFilePathWithoutQuestionName() {
		$form = new Form();
		$form->setId(42);
		$form->setTitle('My Form');

		$expected = implode('/', [
			implode('/', [
				Constants::FILES_FOLDER,
				'42 - My Form',
			]),
			123,
			'10 - Question Text',
		]);

		$this->assertEquals($expected, $this->filePathHelper->getUploadedFilePath($form, 123, 10, null, 'Question Text'));
	}

	public function testGetFormsFolderReturnsFolder() {
		$userFolder = $this->createUserFolderMock();
		$formsFolder = $this->createMock(Folder::class);

		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with(Constants::FILES_FOLDER)
			->willReturn($formsFolder);

		$result = $this->filePathHelper->getFormsFolder($this->form);
		$this->assertSame($formsFolder, $result);
	}

	public function testGetFormsFolderReturnsNullWhenNotFound() {
		$userFolder = $this->createUserFolderMock();

		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with(Constants::FILES_FOLDER)
			->willThrowException(new NotFoundException());

		$result = $this->filePathHelper->getFormsFolder($this->form);
		$this->assertNull($result);
	}

	public function testGetFormsFolderReturnsNullWhenNotFolder() {
		$userFolder = $this->createUserFolderMock();
		$notAFolder = $this->createMock(\OCP\Files\File::class);

		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with(Constants::FILES_FOLDER)
			->willReturn($notAFolder);

		$result = $this->filePathHelper->getFormsFolder($this->form);
		$this->assertNull($result);
	}

	public function testGetFormsFolderReturnsNullForReceivedShare() {
		$userFolder = $this->createUserFolderMock();
		$sharedFolder = $this->createMock(Folder::class);
		$sharedFolder->method('isShared')->willReturn(true);

		$this->rootFolder->method('getUserFolder')->with('user1')->willReturn($userFolder);
		$userFolder->method('get')->with(Constants::FILES_FOLDER)->willReturn($sharedFolder);

		$this->assertNull($this->filePathHelper->getFormsFolder($this->form));
	}

	public function testGetUploadFolderMovesReceivedShareAside() {
		$userFolder = $this->createUserFolderMock();
		$this->rootFolder->method('getUserFolder')->with('user1')->willReturn($userFolder);
		$sharedFolder = $this->createMock(Folder::class);
		$sharedFolder->method('isShared')->willReturn(true);
		$uploadFolder = $this->createMock(Folder::class);
		$moved = false;

		$userFolder->method('get')->willReturnCallback(function (string $path) use (&$moved, $sharedFolder) {
			if ($path === Constants::FILES_FOLDER && !$moved) {
				return $sharedFolder;
			}
			throw new NotFoundException();
		});
		$userFolder->method('getPath')->willReturn('/user1/files');
		$userFolder->method('getNonExistingName')->with(Constants::FILES_FOLDER)->willReturn('Forms (2)');

		$sharedFolder->expects($this->once())
			->method('move')
			->with('/user1/files/Forms (2)')
			->willReturnCallback(function () use (&$moved, $sharedFolder) {
				$moved = true;
				return $sharedFolder;
			});
		$userFolder->expects($this->once())
			->method('newFolder')
			->with('Forms/1 - Form')
			->willReturnCallback(function () use (&$moved, $uploadFolder) {
				$this->assertTrue($moved, 'The received share must be moved before the upload folder is created');
				return $uploadFolder;
			});

		$this->assertSame($uploadFolder, $this->filePathHelper->getUploadFolder($this->form, 'Forms/1 - Form'));
	}

	public function testGetFormsFolderReturnsNullForOtherStorage() {
		$userFolder = $this->createUserFolderMock();
		$mountedFolder = $this->createMock(Folder::class);
		$mountedFolder->method('isMounted')->willReturn(true);

		$this->rootFolder->method('getUserFolder')->with('user1')->willReturn($userFolder);
		$userFolder->method('get')->with(Constants::FILES_FOLDER)->willReturn($mountedFolder);

		$this->assertNull($this->filePathHelper->getFormsFolder($this->form));
	}

	public function testGetUploadFolderRefusesOtherStorage() {
		$userFolder = $this->createUserFolderMock();
		$this->rootFolder->method('getUserFolder')->with('user1')->willReturn($userFolder);
		$mountedFolder = $this->createMock(Folder::class);
		$mountedFolder->method('isMounted')->willReturn(true);

		$userFolder->method('get')->with(Constants::FILES_FOLDER)->willReturn($mountedFolder);

		$mountedFolder->expects($this->never())->method('move');
		$userFolder->expects($this->never())->method('newFolder');
		$this->expectException(NotPermittedException::class);

		$this->filePathHelper->getUploadFolder($this->form, 'Forms/1 - Form');
	}

	public function testGetUploadFolderReturnsExistingFolderInOwnFormsFolder() {
		$userFolder = $this->createUserFolderMock();
		$this->rootFolder->method('getUserFolder')->with('user1')->willReturn($userFolder);
		$formsFolder = $this->createMock(Folder::class);
		$uploadFolder = $this->createMock(Folder::class);

		$userFolder->method('get')->willReturnMap([
			[Constants::FILES_FOLDER, $formsFolder],
			['Forms/1 - Form', $uploadFolder],
		]);

		$formsFolder->expects($this->never())->method('move');
		$userFolder->expects($this->never())->method('newFolder');

		$this->assertSame($uploadFolder, $this->filePathHelper->getUploadFolder($this->form, 'Forms/1 - Form'));
	}

	public function testGetUploadFolderRefusesFileAtPath() {
		$userFolder = $this->createUserFolderMock();
		$this->rootFolder->method('getUserFolder')->with('user1')->willReturn($userFolder);
		$formsFolder = $this->createMock(Folder::class);

		$userFolder->method('get')->willReturnMap([
			[Constants::FILES_FOLDER, $formsFolder],
			['Forms/1 - Form', $this->createMock(File::class)],
		]);

		$userFolder->expects($this->never())->method('newFolder');
		$this->expectException(NotPermittedException::class);

		$this->filePathHelper->getUploadFolder($this->form, 'Forms/1 - Form');
	}

	public function testGetUploadFolderCreatesFolderWithoutFormsFolder() {
		$userFolder = $this->createUserFolderMock();
		$this->rootFolder->method('getUserFolder')->with('user1')->willReturn($userFolder);
		$uploadFolder = $this->createMock(Folder::class);

		$userFolder->method('get')->willThrowException(new NotFoundException());

		$userFolder->expects($this->never())->method('getNonExistingName');
		$userFolder->expects($this->once())->method('newFolder')->with('Forms/1 - Form')->willReturn($uploadFolder);

		$this->assertSame($uploadFolder, $this->filePathHelper->getUploadFolder($this->form, 'Forms/1 - Form'));
	}

	public function testGetAllFormFolders() {
		$formsFolder = $this->createMock(Folder::class);
		$matchingFolder1 = $this->createMock(Folder::class);
		$matchingFolder2 = $this->createMock(Folder::class);
		$nonMatchingFolder = $this->createMock(Folder::class);

		$matchingFolder1->method('getName')->willReturn('42 - Form Title');
		$matchingFolder2->method('getName')->willReturn('42 - Another Title');
		$nonMatchingFolder->method('getName')->willReturn('43 - Different Form');

		$formsFolder->method('getDirectoryListing')->willReturn([
			$matchingFolder1,
			$matchingFolder2,
			$nonMatchingFolder,
		]);

		// Mock getFormsFolder to return our formsFolder
		$userFolder = $this->createUserFolderMock();
		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with(Constants::FILES_FOLDER)
			->willReturn($formsFolder);

		$result = $this->filePathHelper->getAllFormFolders($this->form);
		$this->assertCount(2, $result);
		$this->assertContains($matchingFolder1, $result);
		$this->assertContains($matchingFolder2, $result);
		$this->assertNotContains($nonMatchingFolder, $result);
	}

	public function testGetAllFormFoldersReturnsEmptyWhenFormsFolderNull() {
		$userFolder = $this->createUserFolderMock();
		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with(Constants::FILES_FOLDER)
			->willThrowException(new NotFoundException());

		$result = $this->filePathHelper->getAllFormFolders($this->form);
		$this->assertEmpty($result);
	}

	public function testGetSubmissionFolder() {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('user1');

		$formsFolder = $this->createMock(Folder::class);
		$formFolder = $this->createMock(Folder::class);
		$submissionFolder = $this->createMock(Folder::class);

		$formFolder->method('getName')->willReturn('42 - Form Title');
		$formsFolder->method('getDirectoryListing')->willReturn([$formFolder]);

		$userFolder = $this->createUserFolderMock();
		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with(Constants::FILES_FOLDER)
			->willReturn($formsFolder);

		$formFolder->expects($this->once())
			->method('get')
			->with('123')
			->willReturn($submissionFolder);

		$result = $this->filePathHelper->getSubmissionFolder($form, 123);
		$this->assertSame($submissionFolder, $result);
	}

	public function testGetSubmissionFolderReturnsNullWhenNotFound() {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('user1');

		$formsFolder = $this->createMock(Folder::class);
		$formFolder = $this->createMock(Folder::class);

		$formFolder->method('getName')->willReturn('42 - Form Title');
		$formsFolder->method('getDirectoryListing')->willReturn([$formFolder]);

		$userFolder = $this->createUserFolderMock();
		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with(Constants::FILES_FOLDER)
			->willReturn($formsFolder);

		$formFolder->expects($this->once())
			->method('get')
			->with('123')
			->willThrowException(new NotFoundException());

		$result = $this->filePathHelper->getSubmissionFolder($form, 123);
		$this->assertNull($result);
	}

	public function testGetSubmissionFolderReturnsNullWhenNotFolder() {
		$form = new Form();
		$form->setId(42);
		$form->setOwnerId('user1');

		$formsFolder = $this->createMock(Folder::class);
		$formFolder = $this->createMock(Folder::class);
		$notAFolder = $this->createMock(\OCP\Files\File::class);

		$formFolder->method('getName')->willReturn('42 - Form Title');
		$formsFolder->method('getDirectoryListing')->willReturn([$formFolder]);

		$userFolder = $this->createUserFolderMock();
		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with(Constants::FILES_FOLDER)
			->willReturn($formsFolder);

		$formFolder->expects($this->once())
			->method('get')
			->with('123')
			->willReturn($notAFolder);

		$result = $this->filePathHelper->getSubmissionFolder($form, 123);
		$this->assertNull($result);
	}
}
