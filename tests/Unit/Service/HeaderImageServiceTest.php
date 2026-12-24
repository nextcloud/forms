<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\Service\HeaderImageService;
use OCP\IL10N;
use Test\TestCase;

class HeaderImageServiceTest extends TestCase {
	private HeaderImageService $headerImageService;

	public function setUp(): void {
		parent::setUp();

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->headerImageService = new HeaderImageService($l10n);
	}

	public function testEveryShippedFileIsListedOnce(): void {
		$names = array_column($this->headerImageService->getImages(), 'name');
		$files = array_map('basename', glob(__DIR__ . '/../../../img/headers/*.webp'));

		sort($names);
		$this->assertSame($files, $names);
		$this->assertGreaterThanOrEqual(20, count($names));
	}

	public function testShippedImagesCarryTitleAndDescription(): void {
		foreach ($this->headerImageService->getImages() as $image) {
			$this->assertNotSame('', $image['title'], $image['name']);
			$this->assertNotSame('', $image['alt'], $image['name']);
		}
	}

	public function testEveryShippedImageHasAPreview(): void {
		foreach ($this->headerImageService->getImages() as $image) {
			$size = getimagesize(__DIR__ . '/../../../img/headers/preview/' . $image['name']);
			$this->assertSame([800, 200], [$size[0], $size[1]], $image['name']);
		}
	}

	public function testShippedImagesStayWithinTheirSizeBudget(): void {
		$size = array_sum(array_map('filesize', glob(__DIR__ . '/../../../img/headers/{,preview/}*.webp', GLOB_BRACE)));

		$this->assertLessThanOrEqual(8 * 1024 * 1024, $size);
	}

	public function testGetImage(): void {
		$image = $this->headerImageService->getImage('nextcloud-party.webp');

		$this->assertSame('image/webp', $image['mimeType']);
		$this->assertSame(file_get_contents(__DIR__ . '/../../../img/headers/nextcloud-party.webp'), $image['content']);
		$this->assertSame(md5($image['content']), $image['etag']);
	}

	public function testGetPreview(): void {
		$image = $this->headerImageService->getImage('nextcloud-party.webp', true);

		$this->assertSame(file_get_contents(__DIR__ . '/../../../img/headers/preview/nextcloud-party.webp'), $image['content']);
	}

	public static function dataUnknownImage(): array {
		return [
			'unknown name' => ['team.webp'],
			'path' => ['../../appinfo/info.xml'],
			'empty' => [''],
		];
	}

	/**
	 * @dataProvider dataUnknownImage
	 */
	public function testUnknownImage(string $name): void {
		$this->assertFalse($this->headerImageService->exists($name));
		$this->assertNull($this->headerImageService->getImage($name));
		$this->assertNull($this->headerImageService->getImage($name, true));
	}
}
