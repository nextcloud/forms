<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Db;

use OCA\Forms\Db\Question;
use Test\TestCase;

class QuestionTest extends TestCase {
	public static function dataGetExtraSettings(): array {
		return [
			'object' => ['{"shuffleOptions":true}', ['shuffleOptions' => true]],
			'empty' => ['', []],
			'invalid JSON' => ['{', []],
			'number' => ['1', []],
			'string' => ['"text"', []],
		];
	}

	/**
	 * @dataProvider dataGetExtraSettings
	 */
	public function testGetExtraSettings(string $json, array $expected): void {
		$question = new Question();
		$question->setExtraSettingsJson($json);
		$this->assertSame($expected, $question->getExtraSettings());
	}
}
