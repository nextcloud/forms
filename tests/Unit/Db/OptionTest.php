<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Db;

use OCA\Forms\Db\Option;
use Test\TestCase;

class OptionTest extends TestCase {
	public function testStoresMediaAsJson(): void {
		$option = new Option();
		$option->setMedia(['url' => 'https://cloud.example/s/abc', 'alt' => 'A cat', 'type' => 'image']);

		$this->assertSame('{"url":"https:\/\/cloud.example\/s\/abc","alt":"A cat","type":"image"}', $option->getMediaJson());
		$this->assertSame(['url' => 'https://cloud.example/s/abc', 'alt' => 'A cat', 'type' => 'image'], $option->getMedia());
	}

	public static function dataUnusableMediaJson(): array {
		return [
			'no media' => [null],
			'invalid json' => ['{"url":'],
			'not an object' => ['"https://cloud.example/s/abc"'],
			'a list' => ['["https://cloud.example/s/abc"]'],
		];
	}

	/**
	 * @dataProvider dataUnusableMediaJson
	 */
	public function testReadsUnusableMediaJsonAsNoMedia(?string $mediaJson): void {
		$option = new Option();
		$option->setMediaJson($mediaJson);

		$this->assertNull($option->getMedia());
	}
}
