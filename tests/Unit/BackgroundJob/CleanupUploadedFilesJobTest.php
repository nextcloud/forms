<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\BackgroundJob;

use OCA\Forms\BackgroundJob\CleanupUploadedFilesJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\UploadedFile;
use OCA\Forms\Db\UploadedFileMapper;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Tests\Unit\UserFolderMockTrait;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotPermittedException;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class CleanupUploadedFilesJobTest extends TestCase {
	use UserFolderMockTrait;

	private IRootFolder|MockObject $rootFolder;
	private CirclesService|MockObject $circlesService;
	private CleanupUploadedFilesJob $cleanupUploadedFilesJob;
	private FormMapper|MockObject $formMapper;
	private UploadedFileMapper|MockObject $uploadedFileMapper;
	private LoggerInterface|MockObject $logger;

	public function setUp(): void {
		parent::setUp();
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->circlesService = $this->createMock(CirclesService::class);
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->uploadedFileMapper = $this->createMock(UploadedFileMapper::class);
		$time = $this->createMock(ITimeFactory::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->cleanupUploadedFilesJob = new CleanupUploadedFilesJob(
			new FilePathHelper($this->rootFolder, $this->createMock(\OCP\Files\IFilenameValidator::class), $this->circlesService, $this->createMock(\OCP\BackgroundJob\IJobList::class)),
			$this->circlesService,
			$this->formMapper,
			$this->uploadedFileMapper,
			$this->logger,
			$time,
		);
	}

	public function testHandle() {
		$form = new Form();
		$form->setOwnerId('someUser');

		$this->formMapper->expects($this->once())
			->method('findById')
			->willReturn($form);

		$uploadedFile = new UploadedFile();
		$uploadedFile->setOriginalFileName('test.txt');
		$uploadedFile->setFormId(1);
		$uploadedFile->setFileId(127);
		$uploadedFile->setCreated(1711996822);

		$this->uploadedFileMapper->expects($this->once())
			->method('findUploadedEarlierThan')
			->willReturn([$uploadedFile]);

		$userFolder = $this->createUserFolderMock();
		$userFolder->method('getPath')->willReturn('/someUser/files');
		$this->rootFolder->expects($this->atLeastOnce())
			->method('getUserFolder')
			->willReturn($userFolder);
		$this->circlesService->expects($this->once())->method('clearCache');

		$this->cleanupUploadedFilesJob->run([]);
	}

	public function testForgetsTheFilesOfAFormWithoutStorage(): void {
		$this->formMapper->method('findById')->willReturn(Form::fromParams(['id' => 1, 'ownerId' => 'deletedUser']));
		$uploadedFile = UploadedFile::fromParams(['formId' => 1, 'fileId' => 127]);
		$this->uploadedFileMapper->method('findUploadedEarlierThan')->willReturn([$uploadedFile]);
		$this->rootFolder->method('getUserFolder')->willThrowException(new \Exception('no user'));
		$this->uploadedFileMapper->expects($this->once())->method('delete')->with($uploadedFile);

		$this->cleanupUploadedFilesJob->run([]);
	}

	public function testAFileThatCannotBeDeletedDoesNotKeepTheOthers(): void {
		$this->formMapper->method('findById')->willReturn(Form::fromParams(['id' => 1, 'ownerId' => 'someUser']));
		$uploadedFiles = array_map(static fn (int $fileId): UploadedFile => UploadedFile::fromParams(['formId' => 1, 'fileId' => $fileId]), [127, 128]);
		$this->uploadedFileMapper->method('findUploadedEarlierThan')->willReturn($uploadedFiles);
		$protected = $this->createMock(File::class);
		$protected->method('delete')->willThrowException(new NotPermittedException());
		$file = $this->createMock(File::class);
		$file->expects($this->once())->method('delete');
		$protectedFolder = $this->createMock(Folder::class);
		$protectedFolder->method('getName')->willReturn('-2');
		$protectedFolder->method('delete')->willThrowException(new NotPermittedException());
		$expiredFolder = $this->createMock(Folder::class);
		$expiredFolder->method('getName')->willReturn('-1');
		$expiredFolder->expects($this->once())->method('delete');
		$unsubmittedFolder = $this->createMock(Folder::class);
		$unsubmittedFolder->method('getDirectoryListing')->willReturn([$protectedFolder, $expiredFolder]);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('getPath')->willReturn('/someUser/files');
		$userFolder->method('getFirstNodeById')->willReturnMap([[127, $protected], [128, $file]]);
		$userFolder->method('get')->with(Constants::UNSUBMITTED_FILES_FOLDER)->willReturn($unsubmittedFolder);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$this->uploadedFileMapper->expects($this->once())->method('delete')->with($uploadedFiles[1]);

		$this->cleanupUploadedFilesJob->run([]);
	}

	public function testKeepsTheFilesOfATeamWhoseFolderIsNotAvailable(): void {
		$this->formMapper->method('findById')->willReturn(Form::fromParams(['id' => 1, 'ownerId' => 'someUser', 'teamId' => 'team1']));
		$this->uploadedFileMapper->method('findUploadedEarlierThan')->willReturn([UploadedFile::fromParams(['formId' => 1, 'fileId' => 127])]);
		$this->uploadedFileMapper->expects($this->never())->method('delete');

		$this->cleanupUploadedFilesJob->run([]);
	}
}
