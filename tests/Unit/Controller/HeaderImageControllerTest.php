<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Controller;

use OCA\Forms\Controller\HeaderImageApiController;
use OCA\Forms\Controller\HeaderImageController;
use OCA\Forms\Service\HeaderImageService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class HeaderImageControllerTest extends TestCase {
	private HeaderImageService|MockObject $headerImageService;
	private HeaderImageController $controller;
	private HeaderImageApiController $apiController;

	public function setUp(): void {
		parent::setUp();

		$this->headerImageService = $this->createMock(HeaderImageService::class);
		$request = $this->createMock(IRequest::class);
		$this->controller = new HeaderImageController('forms', $request, $this->headerImageService);
		$this->apiController = new HeaderImageApiController('forms', $request, $this->headerImageService);
	}

	public function testGetHeaderImages(): void {
		$images = [['name' => 'nextcloud-party.webp', 'title' => 'Party', 'alt' => 'Balloons']];
		$this->headerImageService->method('getImages')->willReturn($images);

		$response = $this->apiController->getHeaderImages();

		$this->assertSame($images, $response->getData());
		$this->assertNotEmpty((new \ReflectionMethod($this->apiController, 'getHeaderImages'))->getAttributes(NoAdminRequired::class));
	}

	public function testGetHeaderImageServesTheImageWithCacheHeaders(): void {
		$this->headerImageService->method('getImage')->with('nextcloud-party.webp')
			->willReturn(['content' => 'webp', 'mimeType' => 'image/webp', 'etag' => 'abc']);

		$response = $this->controller->getHeaderImage('nextcloud-party.webp');

		$this->assertInstanceOf(DataDisplayResponse::class, $response);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('webp', $response->getData());
		$this->assertSame('image/webp', $response->getHeaders()['Content-Type']);
		$this->assertSame('public, max-age=86400, must-revalidate', $response->getHeaders()['Cache-Control']);
		$this->assertSame('abc', $response->getETag());
	}

	public function testGetHeaderImagePreview(): void {
		$this->headerImageService->method('getImage')->with('nextcloud-party.webp', true)
			->willReturn(['content' => 'small', 'mimeType' => 'image/webp', 'etag' => 'def']);

		$response = $this->controller->getHeaderImagePreview('nextcloud-party.webp');

		$this->assertInstanceOf(DataDisplayResponse::class, $response);
		$this->assertSame('small', $response->getData());
		$this->assertSame('def', $response->getETag());
	}

	public function testGetHeaderImageOfAnUnknownName(): void {
		$this->headerImageService->method('getImage')->willReturn(null);

		$response = $this->controller->getHeaderImage('team.webp');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertTrue($response->isThrottled());
	}

	public static function dataPublicMethods(): array {
		return [['getHeaderImage'], ['getHeaderImagePreview']];
	}

	/**
	 * @dataProvider dataPublicMethods
	 */
	public function testGetHeaderImageIsRateLimited(string $name): void {
		$method = new \ReflectionMethod($this->controller, $name);

		$this->assertNotEmpty($method->getAttributes(BruteForceProtection::class));
		$this->assertNotEmpty($method->getAttributes(AnonRateLimit::class));
		$this->assertNotEmpty($method->getAttributes(UserRateLimit::class));
	}

	public function testGetHeaderImageIsPublic(): void {
		$this->assertNotEmpty((new \ReflectionMethod($this->controller, 'getHeaderImage'))->getAttributes(PublicPage::class));
	}
}
