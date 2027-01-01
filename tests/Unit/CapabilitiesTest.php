<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit;

use OCA\Forms\Capabilities;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\ConfigService;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class CapabilitiesTest extends TestCase {
	public static function dataTrash(): array {
		return [
			'trash on' => [true, 30, false],
			'trash off' => [false, 14, true],
		];
	}

	#[DataProvider('dataTrash')]
	public function testGetCapabilities(bool $enabled, int $days, bool $permanentDelete): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->with('forms')->willReturn('6.0.0');
		$configService = $this->createMock(ConfigService::class);
		$configService->method('getAllowTrash')->willReturn($enabled);
		$configService->method('getTrashRetentionDays')->willReturn($days);
		$configService->method('getAllowPermanentDelete')->willReturn($permanentDelete);

		$circlesService = $this->createMock(CirclesService::class);
		$circlesService->method('areTeamFormsAvailable')->willReturn($enabled);

		$this->assertSame([
			'forms' => [
				'version' => '6.0.0',
				'apiVersions' => ['v3'],
				'trash' => [
					'enabled' => $enabled,
					'retentionDays' => $days,
					'permanentDelete' => $permanentDelete,
				],
				'teamForms' => $enabled,
			],
		], (new Capabilities($appManager, $configService, $circlesService))->getCapabilities());
	}
}
