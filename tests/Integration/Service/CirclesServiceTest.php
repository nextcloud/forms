<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Integration\Service;

use OCA\Circles\CirclesManager;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Tests\Integration\IntegrationBase;
use OCP\App\IAppManager;
use OCP\Server;

/**
 * @group DB
 */
class CirclesServiceTest extends IntegrationBase {
	private const USER = 'circles_service_user';

	protected array $users = [self::USER => 'Team owner'];

	public function testFindsATeamAfterASessionOfAnotherApp(): void {
		if (!class_exists(CirclesManager::class) || !Server::get(IAppManager::class)->isEnabledForUser('circles')) {
			$this->markTestSkipped('Circles app not available');
		}
		$circlesManager = Server::get(CirclesManager::class);
		$owner = $circlesManager->getLocalFederatedUser(self::USER);
		$circlesManager->startSession($owner);
		$teamId = $circlesManager->createCircle('Forms test team')->getSingleId();
		$circlesManager->stopSession();
		$circlesService = Server::get(CirclesService::class);
		try {
			$circlesManager->startAppSession('forms');
			$circlesService->clearCache();

			$this->assertTrue($circlesService->teamExists($teamId));
			$this->assertSame(self::USER, $circlesService->getTeamOwnerId($teamId));
			$this->assertSame([self::USER], $circlesService->getCircleUsers($teamId));
		} finally {
			$circlesManager->startSession($owner);
			$circlesManager->destroyCircle($teamId);
			$circlesManager->stopSession();
		}

		$circlesService->clearCache();
		$this->assertFalse($circlesService->teamExists($teamId));
	}
}
