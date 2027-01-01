<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\BackgroundJob;

use OCA\Forms\BackgroundJob\UserDeletedJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class UserDeletedJobTest extends TestCase {
	private UserDeletedJob $userDeletedJob;
	private FormMapper|MockObject $formMapper;
	private FormsService|MockObject $formsService;
	private LoggerInterface|MockObject $logger;
	private IJobList|MockObject $jobList;

	public function setUp(): void {
		parent::setUp();
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);
		$this->jobList = $this->createMock(IJobList::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->userDeletedJob = new UserDeletedJob($this->formMapper, $this->formsService, $time, $this->logger, $this->jobList);
	}

	public function testHandle() {
		$form = $this->createMock(Form::class);
		$this->formMapper->expects($this->once())
			->method('findAllByOwnerId')
			->with('someUser', null, true)
			->willReturn([$form, $form, $form]);
		$this->formMapper->expects($this->never())
			->method('deleteForm');
		$this->formsService->expects($this->exactly(3))
			->method('deleteForm')
			->with($form, Constants::FORM_DELETE_CAUSE_OWNER_DELETED);
		$this->jobList->expects($this->never())->method('scheduleAfter');

		$this->userDeletedJob->run(['owner_id' => 'someUser']);
	}

	public function testAFailureDoesNotKeepTheOtherForms(): void {
		$forms = array_map(static fn (int $id): Form => Form::fromParams(['id' => $id]), [1, 2, 3]);
		$this->formMapper->method('findAllByOwnerId')->willReturn($forms);
		$deleted = [];
		$this->formsService->method('deleteForm')->willReturnCallback(static function (Form $form) use (&$deleted): void {
			if ($form->getId() === 2) {
				throw new \RuntimeException();
			}
			$deleted[] = $form->getId();
		});
		$this->jobList->expects($this->once())->method('scheduleAfter')->with(UserDeletedJob::class, 87400, ['owner_id' => 'someUser', 'form_ids' => [2]]);

		$this->userDeletedJob->run(['owner_id' => 'someUser']);

		$this->assertSame([1, 3], $deleted);
	}

	public function testARepetitionKeepsTheFormsOfANewUserWithTheSameId(): void {
		$forms = array_map(static fn (int $id): Form => Form::fromParams(['id' => $id]), [2, 4]);
		$this->formMapper->method('findAllByOwnerId')->willReturn($forms);
		$this->formsService->expects($this->once())->method('deleteForm')->with($forms[0]);
		$this->jobList->expects($this->never())->method('scheduleAfter');

		$this->userDeletedJob->run(['owner_id' => 'someUser', 'form_ids' => [2]]);
	}
}
