<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Listener;

use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Listener\GroupDeletedListener;
use OCA\Forms\Service\FormsService;
use OCP\Group\Events\GroupCreatedEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\IGroup;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class GroupDeletedListenerTest extends TestCase {
	private GroupDeletedListener $groupDeletedListener;
	private ShareMapper|MockObject $shareMapper;
	private FormsService|MockObject $formsService;

	public function setUp(): void {
		parent::setUp();
		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->groupDeletedListener = new GroupDeletedListener($this->shareMapper, $this->formsService);
	}

	public function testHandle(): void {
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('someGroup');

		$calls = [];
		$this->shareMapper->expects($this->once())
			->method('findFormIdsByShareWith')
			->with(IShare::TYPE_GROUP, 'someGroup')
			->willReturnCallback(function () use (&$calls): array {
				$calls[] = 'find';
				return [41, 42];
			});
		$this->shareMapper->expects($this->once())
			->method('deleteByShareWith')
			->with(IShare::TYPE_GROUP, 'someGroup')
			->willReturnCallback(function () use (&$calls): void {
				$calls[] = 'delete';
			});
		$this->formsService->expects($this->once())
			->method('removeFavoritesAndLabelsWithoutAccess')
			->with([41, 42])
			->willReturnCallback(function () use (&$calls): void {
				$calls[] = 'cleanup';
			});

		$this->groupDeletedListener->handle(new GroupDeletedEvent($group));

		$this->assertSame(['find', 'delete', 'cleanup'], $calls);
	}

	public function testWrongEvent(): void {
		$this->shareMapper->expects($this->never())
			->method('deleteByShareWith');
		$this->formsService->expects($this->never())
			->method('removeFavoritesAndLabelsWithoutAccess');

		$this->groupDeletedListener->handle(new GroupCreatedEvent($this->createMock(IGroup::class)));
	}
}
