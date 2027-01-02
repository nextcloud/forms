<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Circles\CirclesManager;
use OCA\Circles\Exceptions\CircleNotFoundException;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\FederatedUser;
use OCA\Circles\Model\Member;
use OCA\Forms\Service\CirclesService;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Test\TestCase;
use Throwable;

class CirclesServiceTest extends TestCase {
	private ContainerInterface&MockObject $container;
	private IAppManager&MockObject $appManager;
	private LoggerInterface&MockObject $logger;

	public function setUp(): void {
		if (!class_exists(CirclesManager::class)) {
			$this->markTestSkipped('Circles app not available');
		}

		parent::setUp();
		$this->container = $this->createMock(ContainerInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->appManager = $this->createMock(IAppManager::class);
	}

	public static function dataIsEnabled() {
		return [
			'not-enabled' => [
				false,
				false
			],
			'enabled' => [
				true,
				true
			]
		];
	}

	#[DataProvider('dataIsEnabled')]
	public function testIsEnabled($enabled, $expected) {
		$this->appManager->expects($this->once())
			->method('isEnabledForUser')
			->with('circles')
			->willReturn($enabled);
		$circlesService = new CirclesService($this->appManager, $this->container, $this->logger);
		$this->assertEquals($circlesService->isCirclesEnabled(), $expected);
	}

	public static function dataGetUserIdOfMember(): array {
		return [
			'local user' => [Member::TYPE_USER, true, 'user1'],
			'user of another server' => [Member::TYPE_USER, false, null],
			'team' => [Member::TYPE_CIRCLE, true, null],
		];
	}

	#[DataProvider('dataGetUserIdOfMember')]
	public function testGetUserIdOfMember(int $type, bool $isLocal, ?string $expected): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$member = $this->createMock(FederatedUser::class);
		$member->method('getUserType')->willReturn($type);
		$member->method('isLocal')->willReturn($isLocal);
		$member->method('getUserId')->willReturn('user1');
		$circlesManager = $this->createMock(CirclesManager::class);
		$circlesManager->method('getFederatedUser')->with('member1')->willReturn($member);
		$this->container->method('get')->willReturn($circlesManager);

		$circlesService = new CirclesService($this->appManager, $this->container, $this->logger);
		$this->assertSame($expected, $circlesService->getUserIdOfMember('member1'));
	}

	public function testGetUserIdOfMemberUnknown(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$this->container->method('get')->willThrowException(new \RuntimeException('not found'));
		$this->logger->expects($this->once())->method('warning');

		$circlesService = new CirclesService($this->appManager, $this->container, $this->logger);
		$this->assertNull($circlesService->getUserIdOfMember('member1'));
	}

	public function testGetUserIdOfMemberWithoutTeams(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(false);
		$this->container->expects($this->never())->method('get');

		$circlesService = new CirclesService($this->appManager, $this->container, $this->logger);
		$this->assertNull($circlesService->getUserIdOfMember('member1'));
	}

	public static function dataGetCircle() {
		$circle = self::createStub(Circle::class);

		return [
			'valid-circle' => [
				true,
				false,
				$circle,
				$circle
			],
			'invalid-circle' => [
				true,
				true,
				$circle,
				null,
			],
			'disabled-app' => [
				false,
				false,
				$circle,
				null
			]
		];
	}

	#[DataProvider('dataGetCircle')]
	public function testGetCircle($enabled, $throws, $circle, $expected) {
		$this->appManager->expects($this->once())
			->method('isEnabledForUser')
			->with('circles')
			->willReturn($enabled);

		$circlesService = new CirclesService($this->appManager, $this->container, $this->logger);
		$circlesManager = $this->createMock(CirclesManager::class);
		$this->container->expects($enabled ? $this->once() : $this->never())
			->method('get')
			->with(CirclesManager::class)
			->willReturn($circlesManager);
		$e = $circlesManager->expects($enabled ? $this->once() : $this->never())
			->method('getCircle')
			->with('circle');
		if ($throws) {
			$e->will($this->throwException($this->createMock(Throwable::class)));
		} else {
			$e->willReturn($circle);
		}
		$openSessions = 0;
		$circlesManager->method('startSuperSession')
			->willReturnCallback(function () use (&$openSessions): void {
				$openSessions++;
			});
		$circlesManager->method('stopSession')
			->willReturnCallback(function () use (&$openSessions): void {
				$openSessions--;
			});

		$this->assertEquals($circlesService->getCircle('circle'), $expected);
		$this->assertSame(0, $openSessions);
	}

