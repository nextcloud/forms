<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Listener;

use OCA\Circles\Events\MembershipsRemovedEvent;
use OCA\Circles\Model\Membership;
use OCA\Forms\Listener\LinkedFileMembershipListener;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\FormsService;
use OCP\Group\Events\BeforeGroupDeletedEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\UserAddedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\IGroup;
use OCP\IUser;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class LinkedFileMembershipListenerTest extends TestCase {
	private FormsService|MockObject $formsService;
	private CirclesService|MockObject $circlesService;
	private LinkedFileMembershipListener $listener;
	private IGroup|MockObject $group;
	private IUser|MockObject $user;

	public function setUp(): void {
		parent::setUp();
		$this->formsService = $this->createMock(FormsService::class);
		$this->circlesService = $this->createMock(CirclesService::class);
		$this->listener = new LinkedFileMembershipListener($this->formsService, $this->circlesService);
		$this->group = $this->createMock(IGroup::class);
		$this->group->method('getGID')->willReturn('someGroup');
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('former');
	}

	public function testUserRemoved(): void {
		$this->formsService->expects($this->once())
			->method('unlinkFilesOfFormerMember')
			->with(IShare::TYPE_GROUP, ['someGroup'], 'former');

		$this->listener->handle(new UserRemovedEvent($this->group, $this->user));
	}

	public function testGroupDeleted(): void {
		$this->formsService->method('getGroupMembersWithLinkedFile')->with('someGroup')->willReturn(['former']);
		$this->formsService->expects($this->once())
			->method('unlinkFilesOfFormerMember')
			->with(IShare::TYPE_GROUP, ['someGroup'], 'former');

		$this->listener->handle(new BeforeGroupDeletedEvent($this->group));
		$this->listener->handle(new GroupDeletedEvent($this->group));
	}

	public function testGroupDeletionFailed(): void {
		$this->formsService->method('getGroupMembersWithLinkedFile')->willReturn(['former']);
		$this->formsService->expects($this->never())->method('unlinkFilesOfFormerMember');

		$this->listener->handle(new BeforeGroupDeletedEvent($this->group));
	}

	public function testMembershipsRemoved(): void {
		if (!class_exists(MembershipsRemovedEvent::class)) {
			$this->markTestSkipped('Circles app not available');
		}

		$memberships = [];
		foreach ([['member1', 'team1'], ['member1', 'team2'], ['nestedTeam', 'team1']] as [$memberId, $teamId]) {
			$membership = $this->createMock(Membership::class);
			$membership->method('getSingleId')->willReturn($memberId);
			$membership->method('getCircleId')->willReturn($teamId);
			$memberships[] = $membership;
		}
		$this->circlesService->expects($this->once())->method('clearMembershipCache');
		$this->circlesService->method('getUserIdOfMember')->willReturnMap([['member1', 'former'], ['nestedTeam', null]]);
		$this->formsService->expects($this->once())
			->method('unlinkFilesOfFormerMember')
			->with(IShare::TYPE_CIRCLE, ['team1', 'team2'], 'former');

		$this->listener->handle(new MembershipsRemovedEvent($memberships));
	}

	public function testWrongEvent(): void {
		$this->formsService->expects($this->never())->method('unlinkFilesOfFormerMember');

		$this->listener->handle(new UserAddedEvent($this->group, $this->user));
	}
}
