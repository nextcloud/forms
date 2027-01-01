<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Listener;

use OCA\Forms\BackgroundJob\UserDeletedJob;
use OCA\Forms\Db\FavoriteMapper;
use OCA\Forms\Db\FormLabelMapper;
use OCA\Forms\Db\LabelMapper;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Listener\UserDeletedListener;
use OCA\Forms\Service\FormsService;
use OCP\BackgroundJob\IJobList;
use OCP\IUser;
use OCP\Share\IShare;
use OCP\User\Events\UserCreatedEvent;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class UserDeletedListenerTest extends TestCase {
	private UserDeletedListener $userDeletedListener;
	private IJobList|MockObject $jobList;
	private FormsService|MockObject $formsService;
	private SubmissionMapper|MockObject $submissionMapper;
	private FavoriteMapper|MockObject $favoriteMapper;
	private FormLabelMapper|MockObject $formLabelMapper;
	private LabelMapper|MockObject $labelMapper;

	public function setUp(): void {
		parent::setUp();
		$this->jobList = $this->createMock(IJobList::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->submissionMapper = $this->createMock(SubmissionMapper::class);
		$this->favoriteMapper = $this->createMock(FavoriteMapper::class);
		$this->formLabelMapper = $this->createMock(FormLabelMapper::class);
		$this->labelMapper = $this->createMock(LabelMapper::class);
		$this->userDeletedListener = new UserDeletedListener($this->jobList, $this->formsService, $this->submissionMapper, $this->favoriteMapper, $this->formLabelMapper, $this->labelMapper);
	}

	public function testHandle() {
		$user = $this->createMock(IUser::class);
		$user->expects($this->once())
			->method('getUID')
			->willReturn('someUser');
		$event = $this->createMock(UserDeletedEvent::class);
		$event->expects($this->once())
			->method('getUser')
			->willReturn($user);

		$this->formsService->expects($this->once())
			->method('deleteSharesWith')
			->with(IShare::TYPE_USER, 'someUser');
		$this->formsService->expects($this->once())
			->method('clearCreator')
			->with('someUser');
		$this->submissionMapper->expects($this->once())
			->method('anonymizeByUser')
			->with('someUser');
		$this->favoriteMapper->expects($this->once())
			->method('deleteByUser')
			->with('someUser');
		$this->formLabelMapper->expects($this->once())
			->method('deleteByUser')
			->with('someUser');
		$this->labelMapper->expects($this->once())
			->method('deleteByUser')
			->with('someUser');
		$this->jobList->expects($this->once())
			->method('add')
			->with(UserDeletedJob::class, ['owner_id' => 'someUser']);

		$this->userDeletedListener->handle($event);
	}

	public function testWrongEvent() {
		$event = $this->createMock(UserCreatedEvent::class);
		$this->favoriteMapper->expects($this->never())
			->method('deleteByUser');
		$this->labelMapper->expects($this->never())
			->method('deleteByUser');
		$this->jobList->expects($this->never())
			->method('add');
		$this->formsService->expects($this->never())
			->method('deleteSharesWith');
		$this->submissionMapper->expects($this->never())
			->method('anonymizeByUser');

		$this->userDeletedListener->handle($event);
	}
}
