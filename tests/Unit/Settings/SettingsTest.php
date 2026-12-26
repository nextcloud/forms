<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Settings;

use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\HeaderImageService;
use OCA\Forms\Settings\Settings;
use OCP\AppFramework\Services\IInitialState;
use OCP\IGroup;
use OCP\IGroupManager;
use Test\TestCase;

class SettingsTest extends TestCase {
	public function testGetFormProvidesGroupsConfigAndHeaderImageVersions(): void {
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('staff');
		$group->method('getDisplayName')->willReturn('Staff');
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('search')->with('')->willReturn([$group]);
		$configService = $this->createMock(ConfigService::class);
		$configService->method('getAppConfig')->willReturn(['allowPublicLink' => true]);
		$headerImageService = $this->createMock(HeaderImageService::class);
		$headerImageService->method('getVersions')->with(true)->willReturn(['team.png' => '1a2b3c4d']);
		$provided = [];
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideInitialState')->willReturnCallback(function (string $key, mixed $data) use (&$provided): void {
			$provided[$key] = $data;
		});
		$settings = new Settings('forms', $configService, $groupManager, $initialState, $headerImageService);

		$response = $settings->getForm();

		$this->assertSame('settings', $response->getTemplateName());
		$this->assertSame([
			'availableGroups' => [['groupId' => 'staff', 'displayName' => 'Staff']],
			'appConfig' => ['allowPublicLink' => true],
			'headerImageVersions' => ['team.png' => '1a2b3c4d'],
		], $provided);
		$this->assertSame('forms', $settings->getSection());
		$this->assertSame(50, $settings->getPriority());
	}
}
