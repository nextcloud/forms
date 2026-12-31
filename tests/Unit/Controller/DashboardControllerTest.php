<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Controller;

use OCA\Forms\Controller\DashboardController;
use OCP\AppFramework\Http;
use OCP\IRequest;
use Test\TestCase;

class DashboardControllerTest extends TestCase {
	private DashboardController $controller;

	public function setUp(): void {
		parent::setUp();

		$this->controller = new DashboardController('forms', $this->createMock(IRequest::class));
	}

	public static function dataColor(): array {
		return [
			'six digits' => ['aA0000'],
			'three digits' => ['07c'],
		];
	}

	/**
	 * @dataProvider dataColor
	 */
	public function testGetIconInAColor(string $color): void {
		$response = $this->controller->getIcon($color);

		$this->assertSame('image/svg+xml', $response->getHeaders()['Content-Type']);
		$svg = simplexml_load_string($response->render());
		$this->assertSame('#' . $color, (string)$svg->rect['fill']);
		$this->assertSame('#' . $color, (string)$svg->svg['fill']);
	}

	public static function dataNoColor(): array {
		return [
			'name' => ['red'],
			'four digits' => ['ffff'],
			'line break' => ["aa0000\n"],
			'markup' => ['"/><script>'],
		];
	}

	/**
	 * @dataProvider dataNoColor
	 */
	public function testGetIconForNoColor(string $color): void {
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->getIcon($color)->getStatus());
	}
}