	public static function dataGetUserTeamIds(): array {
		return [
			'teams found' => [false, ['team']],
			'lookup failed' => [true, []],
		];
	}

	#[DataProvider('dataGetUserTeamIds')]
	public function testGetUserTeamIds(bool $throws, array $expected): void {
		$this->appManager->method('isEnabledForUser')
			->with('circles')
			->willReturn(true);
		$circlesManager = $this->createMock(CirclesManager::class);
		$this->container->method('get')
			->with(CirclesManager::class)
			->willReturn($circlesManager);
		$openSessions = 0;
		$circlesManager->expects($this->once())
			->method('startSession')
			->willReturnCallback(function () use (&$openSessions): void {
				$openSessions++;
			});
		$circlesManager->method('stopSession')
			->willReturnCallback(function () use (&$openSessions): void {
				$openSessions--;
			});
		$probeCircles = $circlesManager->method('probeCircles');
		if ($throws) {
			$probeCircles->willThrowException(new \RuntimeException());
		} else {
			$circle = $this->createMock(Circle::class);
			$circle->method('getSingleId')->willReturn('team');
			$probeCircles->willReturn([$circle]);
		}

		$circlesService = new CirclesService($this->appManager, $this->container, $this->logger);
		$this->assertSame($expected, $circlesService->getUserTeamIds('user'));
		$this->assertSame(0, $openSessions);
	}

	public static function dataGetVisibleCircle(): array {
		return [
			'visible' => [false],
			'not visible or not found' => [true],
		];
	}

	#[DataProvider('dataGetVisibleCircle')]
	public function testGetVisibleCircle(bool $throws): void {
		$this->appManager->method('isEnabledForUser')
			->with('circles')
			->willReturn(true);
		$circlesManager = $this->createMock(CirclesManager::class);
		$this->container->method('get')
			->with(CirclesManager::class)
			->willReturn($circlesManager);
		$openSessions = 0;
		$circlesManager->expects($this->never())
			->method('startSuperSession');
		$circlesManager->expects($this->once())
			->method('startSession')
			->with(null)
			->willReturnCallback(function () use (&$openSessions): void {
				$openSessions++;
			});
		$circlesManager->method('stopSession')
			->willReturnCallback(function () use (&$openSessions): void {
				$openSessions--;
			});
		$circle = $this->createMock(Circle::class);
		$getCircle = $circlesManager->method('getCircle')->with('team');
		if ($throws) {
			$getCircle->willThrowException(new \RuntimeException());
		} else {
			$getCircle->willReturn($circle);
		}

		$circlesService = new CirclesService($this->appManager, $this->container, $this->logger);
		$this->assertSame($throws ? null : $circle, $circlesService->getVisibleCircle('team'));
		$this->assertSame(0, $openSessions);
	}

	public function testGetVisibleCircleCirclesDisabled(): void {
		$this->appManager->method('isEnabledForUser')
			->with('circles')
			->willReturn(false);
		$this->container->expects($this->never())
			->method('get');

		$circlesService = new CirclesService($this->appManager, $this->container, $this->logger);
		$this->assertNull($circlesService->getVisibleCircle('team'));
	}

	public static function dataCheckUserInCircle(): array {
		return [
			'member' => [true, 1, null, true],
			'not a member' => [true, 0, null, false],
			'team not found' => [true, null, CircleNotFoundException::class, false],
			'lookup failed' => [true, null, \RuntimeException::class, null],
			'app disabled' => [false, null, null, null],
		];
	}

	#[DataProvider('dataCheckUserInCircle')]
	public function testCheckUserInCircle(bool $enabled, ?int $level, ?string $exception, ?bool $expected): void {
		$this->appManager->method('isEnabledForUser')
			->with('circles')
			->willReturn($enabled);
		$circlesManager = $this->createMock(CirclesManager::class);
		$this->container->method('get')
			->with(CirclesManager::class)
			->willReturn($circlesManager);
		$openSessions = 0;
		$circlesManager->method('startSession')
			->willReturnCallback(function () use (&$openSessions): void {
				$openSessions++;
			});
		$circlesManager->method('stopSession')
			->willReturnCallback(function () use (&$openSessions): void {
				$openSessions--;
			});
		$getCircle = $circlesManager->method('getCircle')->with('team');
		if ($exception !== null) {
			$getCircle->willThrowException(new $exception());
		} else {
			$member = $this->createMock(Member::class);
			$member->method('getLevel')->willReturn($level ?? 0);
			$circle = $this->createMock(Circle::class);
			$circle->method('getInitiator')->willReturn($member);
			$getCircle->willReturn($circle);
		}

		$circlesService = new CirclesService($this->appManager, $this->container, $this->logger);
		$this->assertSame($expected, $circlesService->checkUserInCircle('team', 'user'));
		$this->assertSame(0, $openSessions);
	}

