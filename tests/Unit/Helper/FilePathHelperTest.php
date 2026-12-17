<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Helper;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Tests\Unit\UserFolderMockTrait;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class FilePathHelperTest extends TestCase {
	use UserFolderMockTrait;

	private FilePathHelper $filePathHelper;
	private IFilenameValidator|MockObject $filenameValidator;
	private IRootFolder|MockObject $rootFolder;

	public function setUp(): void {
		parent::setUp();
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->filenameValidator = $this->createMock(IFilenameValidator::class);
		$this->filenameValidator->method('sanitizeFilename')
			->willReturnCallback(static fn (string $fileName, string $replacement): string => str_replace(['/', '\\'], $replacement, trim($fileName)));
		$this->filePathHelper = new FilePathHelper($this->rootFolder, $this->filenameValidator);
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

		$result = $this->filePathHelper->getFormsFolder('user1');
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

		$result = $this->filePathHelper->getFormsFolder('user1');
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

		$result = $this->filePathHelper->getFormsFolder('user1');
		$this->assertNull($result);
	}

	public function testGetFormsFolderReturnsNullForReceivedShare() {
		$userFolder = $this->createUserFolderMock();
		$sharedFolder = $this->createMock(Folder::class);
		$sharedFolder->method('isShared')->willReturn(true);

		$this->rootFolder->method('getUserFolder')->with('user1')->willReturn($userFolder);
		$userFolder->method('get')->with(Constants::FILES_FOLDER)->willReturn($sharedFolder);

		$this->assertNull($this->filePathHelper->getFormsFolder('user1'));
	}

	public function testGetUploadFolderMovesReceivedShareAside() {
		$userFolder = $this->createUserFolderMock();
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

		$this->assertSame($uploadFolder, $this->filePathHelper->getUploadFolder($userFolder, 'Forms/1 - Form'));
	}

	public function testGetFormsFolderReturnsNullForOtherStorage() {
		$userFolder = $this->createUserFolderMock();
		$mountedFolder = $this->createMock(Folder::class);
		$mountedFolder->method('isMounted')->willReturn(true);

		$this->rootFolder->method('getUserFolder')->with('user1')->willReturn($userFolder);
		$userFolder->method('get')->with(Constants::FILES_FOLDER)->willReturn($mountedFolder);

		$this->assertNull($this->filePathHelper->getFormsFolder('user1'));
	}

	public function testGetUploadFolderRefusesOtherStorage() {
		$userFolder = $this->createUserFolderMock();
		$mountedFolder = $this->createMock(Folder::class);
		$mountedFolder->method('isMounted')->willReturn(true);

		$userFolder->method('get')->with(Constants::FILES_FOLDER)->willReturn($mountedFolder);

		$mountedFolder->expects($this->never())->method('move');
		$userFolder->expects($this->never())->method('newFolder');
		$this->expectException(NotPermittedException::class);

		$this->filePathHelper->getUploadFolder($userFolder, 'Forms/1 - Form');
	}

	public function testGetUploadFolderReturnsExistingFolderInOwnFormsFolder() {
		$userFolder = $this->createUserFolderMock();
		$formsFolder = $this->createMock(Folder::class);
		$uploadFolder = $this->createMock(Folder::class);

		$userFolder->method('get')->willReturnMap([
			[Constants::FILES_FOLDER, $formsFolder],
			['Forms/1 - Form', $uploadFolder],
		]);

		$formsFolder->expects($this->never())->method('move');
		$userFolder->expects($this->never())->method('newFolder');

		$this->assertSame($uploadFolder, $this->filePathHelper->getUploadFolder($userFolder, 'Forms/1 - Form'));
	}

	public function testGetUploadFolderRefusesFileAtPath() {
		$userFolder = $this->createUserFolderMock();
		$formsFolder = $this->createMock(Folder::class);

		$userFolder->method('get')->willReturnMap([
			[Constants::FILES_FOLDER, $formsFolder],
			['Forms/1 - Form', $this->createMock(File::class)],
		]);

		$userFolder->expects($this->never())->method('newFolder');
		$this->expectException(NotPermittedException::class);

		$this->filePathHelper->getUploadFolder($userFolder, 'Forms/1 - Form');
	}

	public function testGetUploadFolderCreatesFolderWithoutFormsFolder() {
		$userFolder = $this->createUserFolderMock();
		$uploadFolder = $this->createMock(Folder::class);

		$userFolder->method('get')->willThrowException(new NotFoundException());

		$userFolder->expects($this->never())->method('getNonExistingName');
		$userFolder->expects($this->once())->method('newFolder')->with('Forms/1 - Form')->willReturn($uploadFolder);

		$this->assertSame($uploadFolder, $this->filePathHelper->getUploadFolder($userFolder, 'Forms/1 - Form'));
	}

	public function testGetAllFormFoldersById() {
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

		$result = $this->filePathHelper->getAllFormFoldersById(42, 'user1');
		$this->assertCount(2, $result);
		$this->assertContains($matchingFolder1, $result);
		$this->assertContains($matchingFolder2, $result);
		$this->assertNotContains($nonMatchingFolder, $result);
	}

	public function testGetAllFormFoldersByIdReturnsEmptyWhenFormsFolderNull() {
		$userFolder = $this->createUserFolderMock();
		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('user1')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with(Constants::FILES_FOLDER)
			->willThrowException(new NotFoundException());

		$result = $this->filePathHelper->getAllFormFoldersById(42, 'user1');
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
