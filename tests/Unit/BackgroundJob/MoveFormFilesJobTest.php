<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\BackgroundJob;

use OCA\Forms\BackgroundJob\MoveFormFilesJob;
use OCA\Forms\BackgroundJob\SyncSubmissionsWithLinkedFileJob;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\TeamFormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\Folder;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class MoveFormFilesJobTest extends TestCase {
	private const ARGUMENT = ['formId' => 42, 'sourceOwnerId' => 'member', 'sourceTeamId' => null, 'attempt' => 1];

	private FormMapper|MockObject $formMapper;
	private TeamFormsService|MockObject $teamFormsService;
	private FilePathHelper|MockObject $filePathHelper;
	private IJobList|MockObject $jobList;
	private IAppConfig|MockObject $appConfig;
	private MoveFormFilesJob $job;

	protected function setUp(): void {
		parent::setUp();
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->teamFormsService = $this->createMock(TeamFormsService::class);
		$this->filePathHelper = $this->createMock(FilePathHelper::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('userExists')->willReturnCallback(static fn (string $userId): bool => $userId === 'member');
		$this->job = new MoveFormFilesJob($time, $this->formMapper, $this->teamFormsService, $this->filePathHelper, $userManager, $this->jobList, $this->appConfig, $this->createMock(LoggerInterface::class));
	}

	private function createForm(array $values = []): Form {
		$form = Form::fromParams($values + ['id' => 42, 'teamId' => 'team1', 'ownerId' => 'teamOwner', 'lockedBy' => null, 'lockedUntil' => 0]);
		$this->formMapper->method('findById')->with(42, true)->willReturn($form);
		return $form;
	}

	public function testMovesTheFilesAndUnlocksTheForm(): void {
		$form = $this->createForm(['fileId' => 5]);
		$this->teamFormsService->expects($this->once())->method('moveFiles')
			->with($form, $this->callback(static fn (Form $source): bool => [$source->getId(), $source->getOwnerId(), $source->getTeamId()] === [42, 'member', null]));
		$this->formMapper->expects($this->once())->method('update')->with($form);
		$this->appConfig->expects($this->once())->method('deleteAppValue')->with('moveFiles_42');
		$this->jobList->expects($this->once())->method('add')->with(SyncSubmissionsWithLinkedFileJob::class, ['form_id' => 42]);

		$this->job->run(self::ARGUMENT);

		$this->assertSame([null, null], [$form->getLockedBy(), $form->getLockedUntil()]);
	}

	public function testKeepsALockSetSinceTheMove(): void {
		$form = $this->createForm(['lockedBy' => 'admin']);
		$this->job->run(self::ARGUMENT);
		$this->assertSame(['admin', 0], [$form->getLockedBy(), $form->getLockedUntil()]);
	}

	public static function dataRetries(): array {
		return ['first' => [1, 1060], 'late' => [50, 1000 + 86400]];
	}

	#[DataProvider('dataRetries')]
	public function testRepeatsAFailedMoveWithTheFormLocked(int $attempt, int $runAfter): void {
		$form = $this->createForm();
		$this->teamFormsService->method('moveFiles')->willThrowException(new \RuntimeException());
		$this->formMapper->expects($this->never())->method('update');
		$scheduled = [];
		$this->jobList->method('scheduleAfter')->willReturnCallback(function (string $job, int $time, array $argument) use (&$scheduled): void {
			$scheduled[] = [$time, $argument];
		});
		$this->jobList->expects($this->never())->method('remove');
		$this->appConfig->expects($this->never())->method('deleteAppValue');

		$this->job->run(['attempt' => $attempt] + self::ARGUMENT);

		$next = ['attempt' => $attempt + 1] + self::ARGUMENT;
		$this->assertSame([[1000 + 43200, $next], [$runAfter, $next]], $scheduled);
		$this->assertSame(0, $form->getLockedUntil());
	}

	public function testAnInterruptedMoveIsRepeated(): void {
		$this->createForm();
		$isScheduled = false;
		$this->jobList->expects($this->once())->method('scheduleAfter')->willReturnCallback(function () use (&$isScheduled): void {
			$isScheduled = true;
		});
		$this->teamFormsService->expects($this->once())->method('moveFiles')->willReturnCallback(function () use (&$isScheduled): void {
			$this->assertTrue($isScheduled);
		});
		$this->jobList->expects($this->once())->method('remove')->with(MoveFormFilesJob::class, ['attempt' => 2] + self::ARGUMENT);

		$this->job->run(self::ARGUMENT);
	}

	public static function dataMissingUser(): array {
		return ['first attempts' => [10, null, false], 'given up' => [11, null, true], 'files of a team' => [11, 'team2', false]];
	}

	#[DataProvider('dataMissingUser')]
	public function testUnlocksTheFormOfADeletedUser(int $attempt, ?string $sourceTeamId, bool $isGivenUp): void {
		$form = $this->createForm();
		$this->teamFormsService->expects($isGivenUp ? $this->never() : $this->once())->method('moveFiles')->willThrowException(new \RuntimeException());
		$this->teamFormsService->expects($isGivenUp ? $this->once() : $this->never())->method('unlinkMissingFile')->with($form);
		$this->teamFormsService->expects($isGivenUp ? $this->once() : $this->never())->method('shareFiles')->with($form);

		$this->job->run(['attempt' => $attempt, 'sourceOwnerId' => 'deleted', 'sourceTeamId' => $sourceTeamId] + self::ARGUMENT);
		$this->assertSame($isGivenUp ? null : 0, $form->getLockedUntil());
	}

	public function testDeletesTheFilesOfAFormThatIsGone(): void {
		$this->formMapper->method('findById')->willThrowException(new DoesNotExistException(''));
		$folder = $this->createMock(Folder::class);
		$folder->expects($this->once())->method('delete');
		$this->filePathHelper->method('getAllFormFolders')->willReturn([$folder]);
		$this->teamFormsService->expects($this->never())->method('moveFiles');
		$this->appConfig->expects($this->once())->method('deleteAppValue')->with('moveFiles_42');

		$this->job->run(self::ARGUMENT);
	}
}
