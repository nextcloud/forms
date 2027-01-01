<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Circles\CirclesManager;
use OCA\Circles\Db\CircleRequest;
use OCA\Circles\Events\ChangingCircleOwnerEvent;
use OCA\Circles\Exceptions\CircleNotFoundException;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\FederatedUser;
use OCA\Circles\Model\Member;
use OCA\Circles\Service\FederatedUserService;
use OCA\Forms\Service\CirclesService;
use OCP\App\IAppManager;
use OCP\Teams\ITeamFolderProvider;
use OCP\Teams\ITeamManager;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\TeamFolder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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

	private function provideCircles(CirclesManager $circlesManager, ?FederatedUserService $federatedUserService = null, ?CircleRequest $circleRequest = null): void {
		$this->container->method('get')->willReturnMap([
			[CirclesManager::class, $circlesManager],
			[FederatedUserService::class, $federatedUserService ?? $this->createMock(FederatedUserService::class)],
			[CircleRequest::class, $circleRequest ?? $this->createMock(CircleRequest::class)],
		]);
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
		$circleRequest = $this->createMock(CircleRequest::class);
		if ($enabled) {
			$this->provideCircles($this->createMock(CirclesManager::class), null, $circleRequest);
		} else {
			$this->container->expects($this->never())
				->method('get');
		}
		$e = $circleRequest->expects($enabled ? $this->once() : $this->never())
			->method('getCircle')
			->with('circle');
		if ($throws) {
			$e->will($this->throwException($this->createMock(Throwable::class)));
		} else {
			$e->willReturn($circle);
		}

		$this->assertEquals($circlesService->getCircle('circle'), $expected);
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
		$this->provideCircles($circlesManager);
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
		$this->provideCircles($circlesManager);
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
		$this->provideCircles($circlesManager);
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
			$circle->method('hasInitiator')->willReturn(true);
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
		$this->provideCircles($circlesManager);
		$member = $this->createMock(Member::class);
		$member->method('getLevel')->willReturn(Member::LEVEL_MEMBER);
		$circle = $this->createMock(Circle::class);
		$circle->method('hasInitiator')->willReturn(true);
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

	private function createServiceWithTeam(Circle|Throwable|null $team, bool $enabled = true): CirclesService {
		$this->appManager->method('isEnabledForUser')->willReturn($enabled);
		$circlesManager = $this->createMock(CirclesManager::class);
		$circleRequest = $this->createMock(CircleRequest::class);
		$this->provideCircles($circlesManager, null, $circleRequest);
		foreach ([$circlesManager, $circleRequest] as $source) {
			$getCircle = $source->method('getCircle')->with('team');
			if ($team instanceof Throwable) {
				$getCircle->willThrowException($team);
			} elseif ($team !== null) {
				$getCircle->willReturn($team);
			}
		}
		return new CirclesService($this->appManager, $this->container, $this->logger);
	}

	private function createTeam(?int $initiatorLevel = null, int $config = 0, ?Member $owner = null): Circle {
		$team = new Circle();
		$team->setSingleId('team');
		$team->setDisplayName('The team');
		$team->setConfig($config);
		$team->setOwner($owner);
		if ($initiatorLevel !== null) {
			$team->setInitiator((new Member())->setId('member')->setLevel($initiatorLevel));
		}
		return $team;
	}

	public static function dataGetUserLevel(): array {
		return [
			'owner' => [Member::LEVEL_OWNER, null, true, Member::LEVEL_OWNER],
			'moderator' => [Member::LEVEL_MODERATOR, null, true, Member::LEVEL_MODERATOR],
			'no member' => [null, null, true, 0],
			'team not found' => [null, CircleNotFoundException::class, true, 0],
			'lookup failed' => [null, \RuntimeException::class, true, null],
			'app disabled' => [null, null, false, null],
		];
	}

	#[DataProvider('dataGetUserLevel')]
	public function testGetUserLevel(?int $level, ?string $exception, bool $enabled, ?int $expected): void {
		$service = $this->createServiceWithTeam($exception === null ? $this->createTeam($level) : new $exception(), $enabled);
		$this->assertSame($expected, $service->getUserLevel('team', 'user'));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testTeamFormsNeedTheTeamsApp(bool $isEnabled): void {
		$this->appManager->method('isEnabledForUser')->with('circles')->willReturn($isEnabled);
		$service = new CirclesService($this->appManager, $this->container, $this->logger);

		$isSupported = interface_exists(ITeamOwnedResourceProvider::class) && class_exists(ChangingCircleOwnerEvent::class);
		$this->assertSame($isEnabled && $isSupported, $service->areTeamFormsAvailable());
	}

	public function testGetTeamsForForms(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$teams = [];
		foreach ([['b', 'sales', 0, Member::LEVEL_MEMBER], ['a', 'Marketing', 0, Member::LEVEL_ADMIN], ['c', 'Personal', Circle::CFG_PERSONAL, Member::LEVEL_OWNER], ['d', 'Invited', 0, Member::LEVEL_NONE]] as [$id, $name, $config, $level]) {
			$teams[] = $this->createTeam($level, $config)->setSingleId($id)->setDisplayName($name);
		}
		$circlesManager = $this->createMock(CirclesManager::class);
		$circlesManager->method('probeCircles')->willReturn($teams);
		$circlesManager->expects($this->never())->method('getCircle');
		$this->provideCircles($circlesManager);
		$service = $this->getMockBuilder(CirclesService::class)
			->setConstructorArgs([$this->appManager, $this->container, $this->logger])
			->onlyMethods(['areTeamFormsAvailable'])
			->getMock();
		$isAvailable = true;
		$service->method('areTeamFormsAvailable')->willReturnCallback(static function () use (&$isAvailable): bool {
			return $isAvailable;
		});

		$this->assertSame([['id' => 'a', 'displayName' => 'Marketing'], ['id' => 'b', 'displayName' => 'sales']], $service->getTeamsForForms('user'));
		$this->assertSame('sales', $service->getTeamName('b'));

		$isAvailable = false;
		$this->assertSame([], $service->getTeamsForForms('user'));
	}

	public function testGetHighestRankedUserId(): void {
		$members = [];
		foreach ([['group', Member::TYPE_GROUP, true, 9, 1], ['remote', Member::TYPE_USER, false, 8, 1], ['late', Member::TYPE_USER, true, 8, 5], ['early', Member::TYPE_USER, true, 8, 2], ['first', Member::TYPE_USER, true, 1, 1]] as [$id, $type, $local, $level, $joined]) {
			$member = $this->createMock(Member::class);
			$member->method('getUserId')->willReturn($id);
			$member->method('getUserType')->willReturn($type);
			$member->method('isLocal')->willReturn($local);
			$member->method('getCircleId')->willReturn('team');
			$member->method('getLevel')->willReturn($level);
			$member->method('getJoined')->willReturn($joined);
			$members[] = $member;
		}
		$team = $this->createMock(Circle::class);
		$team->method('getInheritedMembers')->willReturn($members);

		$service = $this->createServiceWithTeam($team);
		$this->assertSame('early', $service->getHighestRankedUserId('team'));
		$this->assertSame('early', $service->getFormOwnerId('team'));
	}

	public function testNobodyOwnsTheFormsOfATeamThatCannotBeLookedUp(): void {
		$this->assertNull($this->createServiceWithTeam(new \RuntimeException())->getFormOwnerId('team'));
	}

	public function testTheHighestRankHasTheLevelOfTheGroupInTheTeam(): void {
		$create = function (string $userId, string $circleId, int $level, int $type = Member::TYPE_USER): Member {
			$member = $this->createMock(Member::class);
			$member->method('getUserId')->willReturn($userId);
			$member->method('getSingleId')->willReturn($userId);
			$member->method('getUserType')->willReturn($type);
			$member->method('isLocal')->willReturn(true);
			$member->method('getCircleId')->willReturn($circleId);
			$member->method('getLevel')->willReturn($level);
			return $member;
		};
		$team = $this->createMock(Circle::class);
		$team->method('getMembers')->willReturn([$create('moderators', 'team', 4, Member::TYPE_CIRCLE), $create('guests', 'team', 1, Member::TYPE_CIRCLE)]);
		$team->method('getInheritedMembers')->willReturn([$create('ownerOfGuests', 'guests', 9), $create('ownerOfNested', 'nested', 9), $create('moderator', 'moderators', 1)]);

		$this->assertSame('moderator', $this->createServiceWithTeam($team)->getHighestRankedUserId('team'));
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testKeepTeamFolder(bool $hasFolder): void {
		if (!class_exists(TeamFolder::class)) {
			$this->markTestSkipped('Team folders are available since Nextcloud 35');
		}
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$provider = $this->createMock(ITeamFolderProvider::class);
		$provider->expects($this->once())->method('unlinkTeamFolder')->with('team')->willReturn($hasFolder ? new TeamFolder(5, 'Marketing', null) : null);
		$teamManager = $this->createMock(ITeamManager::class);
		$teamManager->method('getTeamFolderProvider')->willReturn($provider);
		$this->container->method('get')->with(ITeamManager::class)->willReturn($teamManager);
		$this->logger->expects($hasFolder ? $this->once() : $this->never())->method('error')
			->with($this->anything(), ['teamId' => 'team', 'folderId' => 5, 'mountPoint' => 'Marketing']);

		(new CirclesService($this->appManager, $this->container, $this->logger))->keepTeamFolder('team');
	}

	public function testGetUserTeamIdsRemembersTheLevels(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$circlesManager = $this->createMock(CirclesManager::class);
		$this->provideCircles($circlesManager);
		$circlesManager->expects($this->once())->method('probeCircles')->willReturn([$this->createTeam(Member::LEVEL_ADMIN)]);
		$circlesManager->expects($this->never())->method('getCircle');
		$service = new CirclesService($this->appManager, $this->container, $this->logger);

		$this->assertSame(['team'], $service->getUserTeamIds('user'));
		$this->assertSame(['team'], $service->getUserTeamIds('user'));
		$this->assertSame(Member::LEVEL_ADMIN, $service->getUserLevel('team', 'user'));
	}

	public static function dataTeamExists(): array {
		return [
			'exists' => [null, true, true],
			'destroyed' => [CircleNotFoundException::class, true, false],
			'lookup failed' => [\RuntimeException::class, true, null],
			'app disabled' => [null, false, null],
		];
	}

	#[DataProvider('dataTeamExists')]
	public function testTeamExists(?string $exception, bool $enabled, ?bool $expected): void {
		$service = $this->createServiceWithTeam($exception === null ? $this->createTeam() : new $exception(), $enabled);
		$this->assertSame($expected, $service->teamExists('team'));
		$this->assertSame($expected === true ? 'The team' : null, $expected === null ? null : $service->getTeamName('team'));
	}

	public static function dataCanOwnForms(): array {
		return [
			'regular' => [0, true],
			'visible and open' => [8 | 16, true],
			'single' => [1, false],
			'personal' => [2, false],
			'system' => [4, false],
			'without owner' => [512, false],
			'hidden' => [1024, false],
			'backend' => [2048, false],
		];
	}

	#[DataProvider('dataCanOwnForms')]
	public function testCanOwnForms(int $config, bool $expected): void {
		$this->assertSame($expected, $this->createServiceWithTeam($this->createTeam(null, $config))->canOwnForms('team'));
	}

	public static function dataGetTeamOwnerId(): array {
		return [
			'local user' => [1, true, 'jane'],
			'user of another server' => [1, false, null],
			'group' => [2, true, null],
		];
	}

	#[DataProvider('dataGetTeamOwnerId')]
	public function testGetTeamOwnerId(int $type, bool $local, ?string $expected): void {
		$owner = $this->createMock(Member::class);
		$owner->method('getUserType')->willReturn($type);
		$owner->method('isLocal')->willReturn($local);
		$owner->method('getUserId')->willReturn('jane');
		$this->assertSame($expected, $this->createServiceWithTeam($this->createTeam(null, 0, $owner))->getTeamOwnerId('team'));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testLookupsKeepTheSessionOfTheTeamsApp(bool $fails): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$user = new FederatedUser();
		$currentUser = $user;
		$isSuperSession = true;
		$federatedUserService = $this->createMock(FederatedUserService::class);
		$federatedUserService->method('getCurrentUser')->willReturnCallback(static function () use (&$currentUser): ?FederatedUser {
			return $currentUser;
		});
		$federatedUserService->method('setCurrentUser')->willReturnCallback(static function (FederatedUser $user) use (&$currentUser): void {
			$currentUser = $user;
		});
		$federatedUserService->method('canBypassCurrentUserCondition')->willReturnCallback(static function () use (&$isSuperSession): bool {
			return $isSuperSession;
		});
		$federatedUserService->method('bypassCurrentUserCondition')->willReturnCallback(static function (bool $bypass) use (&$isSuperSession): void {
			$isSuperSession = $bypass;
		});
		$circlesManager = $this->createMock(CirclesManager::class);
		$circlesManager->method('stopSession')->willReturnCallback(static function () use (&$currentUser, &$isSuperSession): void {
			$currentUser = null;
			$isSuperSession = false;
		});
		foreach (['getCircle' => $this->createTeam(Member::LEVEL_MEMBER), 'probeCircles' => []] as $method => $result) {
			$circlesManager->method($method)->willReturnCallback(static fn (): mixed => $fails ? throw new \RuntimeException() : $result);
		}
		$this->provideCircles($circlesManager, $federatedUserService);
		$service = new CirclesService($this->appManager, $this->container, $this->logger);

		foreach (['getUserLevel' => ['team', 'user'], 'checkUserInCircle' => ['team', 'user'], 'getUserTeamIds' => ['user']] as $method => $arguments) {
			$service->$method(...$arguments);
			$this->assertSame($user, $currentUser, $method);
			$this->assertTrue($isSuperSession, $method);
		}
	}

	public function testGetTeamFolderIsRememberedUntilTheCacheIsCleared(): void {
		if (!class_exists(TeamFolder::class)) {
			$this->markTestSkipped('Team folders are available since Nextcloud 35');
		}
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$old = new TeamFolder(1, 'Old', null);
		$new = new TeamFolder(1, 'New', null);
		$provider = $this->createMock(ITeamFolderProvider::class);
		$provider->method('getTeamFolder')->willReturnOnConsecutiveCalls(null, $old, $new);
		$teamManager = $this->createMock(ITeamManager::class);
		$teamManager->method('getTeamFolderProvider')->willReturn($provider);
		$this->container->method('get')->with(ITeamManager::class)->willReturn($teamManager);
		$service = new CirclesService($this->appManager, $this->container, $this->logger);

		$this->assertNull($service->getTeamFolder('team'));
		$this->assertNull($service->getTeamFolder('team'));
		$service->clearCache();
		$this->assertSame($old, $service->getTeamFolder('team'));
		$this->assertSame($old, $service->getTeamFolder('team'));
		$service->clearCache();
		$this->assertSame($new, $service->getTeamFolder('team'));
	}

	public function testIsWithoutTeamFolder(): void {
		if (!interface_exists(ITeamFolderProvider::class)) {
			$this->markTestSkipped('Team folders are available since Nextcloud 35');
		}
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$this->appManager->method('getAppInstalledVersions')->willReturnOnConsecutiveCalls(['groupfolders' => '24.0.0'], []);
		$provider = $this->createMock(ITeamFolderProvider::class);
		$provider->method('getTeamFolder')->willReturnOnConsecutiveCalls(null, $this->throwException(new \RuntimeException()));
		$teamManager = $this->createMock(ITeamManager::class);
		$teamManager->method('getTeamFolderProvider')->willReturnOnConsecutiveCalls($provider, $provider, null, null);
		$this->container->method('get')->with(ITeamManager::class)->willReturn($teamManager);
		$service = new CirclesService($this->appManager, $this->container, $this->logger);

		$this->assertTrue($service->isWithoutTeamFolder('team'));
		$this->assertFalse($service->isWithoutTeamFolder('team'));
		$this->assertFalse($service->isWithoutTeamFolder('team'));
		$this->assertTrue($service->isWithoutTeamFolder('team'));
	}

	public function testGetTeamFolderWithoutTeamManagerSupport(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$this->container->method('get')->with(ITeamManager::class)->willThrowException(new \RuntimeException());
		$service = new CirclesService($this->appManager, $this->container, $this->logger);
		$this->assertNull($service->getTeamFolder('team'));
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
