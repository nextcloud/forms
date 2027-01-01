<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\BackgroundJob;

use OCA\Forms\BackgroundJob\ReshareTeamFilesJob;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\UploadedFilesShareService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\NotFoundException;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ReshareTeamFilesJobTest extends TestCase {
	public function testReplacesTheSharesOfThePreviousOwner(): void {
		$form = Form::fromParams(['id' => 1, 'teamId' => 'team1']);
		$trashed = Form::fromParams(['id' => 2, 'teamId' => 'team1', 'deletedAt' => 1000]);
		$moving = Form::fromParams(['id' => 3, 'teamId' => 'team1']);
		$moving->lockForMovingFiles();
		$formMapper = $this->createMock(FormMapper::class);
		$formMapper->method('findByTeam')->with('team1')->willReturn([$form, $trashed, $moving]);
		$removed = [];
		$shareService = $this->createMock(UploadedFilesShareService::class);
		$shareService->method('removeAllForForm')->willReturnCallback(static function (Form $form, ?string $sharedBy) use (&$removed): void {
			$removed[] = [$form->getId(), $sharedBy];
		});
		$shareService->expects($this->once())->method('addAllForForm')->with($form);

		$job = new ReshareTeamFilesJob($this->createMock(ITimeFactory::class), $formMapper, $this->createMock(CirclesService::class), $shareService, $this->createMock(FilePathHelper::class), $this->createMock(IJobList::class), $this->createMock(LoggerInterface::class));
		$job->run(['teamId' => 'team1', 'previousOwnerIds' => ['previous'], 'attempt' => 1]);

		$this->assertSame([[1, 'previous'], [2, 'previous']], $removed);
	}

	#[TestWith([TeamFolderNotAvailableException::class, true])]
	#[TestWith([NotFoundException::class, false])]
	public function testIsRepeatedWhileTheTeamFolderIsNotAvailable(string $exception, bool $isRepeated): void {
		$formMapper = $this->createMock(FormMapper::class);
		$formMapper->method('findByTeam')->willReturn([Form::fromParams(['id' => 1, 'teamId' => 'team1'])]);
		$filePathHelper = $this->createMock(FilePathHelper::class);
		$filePathHelper->method('getStorageFolder')->willThrowException(new $exception());
		$shareService = $this->createMock(UploadedFilesShareService::class);
		$shareService->expects($this->never())->method('removeAllForForm');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);
		$argument = ['teamId' => 'team1', 'previousOwnerIds' => ['previous'], 'attempt' => 2];
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($isRepeated ? $this->once() : $this->never())->method('scheduleAfter')
			->with(ReshareTeamFilesJob::class, 1480, ['attempt' => 3] + $argument);

		(new ReshareTeamFilesJob($time, $formMapper, $this->createMock(CirclesService::class), $shareService, $filePathHelper, $jobList, $this->createMock(LoggerInterface::class)))->run($argument);
	}
}
