<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\BackgroundJob;

use OCA\Forms\BackgroundJob\RemoveFilesShareJob;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\UploadedFilesShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class RemoveFilesShareJobTest extends TestCase {
	#[TestWith([true, null, 1, null])]
	#[TestWith([true, TeamFolderNotAvailableException::class, 2, 1480])]
	#[TestWith([true, TeamFolderNotAvailableException::class, 100, 87400])]
	#[TestWith([true, \RuntimeException::class, 1, 1060])]
	#[TestWith([false, null, 1, null])]
	public function testRepeatsUntilItSucceeds(bool $formExists, ?string $exception, int $attempt, ?int $runAfter): void {
		$form = Form::fromParams(['id' => 1, 'teamId' => 'team1']);
		$formMapper = $this->createMock(FormMapper::class);
		$formMapper->method('findById')->with(1, true)->willReturnCallback(static fn (): Form => $formExists ? $form : throw new DoesNotExistException(''));
		$shareService = $this->createMock(UploadedFilesShareService::class);
		$remove = $shareService->expects($formExists ? $this->once() : $this->never())->method('removeForFormerCollaborator')->with($form, 0, 'carol', 'owner');
		if ($exception !== null) {
			$remove->willThrowException(new $exception());
		}
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);
		$argument = ['formId' => 1, 'shareType' => 0, 'shareWith' => 'carol', 'sharedBy' => 'owner', 'attempt' => $attempt];
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($runAfter === null ? $this->never() : $this->once())->method('scheduleAfter')
			->with(RemoveFilesShareJob::class, $runAfter, ['attempt' => $attempt + 1] + $argument);

		(new RemoveFilesShareJob($time, $formMapper, $this->createMock(CirclesService::class), $shareService, $jobList, $this->createMock(LoggerInterface::class)))->run($argument);
	}
}
