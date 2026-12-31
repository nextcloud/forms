<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Controller;

use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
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
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class HeaderImageControllerTest extends TestCase {
	private HeaderImageService|MockObject $headerImageService;
	private HeaderImageController $controller;
	private HeaderImageApiController $apiController;
	private IRequest|MockObject $request;
	private AuditLogger|MockObject $auditLogger;
	private bool $isAdmin = true;

	public function setUp(): void {
		parent::setUp();

		$this->headerImageService = $this->createMock(HeaderImageService::class);
		$this->request = $this->createMock(IRequest::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->controller = new HeaderImageController('forms', $this->request, $this->headerImageService);
		$this->auditLogger = $this->createMock(AuditLogger::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('someUser');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->with('someUser')->willReturnCallback(fn (): bool => $this->isAdmin);
		$this->apiController = new HeaderImageApiController('forms', $this->request, $this->headerImageService, $l10n, $this->auditLogger, $groupManager, $userSession);
	}

	public static function dataGetHeaderImages(): array {
		return [
			'admin' => [true, true],
			'other user' => [false, false],
		];
	}

	/**
	 * @dataProvider dataGetHeaderImages
	 */
	public function testGetHeaderImages(bool $isAdmin, bool $includesHidden): void {
		$this->isAdmin = $isAdmin;
		$images = [['name' => 'nextcloud-party.webp', 'title' => 'Party', 'alt' => 'Balloons', 'shipped' => true]];
		$this->headerImageService->expects($this->once())->method('getImages')->with($includesHidden)->willReturn($images);

		$response = $this->apiController->getHeaderImages(true);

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

	public function testGetHeaderImageThumbnailIsForUsersOnly(): void {
		$this->headerImageService->method('getThumbnail')->with('nextcloud-party.webp')
			->willReturn(['content' => 'square', 'mimeType' => 'image/webp', 'etag' => 'ghi']);

		$response = $this->controller->getHeaderImageThumbnail('nextcloud-party.webp');

		$this->assertInstanceOf(DataDisplayResponse::class, $response);
		$this->assertSame('square', $response->getData());
		$method = new \ReflectionMethod($this->controller, 'getHeaderImageThumbnail');
		$this->assertNotEmpty($method->getAttributes(NoAdminRequired::class));
		$this->assertNotEmpty($method->getAttributes(UserRateLimit::class));
		$this->assertEmpty($method->getAttributes(PublicPage::class));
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

	public static function dataAdminOnly(): array {
		return [['uploadHeaderImage'], ['replaceHeaderImage'], ['updateHeaderImage'], ['getHeaderImageUsage'], ['deleteHeaderImage']];
	}

	/**
	 * @dataProvider dataAdminOnly
	 */
	public function testChangesAreForAdminsOnly(string $method): void {
		$this->assertEmpty((new \ReflectionMethod($this->apiController, $method))->getAttributes(NoAdminRequired::class));
	}

	public function testUploadHeaderImage(): void {
		$this->request->method('getUploadedFile')->with('image')
			->willReturn(['name' => 'team.png', 'tmp_name' => '/tmp/phpA1', 'error' => UPLOAD_ERR_OK]);
		$image = ['name' => 'team.png', 'title' => 'team', 'alt' => '', 'shipped' => false];
		$this->headerImageService->expects($this->once())->method('addImage')->with('team.png', '/tmp/phpA1')->willReturn($image);
		$this->auditLogger->expects($this->once())->method('log')
			->with(Operation::HeaderImageUploaded, 'Header image "%s" was added to the library', ['name' => 'team.png']);

		$response = $this->apiController->uploadHeaderImage();

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame($image, $response->getData());
	}

	public static function dataUploadHeaderImageWithoutAFile(): array {
		return [
			'none' => [null],
			'too large' => [['name' => 'team.png', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE]],
		];
	}

	/**
	 * @dataProvider dataUploadHeaderImageWithoutAFile
	 */
	public function testUploadHeaderImageWithoutAFile(?array $upload): void {
		$this->request->method('getUploadedFile')->willReturn($upload);
		$this->headerImageService->expects($this->never())->method('addImage');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->uploadHeaderImage();
	}

	public function testUploadHeaderImageThatIsRejected(): void {
		$this->request->method('getUploadedFile')->willReturn(['name' => 'team.svg', 'tmp_name' => '/tmp/phpA1', 'error' => UPLOAD_ERR_OK]);
		$this->headerImageService->method('addImage')->willThrowException(new \InvalidArgumentException('No SVG'));
		$this->auditLogger->expects($this->never())->method('log');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('No SVG');
		$this->apiController->uploadHeaderImage();
	}

	public function testReplaceHeaderImage(): void {
		$this->request->method('getUploadedFile')->with('image')
			->willReturn(['name' => 'new.png', 'tmp_name' => '/tmp/phpA1', 'error' => UPLOAD_ERR_OK]);
		$image = ['name' => 'team.png', 'title' => 'Team', 'alt' => '', 'shipped' => false];
		$this->headerImageService->expects($this->once())->method('replaceImage')->with('team.png', '/tmp/phpA1')->willReturn($image);
		$this->auditLogger->expects($this->once())->method('log')
			->with(Operation::HeaderImageReplaced, 'The file of header image "%s" was replaced', ['name' => 'team.png']);

		$response = $this->apiController->replaceHeaderImage('team.png');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($image, $response->getData());
	}

	public function testReplaceHeaderImageWithoutAFile(): void {
		$this->request->method('getUploadedFile')->willReturn(null);
		$this->headerImageService->expects($this->never())->method('replaceImage');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->replaceHeaderImage('team.png');
	}

	public function testReplaceHeaderImageThatIsRejected(): void {
		$this->request->method('getUploadedFile')->willReturn(['name' => 'new.jpg', 'tmp_name' => '/tmp/phpA1', 'error' => UPLOAD_ERR_OK]);
		$this->headerImageService->method('replaceImage')->willThrowException(new \InvalidArgumentException('Same type'));
		$this->auditLogger->expects($this->never())->method('log');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Same type');
		$this->apiController->replaceHeaderImage('team.png');
	}

	public function testReplaceAnUnknownHeaderImage(): void {
		$this->request->method('getUploadedFile')->willReturn(['name' => 'new.png', 'tmp_name' => '/tmp/phpA1', 'error' => UPLOAD_ERR_OK]);
		$this->headerImageService->method('replaceImage')->willReturn(null);
		$this->auditLogger->expects($this->never())->method('log');

		$this->expectException(OCSNotFoundException::class);
		$this->apiController->replaceHeaderImage('team.png');
	}

	public function testUpdateHeaderImage(): void {
		$image = ['name' => 'team.png', 'title' => 'Our team', 'alt' => 'Five people', 'shipped' => false];
		$this->headerImageService->expects($this->once())->method('updateImage')->with('team.png', 'Our team', 'Five people')->willReturn($image);

		$this->assertSame($image, $this->apiController->updateHeaderImage('team.png', 'Our team', 'Five people')->getData());
	}

	public function testUpdateAnUnknownHeaderImage(): void {
		$this->headerImageService->method('updateImage')->willReturn(null);

		$this->expectException(OCSNotFoundException::class);
		$this->apiController->updateHeaderImage('nextcloud-party.webp', 'Party');
	}

	public function testUpdateHeaderImageWithTooLongTexts(): void {
		$this->headerImageService->method('updateImage')->willThrowException(new \InvalidArgumentException('Too long'));

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Too long');
		$this->apiController->updateHeaderImage('team.png', str_repeat('a', 201));
	}

	public function testGetHeaderImageUsage(): void {
		$this->headerImageService->method('exists')->with('team.png')->willReturn(true);
		$this->headerImageService->method('countForms')->with('team.png')->willReturn(3);

		$this->assertSame(['forms' => 3], $this->apiController->getHeaderImageUsage('team.png')->getData());
	}

	public function testGetHeaderImageUsageOfAnUnknownImage(): void {
		$this->headerImageService->method('exists')->willReturn(false);

		$this->expectException(OCSNotFoundException::class);
		$this->apiController->getHeaderImageUsage('team.png');
	}

	public function testDeleteHeaderImage(): void {
		$this->headerImageService->expects($this->once())->method('deleteImage')->with('team.png')->willReturn(true);
		$this->headerImageService->method('countForms')->with('team.png')->willReturn(2);
		$this->auditLogger->expects($this->once())->method('log')->with(
			Operation::HeaderImageDeleted,
			'Header image "%s" was deleted from the library and removed from %s forms',
			['name' => 'team.png', 'forms' => 2],
		);

		$this->assertSame('team.png', $this->apiController->deleteHeaderImage('team.png')->getData());
	}

	public function testDeleteAShippedHeaderImage(): void {
		$this->headerImageService->method('isShipped')->willReturn(true);
		$this->headerImageService->expects($this->never())->method('deleteImage');

		$this->expectException(OCSBadRequestException::class);
		$this->apiController->deleteHeaderImage('nextcloud-party.webp');
	}

	public function testDeleteAnUnknownHeaderImage(): void {
		$this->headerImageService->method('deleteImage')->willReturn(false);
		$this->auditLogger->expects($this->never())->method('log');

		$this->expectException(OCSNotFoundException::class);
		$this->apiController->deleteHeaderImage('team.png');
	}

	public function testGetHeaderImageIsPublic(): void {
		$this->assertNotEmpty((new \ReflectionMethod($this->controller, 'getHeaderImage'))->getAttributes(PublicPage::class));
	}
}
