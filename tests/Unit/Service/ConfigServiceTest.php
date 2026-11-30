<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\Service\ConfigService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ConfigServiceTest extends TestCase {

	private ConfigService $configService;
	private IConfig|MockObject $config;
	private IAppConfig|MockObject $appConfig;
	private IGroupManager|MockObject $groupManager;
	private IUser|MockObject $currentUser;

	public function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$userSession = $this->createMock(IUserSession::class);

		$this->currentUser = $this->createMock(IUser::class);
		$this->currentUser->expects($this->any())
			->method('getUID')
			->willReturn('currentUser');
		$userSession->expects($this->any())
			->method('getUser')
			->willReturn($this->currentUser);

		$this->configService = new ConfigService(
			'forms',
			$this->config,
			$this->appConfig,
			$this->groupManager,
			$userSession
		);
	}

	public static function dataGetAppConfig() {
		return [
			'oneFullConfig' => [
				'strConfig' => [
					'allowPermitAll' => 'false',
					'allowPublicLink' => 'false',
					'allowCustomPublicShareTokens' => 'true',
					'allowShowToAll' => 'false',
					'creationAllowedGroups' => '["group1", "group2", "nonExisting"]',
					'restrictCreation' => 'true',
					'allowConfirmationEmail' => 'false',
					'confirmationEmailRateLimit' => '5',
					'allowComments' => 'false',
					'allowResultWebhook' => 'true',
					'resultWebhookAllowedHosts' => '["Hooks.Example.com", " n8n ", "", "n8n"]',
				],
				'groupDisplayNames' => [
					'group1' => 'Group No. 1',
					'group2' => 'Group No. 2'
				],
				'expected' => [
					'allowPermitAll' => false,
					'allowPublicLink' => false,
					'allowCustomPublicShareTokens' => true,
					'allowShowToAll' => false,
					'creationAllowedGroups' => [
						[
							'groupId' => 'group1',
							'displayName' => 'Group No. 1'
						],
						[
							'groupId' => 'group2',
							'displayName' => 'Group No. 2'
						]
					],
					'restrictCreation' => true,
					'allowConfirmationEmail' => false,
					'confirmationEmailRateLimit' => 5,
					'isMailConfigured' => true,
					'canCreateForms' => false,
					'allowComments' => false,
					'allowResultWebhook' => true,
					'resultWebhookAllowedHosts' => ['hooks.example.com', 'n8n'],
					'resultWebhookAllowedGroups' => [],
					'resultWebhookTimeout' => 5,
					'canConfigureResultWebhook' => true,
				]
			]
		];
	}
	/**
	 * @dataProvider dataGetAppConfig
	 *
	 * @param array $strConfig JSON Config Strings as stored in AppConfig
	 * @param array $groupDisplayNames DisplayNames for Testing
	 * @param array $expected
	 */
	public function testGetAppConfig(array $strConfig, array $groupDisplayNames, array $expected) {
		// Mock typed getters on IAppConfig
		$this->appConfig->expects($this->any())
			->method('getAppValueBool')
			->will($this->returnCallback(function ($configKey, $defaultVal) use ($strConfig) {
				if (!array_key_exists($configKey, $strConfig)) {
					return $defaultVal;
				}
				return filter_var($strConfig[$configKey], FILTER_VALIDATE_BOOLEAN);
			}));

		$this->appConfig->expects($this->any())
			->method('getAppValueArray')
			->will($this->returnCallback(function ($configKey, $defaultVal) use ($strConfig) {
				if (!array_key_exists($configKey, $strConfig)) {
					return $defaultVal;
				}
				return json_decode((string)$strConfig[$configKey], true);
			}));

		$this->config->expects($this->any())
			->method('getSystemValue')
			->with('mail_from_address', '')
			->willReturn('no-reply@example.com');

		// Mock Group formatting
		$this->groupManager->expects($this->any())
			->method('get')
			->will($this->returnCallback(function ($groupId) use ($groupDisplayNames) {
				if (!array_key_exists($groupId, $groupDisplayNames)) {
					return [];
				}
				$group = $this->createMock(IGroup::class);
				$group->expects($this->once())
					->method('getDisplayName')
					->willReturn($groupDisplayNames[$groupId]);
				return $group;
			}));

		// Return currentUser Groups
		$this->groupManager->expects($this->once())
			->method('getUserGroupIds')
			->with($this->currentUser)
			->willReturn([]);

		$this->appConfig->expects($this->any())
			->method('getAppValueBool')
			->willReturn($expected['allowConfirmationEmail']);
		$this->appConfig->expects($this->any())
			->method('getAppValueInt')
			->willReturnCallback(fn (string $configKey, int $defaultVal) => $configKey === 'confirmationEmailRateLimit' ? $expected['confirmationEmailRateLimit'] : $defaultVal);

		$this->assertEquals($expected, $this->configService->getAppConfig());
	}

	public static function dataGetAppConfig_Default() {
		return [
			'defaultValues' => [
				'expected' => [
					'allowPermitAll' => true,
					'allowPublicLink' => true,
					'allowCustomPublicShareTokens' => false,
					'allowShowToAll' => true,
					'creationAllowedGroups' => [],
					'restrictCreation' => false,
					'allowConfirmationEmail' => false,
					'confirmationEmailRateLimit' => 3,
					'isMailConfigured' => false,
					'canCreateForms' => true,
					'allowComments' => false,
					'allowResultWebhook' => false,
					'resultWebhookAllowedHosts' => [],
					'resultWebhookAllowedGroups' => [],
					'resultWebhookTimeout' => 5,
					'canConfigureResultWebhook' => false,
				]
			]
		];
	}
	/**
	 * @dataProvider dataGetAppConfig_Default
	 *
	 * @param array $expected
	 */
	public function testGetAppConfig_Default(array $expected) {
		// Default Values are set within getAppValue, thus returning this one.
		$this->appConfig->expects($this->any())
			->method('getAppValueBool')
			->will($this->returnCallback(fn ($configKey, $defaultVal) => $defaultVal));

		$this->appConfig->expects($this->any())
			->method('getAppValueArray')
			->will($this->returnCallback(fn ($configKey, $defaultVal) => $defaultVal));

		$this->config->expects($this->any())
			->method('getSystemValue')
			->with('mail_from_address', '')
			->willReturn('');

		$this->appConfig->expects($this->any())
			->method('getAppValueBool')
			->willReturn($expected['allowConfirmationEmail']);
		$this->appConfig->expects($this->any())
			->method('getAppValueInt')
			->willReturnCallback(fn (string $configKey, int $defaultVal) => $configKey === 'confirmationEmailRateLimit' ? $expected['confirmationEmailRateLimit'] : $defaultVal);

		$this->assertEquals($expected, $this->configService->getAppConfig());
	}

	public static function dataCanCreateForms() {
		return [
			'notRestriced' => [
				'config' => [
					'restrictCreation' => false,
				],
				'expected' => true
			],
			'restrictedGroupAllowed' => [
				'config' => [
					'restrictCreation' => true,
					'creationAllowedGroups' => '["usersGroup","notUsersGroup"]'
				],
				'expected' => true
			],
			'restrictedNotInGroup' => [
				'config' => [
					'restrictCreation' => true,
					'creationAllowedGroups' => '["notUsersGroup"]'
				],
				'expected' => false
			]
		];
	}

	/**
	 * @dataProvider dataCanCreateForms
	 *
	 * @param array $config AppConfig with necessary values
	 * @param bool $expected
	 */
	public function testCanCreateForms(array $config, bool $expected) {
		$this->appConfig->expects($this->any())
			->method('getAppValueBool')
			->will($this->returnCallback(fn ($configKey, $defaultVal) => $config[$configKey]));

		$this->appConfig->expects($this->any())
			->method('getAppValueArray')
			->will($this->returnCallback(fn ($configKey, $defaultVal) => isset($config[$configKey]) ? json_decode($config[$configKey], true) : $defaultVal));

		$this->groupManager->expects($this->any())
			->method('getUserGroupIds')
			->with($this->currentUser)
			->willReturn(['usersGroup']);

		$this->assertEquals($expected, $this->configService->canCreateForms());
	}

	public static function dataCanConfigureResultWebhook(): array {
		return [
			'disabled' => [['allowResultWebhook' => false], true, false],
			'enabledWithoutGroups' => [['allowResultWebhook' => true], true, true],
			'enabledInGroup' => [['allowResultWebhook' => true, 'resultWebhookAllowedGroups' => '["usersGroup"]'], true, true],
			'enabledNotInGroup' => [['allowResultWebhook' => true, 'resultWebhookAllowedGroups' => '["notUsersGroup"]'], true, false],
			'loggedOut' => [['allowResultWebhook' => true], false, false],
		];
	}

	/**
	 * @dataProvider dataCanConfigureResultWebhook
	 */
	public function testCanConfigureResultWebhook(array $config, bool $loggedIn, bool $expected): void {
		$this->appConfig->method('getAppValueBool')
			->willReturnCallback(fn ($configKey, $defaultVal) => $config[$configKey] ?? $defaultVal);
		$this->appConfig->method('getAppValueArray')
			->willReturnCallback(fn ($configKey, $defaultVal) => isset($config[$configKey]) ? json_decode($config[$configKey], true) : $defaultVal);
		$this->groupManager->method('getUserGroupIds')->willReturn(['usersGroup']);

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($loggedIn ? $this->currentUser : null);
		$configService = new ConfigService('forms', $this->config, $this->appConfig, $this->groupManager, $userSession);

		$this->assertSame($expected, $configService->canConfigureResultWebhook());
	}

	public static function dataGetResultWebhookTimeout(): array {
		return [
			'default' => [null, 5],
			'custom' => [10, 10],
			'tooLow' => [0, 1],
			'tooHigh' => [60, 15],
		];
	}

	/**
	 * @dataProvider dataGetResultWebhookTimeout
	 */
	public function testGetResultWebhookTimeout(?int $stored, int $expected): void {
		$this->appConfig->method('getAppValueInt')
			->with('resultWebhookTimeout', 5)
			->willReturnCallback(fn ($configKey, $defaultVal) => $stored ?? $defaultVal);

		$this->assertSame($expected, $this->configService->getResultWebhookTimeout());
	}
}
