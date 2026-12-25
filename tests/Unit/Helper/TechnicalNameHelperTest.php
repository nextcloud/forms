<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Helper;

use OCA\Forms\Helper\TechnicalNameHelper;
use Test\TestCase;

class TechnicalNameHelperTest extends TestCase {
	public static function dataIsValid(): array {
		return [
			'letters' => ['email', true],
			'digits and underscores' => ['street_2', true],
			'longest' => [str_repeat('a', 200), true],
			'too long' => [str_repeat('a', 201), false],
			'leading digit' => ['2nd', false],
			'leading underscore' => ['_name', false],
			'upper case' => ['Email', false],
			'space' => ['first name', false],
			'hyphen' => ['first-name', false],
			'umlaut' => ['größe', false],
			'trailing newline' => ["email\n", false],
		];
	}

	/**
	 * @dataProvider dataIsValid
	 */
	public function testIsValid(string $name, bool $valid): void {
		$this->assertSame($valid, TechnicalNameHelper::isValid($name));
	}

	public static function dataFreeName(): array {
		return [
			'free' => ['email', ['name'], 'email'],
			'taken' => ['email', ['email'], 'email_2'],
			'next free' => ['email', ['email', 'email_2', 'email_3'], 'email_4'],
			'shortened' => [str_repeat('a', 200), [str_repeat('a', 200)], str_repeat('a', 198) . '_2'],
			'shortened by characters' => [str_repeat('ä', 200), [str_repeat('ä', 200)], str_repeat('ä', 198) . '_2'],
		];
	}

	/**
	 * @dataProvider dataFreeName
	 */
	public function testFreeName(string $name, array $taken, string $expected): void {
		$this->assertSame($expected, TechnicalNameHelper::freeName($name, $taken));
	}
}
