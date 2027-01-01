<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Listener;

use OCA\Circles\Events\ChangingCircleOwnerEvent;
use OCA\Circles\Events\DestroyingCircleEvent;
use OCA\Circles\Events\MembershipsRemovedEvent;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Member;
use OCA\Circles\Model\Membership;
use OCA\Forms\BackgroundJob\ReconcileTeamJob;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Listener\TeamLifecycleListener;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\TeamFormsService;
use OCP\BackgroundJob\IJobList;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class TeamLifecycleListenerTest extends TestCase {
	private TeamFormsService|MockObject $teamFormsService;
	private CirclesService|MockObject $circlesService;
	private FormsService|MockObject $formsService;
	private FormMapper|MockObject $formMapper;
	private ShareMapper|MockObject $shareMapper;
	private IJobList|MockObject $jobList;
	private LoggerInterface|MockObject $logger;
	private TeamLifecycleListener $listener;

	protected function setUp(): void {
		parent::setUp();
		$this->teamFormsService = $this->createMock(TeamFormsService::class);
		$this->circlesService = $this->createMock(CirclesService::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->listener = new TeamLifecycleListener($this->teamFormsService, $this->circlesService, $this->formsService, $this->formMapper, $this->shareMapper, $this->jobList, $this->logger);
	}

	private function createTeam(): Circle&MockObject {
		$team = $this->createMock(Circle::class);
		$team->method('getSingleId')->willReturn('team1');
		return $team;
	}

	public static function dataNewOwner(): array {
		return [
			'user' => [Member::TYPE_USER, true, 'alice'],
			'user of another server' => [Member::TYPE_USER, false, null],
			'group' => [Member::TYPE_GROUP, true, null],
		];
	}

	#[DataProvider('dataNewOwner')]
	public function testOwnerChange(int $type, bool $isLocal, ?string $ownerId): void {
		if (!class_exists(ChangingCircleOwnerEvent::class)) {
			$this->markTestSkipped('The event is available since Nextcloud 36');
		}
		$owner = $this->createMock(Member::class);
		$owner->method('getUserType')->willReturn($type);
		$owner->method('isLocal')->willReturn($isLocal);
		$owner->method('getUserId')->willReturn('alice');
		$event = $this->createMock(ChangingCircleOwnerEvent::class);
		$event->method('getCircle')->willReturn($this->createTeam());
		$event->method('getNewOwner')->willReturn($owner);
		$this->teamFormsService->expects($ownerId === null ? $this->never() : $this->once())->method('updateTeamOwner')->with('team1', $ownerId);
		$this->jobList->expects($ownerId === null ? $this->once() : $this->never())->method('add')->with(ReconcileTeamJob::class, ['teamId' => 'team1']);

		$this->listener->handle($event);
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testDeletedTeam(bool $isMoved): void {
		$event = $this->createMock(DestroyingCircleEvent::class);
		$event->method('getCircle')->willReturn($this->createTeam());
		$calls = [];
		$this->teamFormsService->expects($this->once())->method('finishMoves')->with('team1')->willReturnCallback(static function () use (&$calls, $isMoved): bool {
			$calls[] = 'finishMoves';
			return $isMoved;
		});
		$this->teamFormsService->expects($this->once())->method('deleteFormsOfTeam')->with('team1')->willReturnCallback(static function () use (&$calls): void {
			$calls[] = 'deleteFormsOfTeam';
		});
		$this->circlesService->method('keepTeamFolder')->with('team1')->willReturnCallback(static function () use (&$calls): void {
			$calls[] = 'keepTeamFolder';
		});
		$this->formsService->expects($this->once())->method('deleteSharesWith')->with(IShare::TYPE_CIRCLE, 'team1')->willReturn([7]);
		$this->formsService->expects($this->once())->method('removeFavoritesAndLabelsWithoutAccess')->with([7]);

		$this->listener->handle($event);
		$this->assertSame(['deleteFormsOfTeam', 'finishMoves', ...($isMoved ? [] : ['keepTeamFolder'])], $calls);
	}

	public function testRemovedMemberships(): void {
		$memberships = array_map(fn (array $ids): Membership => $this->createConfiguredMock(Membership::class, ['getCircleId' => $ids[0], 'getSingleId' => $ids[1]]), [
			['team1', 'single1'],
			['team2', 'single1'],
			['team1', 'group1'],
		]);
		$this->circlesService->method('getUserIdOfMember')->willReturnMap([['single1', 'alice'], ['group1', null]]);
		$this->shareMapper->expects($this->exactly(2))->method('findFormIdsByShareWith')
			->willReturnMap([[IShare::TYPE_CIRCLE, 'team1', [7, 8]], [IShare::TYPE_CIRCLE, 'team2', []]]);
		$this->formMapper->method('findOwningTeamIds')->willReturn(['team1', 'team3']);
		$this->jobList->expects($this->once())->method('add')->with(ReconcileTeamJob::class, ['teamId' => 'team1']);
		$cleaned = [];
		$this->formsService->method('removeFavoritesAndLabelsWithoutAccess')->willReturnCallback(static function (array $formIds, ?string $userId) use (&$cleaned): void {
			$cleaned[] = [$formIds, $userId];
		});

		$this->listener->handle(new MembershipsRemovedEvent($memberships));

		$this->assertSame([[[7, 8], 'alice'], [[7, 8], null]], $cleaned);
	}

	public function testErrorsDoNotInterruptTheChangeOfTheTeam(): void {
		$event = $this->createMock(DestroyingCircleEvent::class);
		$event->method('getCircle')->willReturn($this->createTeam());
		$this->teamFormsService->method('deleteFormsOfTeam')->willThrowException(new \RuntimeException());
		$this->logger->expects($this->once())->method('error');
		$this->circlesService->expects($this->once())->method('keepTeamFolder')->with('team1');

		$this->listener->handle($event);
	}
}
