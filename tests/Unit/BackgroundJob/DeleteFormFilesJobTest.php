<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\BackgroundJob;

use OCA\Forms\BackgroundJob\DeleteFormFilesJob;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\TeamFormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\File;
use OCP\Files\Folder;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class DeleteFormFilesJobTest extends TestCase {
	private const ARGUMENT = ['formId' => 42, 'ownerId' => 'owner', 'teamId' => 'team1', 'fileIds' => [7], 'attempt' => 1];

	private FormMapper&MockObject $formMapper;
	private FilePathHelper&MockObject $filePathHelper;
	private TeamFormsService&MockObject $teamFormsService;
	private IJobList&MockObject $jobList;
	private DeleteFormFilesJob $job;

	protected function setUp(): void {
		parent::setUp();
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->filePathHelper = $this->createMock(FilePathHelper::class);
		$this->teamFormsService = $this->createMock(TeamFormsService::class);
		$this->jobList = $this->createMock(IJobList::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);
		$this->job = new DeleteFormFilesJob($time, $this->formMapper, $this->filePathHelper, $this->teamFormsService, $this->createMock(CirclesService::class), $this->jobList, $this->createMock(LoggerInterface::class));
	}

	public function testDeletesTheFilesOfADeletedForm(): void {
		$this->formMapper->method('findById')->with(42, true)->willThrowException(new DoesNotExistException(''));
		$isTeamForm = $this->callback(static fn (Form $form): bool => [$form->getId(), $form->getOwnerId(), $form->getTeamId()] === [42, 'owner', 'team1']);
		$folder = $this->createMock(Folder::class);
		$folder->expects($this->once())->method('delete');
		$this->filePathHelper->method('getAllFormFolders')->with($isTeamForm)->willReturn([$folder]);
		$file = $this->createMock(File::class);
		$file->expects($this->once())->method('delete');
		$this->filePathHelper->method('findUploadedFile')->with($isTeamForm, 7)->willReturn($file);
		$this->jobList->expects($this->never())->method('scheduleAfter');

		$this->job->run(self::ARGUMENT);
	}

	public function testDeletesTheFilesOfDeletedAnswers(): void {
		$form = Form::fromParams(['id' => 42, 'ownerId' => 'alice']);
		$this->formMapper->method('findById')->willReturn($form);
		$storages = [];
		$this->teamFormsService->method('deleteFilesWithoutAnswers')->willReturnCallback(static function (Form $cleaned, Form $storedAs) use ($form, &$storages): void {
			self::assertSame($form, $cleaned);
			$storages[] = [$storedAs->getId(), $storedAs->getOwnerId(), $storedAs->getTeamId()];
		});
		$this->filePathHelper->expects($this->never())->method('getAllFormFolders');

		$this->job->run(self::ARGUMENT);

		$this->assertSame([[42, 'alice', null], [42, 'owner', 'team1']], $storages);
	}

	#[TestWith([1, 1060])]
	#[TestWith([39, 87400])]
	#[TestWith([40, null])]
	public function testRepeatsAFailedDeletion(int $attempt, ?int $runAfter): void {
		$this->formMapper->method('findById')->willThrowException(new DoesNotExistException(''));
		$this->filePathHelper->method('getAllFormFolders')->willThrowException(new TeamFolderNotAvailableException());
		$this->jobList->expects($runAfter === null ? $this->never() : $this->once())->method('scheduleAfter')
			->with(DeleteFormFilesJob::class, $runAfter, ['attempt' => $attempt + 1] + self::ARGUMENT);

		$this->job->run(['attempt' => $attempt] + self::ARGUMENT);
	}
}
