<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Listener;

use OCA\Forms\Db\FavoriteMapper;
use OCA\Forms\Db\FormLabelMapper;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Listener\UserRemovedFromGroupListener;
use OCA\Forms\Service\FormsService;
use OCP\Group\Events\UserAddedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\IGroup;
use OCP\IUser;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class UserRemovedFromGroupListenerTest extends TestCase {
	private UserRemovedFromGroupListener $listener;
	private ShareMapper|MockObject $shareMapper;
	private FavoriteMapper|MockObject $favoriteMapper;
	private FormLabelMapper|MockObject $formLabelMapper;
	private FormsService|MockObject $formsService;
	private IGroup|MockObject $group;
	private IUser|MockObject $user;

	public function setUp(): void {
		parent::setUp();
		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->favoriteMapper = $this->createMock(FavoriteMapper::class);
		$this->formLabelMapper = $this->createMock(FormLabelMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->listener = new UserRemovedFromGroupListener(
			$this->shareMapper,
			$this->favoriteMapper,
			$this->formLabelMapper,
			$this->formsService,
		);

		$this->group = $this->createMock(IGroup::class);
		$this->group->method('getGID')->willReturn('someGroup');
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('former');
	}

	public function testHandle(): void {
		$this->favoriteMapper->method('findFormIdsByUser')->with('former')->willReturn([41, 42]);
		$this->formLabelMapper->method('findLabelIdsByUser')->with('former')->willReturn([42 => [7], 43 => [7, 8]]);
		$this->shareMapper->expects($this->once())
			->method('findFormIdsByShareWith')
			->with(IShare::TYPE_GROUP, 'someGroup')
			->willReturn([40, 42, 43]);
		$this->formsService->expects($this->once())
			->method('removeFavoritesAndLabelsWithoutAccess')
			->with([42, 43], 'former');

		$this->listener->handle(new UserRemovedEvent($this->group, $this->user));
	}

	public function testHandleWithoutFavoritesAndLabels(): void {
		$this->favoriteMapper->method('findFormIdsByUser')->willReturn([]);
		$this->formLabelMapper->method('findLabelIdsByUser')->willReturn([]);
		$this->shareMapper->expects($this->never())
			->method('findFormIdsByShareWith');
		$this->formsService->expects($this->never())
			->method('removeFavoritesAndLabelsWithoutAccess');

		$this->listener->handle(new UserRemovedEvent($this->group, $this->user));
	}

	public function testWrongEvent(): void {
		$this->favoriteMapper->expects($this->never())
			->method('findFormIdsByUser');
		$this->formsService->expects($this->never())
			->method('removeFavoritesAndLabelsWithoutAccess');

		$this->listener->handle(new UserAddedEvent($this->group, $this->user));
	}
}
