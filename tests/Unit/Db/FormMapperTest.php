<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Db;

use OCA\Forms\Db\FavoriteMapper;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormLabelMapper;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Db\UploadedFile;
use OCA\Forms\Db\UploadedFileMapper;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\UploadedFilesShareService;
use OCP\Comments\ICommentsManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class FormMapperTest extends TestCase {
	private FormMapper $formMapper;
	private UploadedFilesShareService|MockObject $uploadedFilesShareService;
	private SubmissionMapper|MockObject $submissionMapper;
	private FavoriteMapper|MockObject $favoriteMapper;
	private FormLabelMapper|MockObject $formLabelMapper;
	private FilePathHelper|MockObject $filePathHelper;
	private UploadedFileMapper|MockObject $uploadedFileMapper;

	protected function setUp(): void {
		parent::setUp();

		$this->uploadedFilesShareService = $this->createMock(UploadedFilesShareService::class);
		$this->submissionMapper = $this->createMock(SubmissionMapper::class);
		$this->favoriteMapper = $this->createMock(FavoriteMapper::class);
		$this->formLabelMapper = $this->createMock(FormLabelMapper::class);

		$this->filePathHelper = $this->createMock(FilePathHelper::class);
		$this->uploadedFileMapper = $this->createMock(UploadedFileMapper::class);

		$this->formMapper = $this->getMockBuilder(FormMapper::class)
			->setConstructorArgs([
				$this->createMock(IDBConnection::class),
				$this->createMock(QuestionMapper::class),
				$this->createMock(ShareMapper::class),
				$this->submissionMapper,
				$this->createMock(ConfigService::class),
				$this->createMock(ICommentsManager::class),
				$this->filePathHelper,
				$this->uploadedFileMapper,
				$this->uploadedFilesShareService,
				$this->createMock(LoggerInterface::class),
				$this->favoriteMapper,
				$this->formLabelMapper,
			])
			->onlyMethods(['delete'])
			->getMock();
	}

	public function testDeleteFormCleansUpUploadedFilesShares(): void {
		$form = new Form();
		$form->setId(2);
		$form->setOwnerId('alice');

		$this->uploadedFilesShareService->expects($this->once())
			->method('removeAllForForm')
			->with($form);

		$this->formMapper->deleteForm($form);
	}

	public function testDeleteFormDeletesSubmissionsWithTheirUploadedFiles(): void {
		$form = new Form();
		$form->setId(2);
		$form->setOwnerId('alice');

		$this->submissionMapper->expects($this->once())
			->method('deleteByForm')
			->with($form);

		$this->formMapper->deleteForm($form);
	}

	public function testDeleteFormRemovesFavoritesAndLabels(): void {
		$form = new Form();
		$form->setId(2);
		$form->setOwnerId('alice');

		$this->favoriteMapper->expects($this->once())
			->method('deleteByForm')
			->with(2);
		$this->formLabelMapper->expects($this->once())
			->method('deleteByForm')
			->with(2);

		$this->formMapper->deleteForm($form);
	}

	#[DataProvider('dataDeleteFormRemovesItsFiles')]
	public function testDeleteFormRemovesItsFiles(bool $hasStorage): void {
		$form = Form::fromParams(['id' => 2, 'ownerId' => 'alice', 'teamId' => 'team1']);
		$file = $this->createMock(File::class);
		$this->filePathHelper->method('findUploadedFile')->with($form, 100)->willReturn($hasStorage ? $file : null);
		$this->uploadedFileMapper->method('findByFormId')->with(2)->willReturn([UploadedFile::fromParams(['formId' => 2, 'fileId' => 100])]);

		$folder = $this->createMock(Folder::class);
		$this->filePathHelper->method('getAllFormFolders')->with($form)->willReturn($hasStorage ? [$folder] : []);

		$file->expects($hasStorage ? $this->once() : $this->never())->method('delete');
		$folder->expects($hasStorage ? $this->once() : $this->never())->method('delete');
		$this->uploadedFileMapper->expects($this->once())->method('deleteByFormId')->with(2);

		$this->formMapper->deleteForm($form);
	}

	public function testDeleteFormDeletesFilesThatAreNotAvailableLater(): void {
		$form = Form::fromParams(['id' => 2, 'ownerId' => 'alice', 'teamId' => 'team1']);
		$this->uploadedFileMapper->method('findByFormId')->willReturn([UploadedFile::fromParams(['formId' => 2, 'fileId' => 100])]);
		$this->filePathHelper->method('findUploadedFile')->willThrowException(new TeamFolderNotAvailableException());
		$this->filePathHelper->method('getAllFormFolders')->willThrowException(new TeamFolderNotAvailableException());
		$fileIds = [];
		$this->filePathHelper->method('deleteFilesLater')->willReturnCallback(static function (Form $of, array $ids = []) use (&$fileIds): void {
			$fileIds[] = $ids;
		});

		$this->formMapper->deleteForm($form);

		$this->assertSame([[100], []], $fileIds);
	}

	public static function dataDeleteFormRemovesItsFiles(): array {
		return ['with storage' => [true], 'team without team folder' => [false]];
	}
}
