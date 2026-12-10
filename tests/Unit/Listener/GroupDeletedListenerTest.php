<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Listener;

use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Listener\GroupDeletedListener;
use OCP\Group\Events\GroupCreatedEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\IGroup;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class GroupDeletedListenerTest extends TestCase {
	private GroupDeletedListener $groupDeletedListener;
	private ShareMapper|MockObject $shareMapper;

	public function setUp(): void {
		parent::setUp();
		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->groupDeletedListener = new GroupDeletedListener($this->shareMapper);
	}

	public function testHandle(): void {
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('someGroup');

		$this->shareMapper->expects($this->once())
			->method('deleteByShareWith')
			->with(IShare::TYPE_GROUP, 'someGroup');

		$this->groupDeletedListener->handle(new GroupDeletedEvent($group));
	}

	public function testWrongEvent(): void {
		$this->shareMapper->expects($this->never())
			->method('deleteByShareWith');

		$this->groupDeletedListener->handle(new GroupCreatedEvent($this->createMock(IGroup::class)));
	}
}
