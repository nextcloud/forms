<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Db;

use OCA\Forms\Constants;
use OCA\Forms\Db\Share;
use Test\TestCase;

class ShareTest extends TestCase {
	public function testSetPermissionsStoresList(): void {
		$share = new Share();
		$share->setPermissions([1 => Constants::PERMISSION_SUBMIT, 3 => Constants::PERMISSION_EMBED]);

		$this->assertSame('["submit","embed"]', $share->getPermissionsJson());
		$this->assertSame([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EMBED], $share->getPermissions());
	}

	public static function dataGetPermissions(): array {
		return [
			'list' => ['["submit","results"]', [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]],
			'object' => ['{"1":"submit"}', [Constants::PERMISSION_SUBMIT]],
			'empty' => ['', [Constants::PERMISSION_SUBMIT]],
			'null' => ['null', [Constants::PERMISSION_SUBMIT]],
		];
	}

	/**
	 * @dataProvider dataGetPermissions
	 */
	public function testGetPermissions(string $json, array $expected): void {
		$share = new Share();
		$share->setPermissionsJson($json);
		$this->assertSame($expected, $share->getPermissions());
	}
}
