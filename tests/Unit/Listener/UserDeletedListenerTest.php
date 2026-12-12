<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Listener;

use OCA\Forms\BackgroundJob\UserDeletedJob;
use OCA\Forms\Db\FavoriteMapper;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Listener\UserDeletedListener;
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
	private ShareMapper|MockObject $shareMapper;
	private SubmissionMapper|MockObject $submissionMapper;
	private FavoriteMapper|MockObject $favoriteMapper;

	public function setUp(): void {
		parent::setUp();
		$this->jobList = $this->createMock(IJobList::class);
		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->submissionMapper = $this->createMock(SubmissionMapper::class);
		$this->favoriteMapper = $this->createMock(FavoriteMapper::class);
		$this->userDeletedListener = new UserDeletedListener($this->jobList, $this->shareMapper, $this->submissionMapper, $this->favoriteMapper);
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

		$this->shareMapper->expects($this->once())
			->method('deleteByShareWith')
			->with(IShare::TYPE_USER, 'someUser');
		$this->submissionMapper->expects($this->once())
			->method('anonymizeByUser')
			->with('someUser');
		$this->favoriteMapper->expects($this->once())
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
		$this->jobList->expects($this->never())
			->method('add');
		$this->shareMapper->expects($this->never())
			->method('deleteByShareWith');
		$this->submissionMapper->expects($this->never())
			->method('anonymizeByUser');

		$this->userDeletedListener->handle($event);
	}
}
