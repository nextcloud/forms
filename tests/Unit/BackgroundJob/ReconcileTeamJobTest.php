<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\BackgroundJob;

use OCA\Forms\BackgroundJob\ReconcileTeamJob;
use OCA\Forms\Service\TeamFormsService;
use OCP\AppFramework\Utility\ITimeFactory;
use Test\TestCase;

class ReconcileTeamJobTest extends TestCase {
	public function testReconcilesTheTeam(): void {
		$teamFormsService = $this->createMock(TeamFormsService::class);
		$teamFormsService->expects($this->once())->method('reconcileTeam')->with('team1');

		(new ReconcileTeamJob($this->createMock(ITimeFactory::class), $teamFormsService))->run(['teamId' => 'team1']);
	}
}
