<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\BackgroundJob;

use OCA\Forms\BackgroundJob\ReconcileTeamFormsJob;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\TeamFormsService;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ReconcileTeamFormsJobTest extends TestCase {
	public function testChecksEveryTeam(): void {
		$formMapper = $this->createMock(FormMapper::class);
		$formMapper->method('findOwningTeamIds')->willReturn(['team1', 'team2']);
		$checked = [];
		$teamFormsService = $this->createMock(TeamFormsService::class);
		$teamFormsService->method('reconcileTeam')->willReturnCallback(function (string $teamId) use (&$checked): void {
			$checked[] = $teamId;
			throw new \RuntimeException();
		});
		$teamFormsService->expects($this->once())->method('queueLostMoves')->willThrowException(new \RuntimeException());
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly(3))->method('error');

		$job = new ReconcileTeamFormsJob($this->createMock(ITimeFactory::class), $formMapper, $teamFormsService, $logger);
		self::invokePrivate($job, 'run', [null]);

		$this->assertSame(['team1', 'team2'], $checked);
	}
}
