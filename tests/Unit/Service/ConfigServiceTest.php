<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\Service\ConfigService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IAppConfig as IServerAppConfig;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ConfigServiceTest extends TestCase {

	private ConfigService $configService;
	private IConfig|MockObject $config;
	private IAppConfig|MockObject $appConfig;
	private IServerAppConfig|MockObject $serverAppConfig;
	private IGroupManager|MockObject $groupManager;
	private IUser|MockObject $currentUser;

	public function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->serverAppConfig = $this->createMock(IServerAppConfig::class);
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
			$this->serverAppConfig,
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
					'hiddenHeaderImages' => '["nextcloud-party.webp"]',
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
					'allowTrash' => true,
					'trashRetentionDays' => 30,
					'allowPermanentDelete' => true,
					'hiddenHeaderImages' => ['nextcloud-party.webp'],
					'allowShippedHeaderImages' => true,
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
					'allowTrash' => true,
					'trashRetentionDays' => 30,
					'allowPermanentDelete' => true,
					'hiddenHeaderImages' => [],
					'allowShippedHeaderImages' => true,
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

	public static function dataTrashRetentionDays(): array {
		return [
			'stored' => [14, 14],
			'minimum' => [1, 1],
			'maximum' => [3650, 3650],
			'zero or not a number' => [0, 30],
			'negative' => [-5, 30],
			'above maximum' => [100000, 3650],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataTrashRetentionDays')]
	public function testGetTrashRetentionDays(int $stored, int $expected): void {
		$this->appConfig->method('getAppValueInt')
			->with('trashRetentionDays', 30)
			->willReturn($stored);

		$this->assertSame($expected, $this->configService->getTrashRetentionDays());
	}

	public static function dataGetAllowPermanentDelete(): array {
		return [
			'trash off, setting off' => [false, false, true],
			'trash off, setting on' => [false, true, true],
			'trash on, setting off' => [true, false, false],
			'trash on, setting on' => [true, true, true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataGetAllowPermanentDelete')]
	public function testGetAllowPermanentDelete(bool $trash, bool $setting, bool $expected): void {
		$this->appConfig->method('getAppValueBool')
			->willReturnMap([
				['allowTrash', true, $trash],
				['allowPermanentDelete', true, $setting],
			]);

		$this->assertSame($expected, $this->configService->getAllowPermanentDelete());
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

	public function testCanCreateFormsForGivenUser(): void {
		$this->appConfig->method('getAppValueBool')
			->willReturnCallback(fn ($configKey, $defaultVal) => $configKey === 'restrictCreation' ? true : $defaultVal);
		$this->appConfig->method('getAppValueArray')
			->willReturnCallback(fn ($configKey, $defaultVal) => $configKey === 'creationAllowedGroups' ? ['allowedGroup'] : $defaultVal);

		$otherUser = $this->createMock(IUser::class);
		$this->groupManager->method('getUserGroupIds')
			->willReturnCallback(fn (IUser $user) => $user === $otherUser ? ['allowedGroup'] : ['usersGroup']);

		$this->assertFalse($this->configService->canCreateForms());
		$this->assertTrue($this->configService->canCreateForms($otherUser));
		$this->assertFalse($this->configService->canCreateForms($this->currentUser));
	}

	public static function dataGetHideDisabledUserShares(): array {
		return [
			'hidden (default)' => ['yes', true],
			'not hidden' => ['no', false],
		];
	}

	#[DataProvider('dataGetHideDisabledUserShares')]
	public function testGetHideDisabledUserShares(string $value, bool $expected): void {
		$this->serverAppConfig->method('getValueString')
			->with('files_sharing', 'hide_disabled_user_shares', 'yes')
			->willReturn($value);

		$this->assertSame($expected, $this->configService->getHideDisabledUserShares());
	}
}
