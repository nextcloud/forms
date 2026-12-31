<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Listener;

use OCA\Forms\Listener\UserPreferenceListener;
use OCP\Config\BeforePreferenceSetEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class UserPreferenceListenerTest extends TestCase {
	public static function dataPreference(): array {
		return [
			'grid view on' => ['forms', 'grid_view', '1', true],
			'grid view off' => ['forms', 'grid_view', '0', true],
			'templates hidden' => ['forms', 'hide_templates', '1', true],
			'form on the dashboard' => ['forms', 'dashboard_form', '42', true],
			'no form on the dashboard' => ['forms', 'dashboard_form', '0', true],
			'invalid form on the dashboard' => ['forms', 'dashboard_form', '-1', false],
			'too large form on the dashboard' => ['forms', 'dashboard_form', '2147483648', false],
			'other value' => ['forms', 'grid_view', 'yes', false],
			'other key' => ['forms', 'theme', '1', false],
			'other app' => ['files', 'grid_view', '1', false],
		];
	}

	#[DataProvider('dataPreference')]
	public function testAcceptsOnlyValidPreferences(string $appId, string $key, string $value, bool $valid): void {
		$event = new BeforePreferenceSetEvent('user', $appId, $key, $value);

		(new UserPreferenceListener())->handle($event);

		$this->assertSame($valid, $event->isValid());
	}
}