	public function testCheckUserInCircleRetriesFailedLookups(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$circlesManager = $this->createMock(CirclesManager::class);
		$this->container->method('get')->willReturn($circlesManager);
		$member = $this->createMock(Member::class);
		$member->method('getLevel')->willReturn(Member::LEVEL_MEMBER);
		$circle = $this->createMock(Circle::class);
		$circle->method('getInitiator')->willReturn($member);
		$calls = 0;
		$circlesManager->expects($this->exactly(2))
			->method('getCircle')
			->willReturnCallback(function () use (&$calls, $circle): Circle {
				if ($calls++ === 0) {
					throw new \RuntimeException('unavailable');
				}
				return $circle;
			});

		$circlesService = new CirclesService($this->appManager, $this->container, $this->logger);
		$this->assertNull($circlesService->checkUserInCircle('team', 'user'));
		$this->assertTrue($circlesService->checkUserInCircle('team', 'user'));
	}

	public function testClearMembershipCache(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$circlesManager = $this->createMock(CirclesManager::class);
		$this->container->method('get')->willReturn($circlesManager);
		$member = $this->createMock(Member::class);
		$member->method('getLevel')->willReturnOnConsecutiveCalls(Member::LEVEL_MEMBER, 0);
		$circle = $this->createMock(Circle::class);
		$circle->method('getInitiator')->willReturn($member);
		$circlesManager->expects($this->exactly(2))->method('getCircle')->willReturn($circle);

		$circlesService = new CirclesService($this->appManager, $this->container, $this->logger);
		$this->assertTrue($circlesService->checkUserInCircle('team', 'user'));
		$this->assertTrue($circlesService->checkUserInCircle('team', 'user'));
		$circlesService->clearMembershipCache();
		$this->assertFalse($circlesService->checkUserInCircle('team', 'user'));
	}

	public function testGetCircleUsers_circlesDisabled() {
		$this->appManager->expects($this->once())
			->method('isEnabledForUser')
			->with('circles')
			->willReturn(false);

		$circlesService = $this->getMockBuilder(CirclesService::class)
			->onlyMethods(['getCircle'])
			->setConstructorArgs([$this->appManager, $this->container, $this->logger])
			->getMock();

		$circlesService->expects($this->never())
			->method('getCircle');

		$this->assertEquals($circlesService->getCircleUsers('some'), []);
	}

	public function testGetCircleUsers_circleNotFound() {
		$this->appManager->expects($this->once())
			->method('isEnabledForUser')
			->with('circles')
			->willReturn(true);

		$circlesService = $this->getMockBuilder(CirclesService::class)
			->onlyMethods(['getCircle'])
			->setConstructorArgs([$this->appManager, $this->container, $this->logger])
			->getMock();

		$circlesService->expects($this->once())
			->method('getCircle')
			->with('noCircle')
			->willReturn(null);

		$this->assertEquals($circlesService->getCircleUsers('noCircle'), []);
	}

	public function testGetCircleUsers() {
		$userNames = ['user1', 'user2', 'user3'];

		$member = $this->createMock(Member::class);
		$member->expects($this->exactly(4))
			->method('getUserType')
			->willReturnOnConsecutiveCalls(Member::TYPE_USER, Member::TYPE_GROUP, Member::TYPE_USER, Member::TYPE_USER);
		$member->expects($this->exactly(3))
			->method('getUserId')
			->willReturnOnConsecutiveCalls(...$userNames);

		$members = [$member, $member, $member, $member];
		$circle = $this->createMock(Circle::class);
		$circle->expects($this->once())
			->method('getInheritedMembers')
			->willReturn($members);

		$this->appManager->expects($this->once())
			->method('isEnabledForUser')
			->with('circles')
			->willReturn(true);

		$circlesService = $this->getMockBuilder(CirclesService::class)
			->onlyMethods(['getCircle'])
			->setConstructorArgs([$this->appManager, $this->container, $this->logger])
			->getMock();

		$circlesService->expects($this->once())
			->method('getCircle')
			->with('circle')
			->willReturn($circle);

		$this->assertEqualsCanonicalizing($circlesService->getCircleUsers('circle'), $userNames);
	}
}
