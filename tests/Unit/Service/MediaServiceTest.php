<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\Service\HeaderImageService;
use OCA\Forms\Service\MediaService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IPreview;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\Bruteforce\MaxDelayReached;
use OCP\Security\ITrustedDomainHelper;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class MediaServiceTest extends TestCase {
	private MediaService $mediaService;
	private IPreview|MockObject $preview;
	private IShareManager|MockObject $shareManager;
	private IThrottler|MockObject $throttler;
	private ITrustedDomainHelper|MockObject $trustedDomainHelper;
	private IURLGenerator|MockObject $urlGenerator;
	private string $webroot = '/nextcloud';
	private string $absoluteUrl = 'http://localhost/';

	public function setUp(): void {
		parent::setUp();

		$this->shareManager = $this->createMock(IShareManager::class);
		$this->trustedDomainHelper = $this->createMock(ITrustedDomainHelper::class);
		$this->trustedDomainHelper->method('isTrustedUrl')
			->willReturnCallback(static fn (string $url): bool => parse_url($url, PHP_URL_HOST) === 'cloud.example.com');
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->urlGenerator->method('getWebroot')->willReturnCallback(fn (): string => $this->webroot);
		$this->urlGenerator->method('getAbsoluteURL')->willReturnCallback(fn (): string => $this->absoluteUrl);
		$this->throttler = $this->createMock(IThrottler::class);
		$this->preview = $this->createMock(IPreview::class);
		$this->preview->method('isAvailable')
			->willReturnCallback(static fn (File $file): bool => in_array($file->getMimetype(), ['image/png', 'image/jpeg'], true));
		$this->preview->method('isMimeSupported')
			->willReturnCallback(static fn (string $mimeType): bool => in_array($mimeType, ['image/jpeg', 'image/png'], true));

		$this->mediaService = $this->createMediaService('192.0.2.1');
	}

	/**
	 * @param list<string> $hiddenHeaderImages the shipped header images an admin hid
	 */
	private function createMediaService(string $remoteAddress, array $hiddenHeaderImages = [], ?HeaderImageService $headerImageService = null): MediaService {
		$request = $this->createMock(IRequest::class);
		$request->method('getRemoteAddress')->willReturn($remoteAddress);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		return new MediaService($this->shareManager, $this->trustedDomainHelper, $this->urlGenerator, $this->throttler, $request, $this->preview, $headerImageService ?? $this->headerImageService($l10n, $hiddenHeaderImages));
	}

	/**
	 * @param list<string> $hidden the shipped images an admin hid
	 */
	private function headerImageService(IL10N $l10n, array $hidden): HeaderImageService {
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willThrowException(new NotFoundException());
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueArray')->willReturn($hidden);
		$appConfig->method('getAppValueBool')->willReturnArgument(1);
		return new HeaderImageService($l10n, $appData, $appConfig, $this->createMock(IDBConnection::class), $this->createMock(ICacheFactory::class));
	}

	private function mockShare(string $mimeType, ?string $password = null): void {
		$file = $this->createMock(File::class);
		$file->method('getMimetype')->willReturn($mimeType);
		$share = $this->createMock(IShare::class);
		$share->method('getNode')->willReturn($file);
		$share->method('getToken')->willReturn('Ab12Cd34');
		$share->method('getShareType')->willReturn(IShare::TYPE_LINK);
		$share->method('getPassword')->willReturn($password);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_READ);
		$this->shareManager->method('getShareByToken')->willReturn($share);
	}

	public function testDetectTypeWaitsForTheThrottleWithoutCountingAShownShare(): void {
		$this->mockShare('image/png');
		$this->throttler->expects($this->once())->method('sleepDelayOrThrowOnMax')
			->with('192.0.2.1', MediaService::THROTTLE_ACTION);
		$this->throttler->expects($this->never())->method('registerAttempt');

		$this->assertSame('image', $this->mediaService->detectType('https://cloud.example.com/nextcloud/s/Ab12Cd34'));
	}

	public static function dataDetectTypeOnTheCommandLine(): array {
		return [
			'subfolder' => ['', 'https://cloud.example.com/nextcloud/', 'https://cloud.example.com/nextcloud/s/Ab12Cd34'],
			'overwritten web root' => ['/nextcloud', 'http://localhost/', 'https://cloud.example.com/nextcloud/s/Ab12Cd34'],
			'address with index.php' => ['', 'https://cloud.example.com/index.php/', 'https://cloud.example.com/s/Ab12Cd34'],
			'outdated subfolder' => ['', 'https://cloud.example.com/old/', 'https://cloud.example.com/s/Ab12Cd34'],
			'address without a scheme' => ['', 'cloud.example.com/', 'https://cloud.example.com/s/Ab12Cd34'],
			'root' => ['', 'https://cloud.example.com/', 'https://cloud.example.com/index.php/s/Ab12Cd34'],
		];
	}

	/**
	 * @dataProvider dataDetectTypeOnTheCommandLine
	 */
	public function testDetectTypeOnTheCommandLine(string $webroot, string $absoluteUrl, string $url): void {
		$this->webroot = $webroot;
		$this->absoluteUrl = $absoluteUrl;
		$this->mockShare('image/png');

		$this->assertSame('image', $this->mediaService->detectType($url));
	}

	public static function dataDetectTypeCountsAFailedLookup(): array {
		return [
			'missing share' => [null, null],
			'password protected' => ['image/png', 'secret'],
			'no media file' => ['application/pdf', null],
		];
	}

	/**
	 * @dataProvider dataDetectTypeCountsAFailedLookup
	 */
	public function testDetectTypeCountsAFailedLookup(?string $mimeType, ?string $password): void {
		if ($mimeType === null) {
			$this->shareManager->method('getShareByToken')->willThrowException(new ShareNotFound());
		} else {
			$this->mockShare($mimeType, $password);
		}
		$this->throttler->expects($this->once())->method('sleepDelayOrThrowOnMax')
			->with('192.0.2.1', MediaService::THROTTLE_ACTION);
		$this->throttler->expects($this->once())->method('registerAttempt')
			->with(MediaService::THROTTLE_ACTION, '192.0.2.1', ['token' => 'Ab12Cd34']);

		$this->assertNull($this->mediaService->detectType('https://cloud.example.com/nextcloud/s/Ab12Cd34'));
	}

	public function testDetectTypeCountsAnAddressOnce(): void {
		$this->shareManager->method('getShareByToken')->willThrowException(new ShareNotFound());
		$this->throttler->expects($this->exactly(2))->method('registerAttempt');

		foreach (['Ab12Cd34', 'Ab12Cd34', 'Ef56Gh78'] as $token) {
			$this->assertNull($this->mediaService->detectType('https://cloud.example.com/nextcloud/s/' . $token));
		}
	}

	public function testDetectTypeStopsAtTheMaximumDelay(): void {
		$this->throttler->method('sleepDelayOrThrowOnMax')->willThrowException(new MaxDelayReached());
		$this->shareManager->expects($this->never())->method('getShareByToken');

		$this->expectException(MaxDelayReached::class);
		$this->mediaService->detectType('https://cloud.example.com/nextcloud/s/Ab12Cd34');
	}

	public static function dataDetectTypeDoesNotThrottle(): array {
		return [
			'other site' => ['192.0.2.1', 'https://example.com/s/Ab12Cd34'],
			'no share link' => ['192.0.2.1', 'https://cloud.example.com/nextcloud/apps/files/'],
			'video player' => ['192.0.2.1', 'https://vimeo.com/76979871'],
			'without a request' => ['', 'https://cloud.example.com/nextcloud/s/Ab12Cd34'],
		];
	}

	/**
	 * @dataProvider dataDetectTypeDoesNotThrottle
	 */
	public function testDetectTypeDoesNotThrottle(string $remoteAddress, string $url): void {
		$this->shareManager->method('getShareByToken')->willThrowException(new ShareNotFound());
		$this->throttler->expects($this->never())->method('sleepDelayOrThrowOnMax');
		$this->throttler->expects($this->never())->method('registerAttempt');

		$this->createMediaService($remoteAddress)->detectType($url);
	}

	public static function dataDetectTypeOfVideoPlayers(): array {
		return [
			'youtube watch' => ['https://www.youtube.com/watch?v=rauSwYA9c0Y', 'video'],
			'youtube short link' => ['https://youtu.be/rauSwYA9c0Y?t=10', 'video'],
			'youtube shorts on mobile' => ['https://m.youtube.com/shorts/rauSwYA9c0Y', 'video'],
			'youtube embed without cookies' => ['https://www.youtube-nocookie.com/embed/rauSwYA9c0Y', 'video'],
			'youtube without video id' => ['https://www.youtube.com/channel/abc', null],
			'youtube with a malformed id' => ['https://www.youtube.com/watch?v=short', null],
			'vimeo' => ['https://vimeo.com/76979871', 'video'],
			'vimeo player' => ['https://player.vimeo.com/video/76979871', 'video'],
			'vimeo without video id' => ['https://vimeo.com/channels/staffpicks', null],
			'other site' => ['https://example.com/clip.mp4', null],
			'not a web address' => ['javascript:alert(1)', null],
			'empty' => ['', null],
		];
	}

	/**
	 * @dataProvider dataDetectTypeOfVideoPlayers
	 */
	public function testDetectTypeOfVideoPlayers(string $url, ?string $expected): void {
		$this->shareManager->expects($this->never())->method('getShareByToken');

		$this->assertSame($expected, $this->mediaService->detectType($url));
	}

	public static function dataDetectTypeOfShares(): array {
		return [
			'image' => ['image/jpeg', [], 'image'],
			'image without preview' => ['image/svg+xml', [], null],
			'video' => ['video/webm', [], 'video'],
			'audio' => ['audio/mpeg', [], 'audio'],
			'document' => ['application/pdf', [], null],
			'password' => ['image/png', ['password' => 'secret'], null],
			'download hidden' => ['image/png', ['hideDownload' => true], null],
			'no read permission' => ['image/png', ['permissions' => Constants::PERMISSION_CREATE], null],
			'editable' => ['image/png', ['permissions' => Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE], 'image'],
			'shared with a user' => ['image/png', ['shareType' => IShare::TYPE_USER], null],
		];
	}

	/**
	 * @dataProvider dataDetectTypeOfShares
	 */
	public function testDetectTypeOfShares(string $mimeType, array $shareProperties, ?string $expected): void {
		$file = $this->createMock(File::class);
		$file->method('getMimetype')->willReturn($mimeType);
		$share = $this->createMock(IShare::class);
		$share->method('getNode')->willReturn($file);
		$share->method('getShareType')->willReturn($shareProperties['shareType'] ?? IShare::TYPE_LINK);
		$share->method('getPassword')->willReturn($shareProperties['password'] ?? null);
		$share->method('getHideDownload')->willReturn($shareProperties['hideDownload'] ?? false);
		$share->method('getPermissions')->willReturn($shareProperties['permissions'] ?? Constants::PERMISSION_READ);
		$this->shareManager->expects($this->once())->method('getShareByToken')->with('Ab12Cd34')->willReturn($share);

		$this->assertSame($expected, $this->mediaService->detectType('https://cloud.example.com/nextcloud/index.php/s/Ab12Cd34'));
	}

	public static function dataDetectTypeOfShareAddresses(): array {
		return [
			'pretty address' => ['https://cloud.example.com/nextcloud/s/Ab12Cd34', 'Ab12Cd34'],
			'trailing slash' => ['https://cloud.example.com/nextcloud/index.php/s/Ab12Cd34/', 'Ab12Cd34'],
			'other host' => ['https://evil.example.org/nextcloud/s/Ab12Cd34', null],
			'outside the web root' => ['https://cloud.example.com/s/Ab12Cd34', null],
			'custom token' => ['https://cloud.example.com/nextcloud/s/team-photo', 'team-photo'],
			'download address' => ['https://cloud.example.com/nextcloud/s/Ab12Cd34/download', 'Ab12Cd34'],
			'download address with file name' => ['https://cloud.example.com/nextcloud/s/Ab12Cd34/download/photo.png', 'Ab12Cd34'],
			'page below the share' => ['https://cloud.example.com/nextcloud/s/Ab12Cd34/preview/photo.png', null],
			'other page' => ['https://cloud.example.com/nextcloud/apps/files', null],
		];
	}

	/**
	 * @dataProvider dataDetectTypeOfShareAddresses
	 */
	public function testDetectTypeOfShareAddresses(string $url, ?string $token): void {
		$file = $this->createMock(File::class);
		$file->method('getMimetype')->willReturn('image/png');
		$share = $this->createMock(IShare::class);
		$share->method('getNode')->willReturn($file);
		$share->method('getShareType')->willReturn(IShare::TYPE_LINK);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_READ);
		$this->shareManager->expects($token === null ? $this->never() : $this->once())
			->method('getShareByToken')
			->with($token ?? $this->anything())
			->willReturn($share);

		$this->assertSame($token === null ? null : 'image', $this->mediaService->detectType($url));
	}

	/**
	 * @param list<array{int, int, int, int}> $pixels red, green, blue and alpha of each pixel of a row
	 */
	private function mockPreview(array $pixels): void {
		$image = imagecreatetruecolor(count($pixels), 1);
		imagealphablending($image, false);
		imagesavealpha($image, true);
		foreach ($pixels as $x => [$red, $green, $blue, $alpha]) {
			imagesetpixel($image, $x, 0, imagecolorallocatealpha($image, $red, $green, $blue, $alpha));
		}
		ob_start();
		imagepng($image);
		$preview = $this->createMock(ISimpleFile::class);
		$preview->method('getContent')->willReturn(ob_get_clean());
		$this->preview->method('getPreview')->willReturn($preview);
	}

	public function testDominantColorAveragesTheMostFrequentColours(): void {
		$this->mockShare('image/png');
		$this->mockPreview([[200, 10, 10, 0], [204, 14, 14, 0], [0, 0, 255, 0], [0, 0, 255, 127], [0, 0, 255, 127], [0, 0, 255, 127]]);

		$this->assertSame('#ca0c0c', $this->mediaService->getDominantColor('https://cloud.example.com/nextcloud/s/Ab12Cd34'));
	}

	public function testDominantColorOfAWideImageIsTakenFromItsScaledCopy(): void {
		$image = imagecreatetruecolor(400, 100);
		imagefill($image, 0, 0, imagecolorallocate($image, 0, 130, 201));
		imagefilledrectangle($image, 300, 0, 399, 99, imagecolorallocate($image, 255, 255, 255));
		ob_start();
		imagepng($image);

		$this->assertSame('#0082c9', $this->mediaService->getDominantColorOf(ob_get_clean()));
	}

	public function testDominantColorOfAWidePaletteImageLeavesOutItsTransparentPixels(): void {
		$image = imagecreate(400, 100);
		imagecolortransparent($image, imagecolorallocate($image, 255, 255, 255));
		imagefilledrectangle($image, 300, 0, 399, 99, imagecolorallocate($image, 0, 130, 201));
		ob_start();
		imagepng($image);

		$this->assertSame('#0082c9', $this->mediaService->getDominantColorOf(ob_get_clean()));
	}

	public function testDominantColorOfContentThatIsNoImageIsNull(): void {
		$this->assertNull($this->mediaService->getDominantColorOf('no image'));
	}

	public function testWithEditableHeaderImageKeepsALibraryImage(): void {
		$this->shareManager->expects($this->never())->method('getShareByToken');

		$this->assertSame(['library' => 'nextcloud-party.webp', 'alt' => null], $this->mediaService->withEditableHeaderImage(['library' => 'nextcloud-party.webp', 'alt' => null]));
	}

	public static function dataHeaderImageThumbnailUrl(): array {
		return [
			'none' => [null, 'image/png', null],
			'library' => [['library' => 'nextcloud-party.webp'], 'image/png', 'forms.headerImage.getHeaderImageThumbnail {"name":"nextcloud-party.webp"}'],
			'missing library image' => [['library' => 'gone.webp'], 'image/png', null],
			'share' => [['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34'], 'image/png', 'files_sharing.PublicPreview.getPreview {"token":"Ab12Cd34","x":256,"y":256}'],
			'share of a video' => [['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34'], 'video/mp4', null],
			'other address' => [['url' => 'https://example.org/image.png'], 'image/png', null],
		];
	}

	/**
	 * @dataProvider dataHeaderImageThumbnailUrl
	 */
	public function testGetHeaderImageThumbnailUrl(?array $headerImage, string $mimeType, ?string $expected): void {
		$this->mockShare($mimeType);
		$this->urlGenerator->method('linkToRouteAbsolute')
			->willReturnCallback(static fn (string $route, array $parameters): string => $route . ' ' . json_encode($parameters));
		$this->throttler->expects($this->never())->method('sleepDelayOrThrowOnMax');

		$this->assertSame($expected, $this->mediaService->getHeaderImageThumbnailUrl($headerImage));
	}

	public function testThumbnailUrlOfAnUploadedImageCarriesItsVersionAndIsLookedUpOnce(): void {
		$headerImageService = $this->createMock(HeaderImageService::class);
		$headerImageService->expects($this->once())->method('exists')->with('party.png')->willReturn(true);
		$headerImageService->method('getVersions')->with(true)->willReturn(['party.png' => '1a2b3c4d']);
		$this->urlGenerator->method('linkToRouteAbsolute')
			->willReturnCallback(static fn (string $route, array $parameters): string => $route . ' ' . json_encode($parameters));
		$mediaService = $this->createMediaService('192.0.2.1', [], $headerImageService);

		$expected = 'forms.headerImage.getHeaderImageThumbnail {"name":"party.png","v":"1a2b3c4d"}';
		$this->assertSame($expected, $mediaService->getHeaderImageThumbnailUrl(['library' => 'party.png']));
		$this->assertSame($expected, $mediaService->getHeaderImageThumbnailUrl(['library' => 'party.png']));
	}

	public function testDominantColorOfATransparentImageIsNull(): void {
		$this->mockShare('image/png');
		$this->mockPreview([[0, 0, 0, 127]]);

		$this->assertNull($this->mediaService->getDominantColor('https://cloud.example.com/nextcloud/s/Ab12Cd34'));
	}

	public function testDominantColorOfAPreviewThatIsNoImageIsNull(): void {
		$this->mockShare('image/png');
		$preview = $this->createMock(ISimpleFile::class);
		$preview->method('getContent')->willReturn('not an image');
		$this->preview->method('getPreview')->willReturn($preview);

		$this->assertNull($this->mediaService->getDominantColor('https://cloud.example.com/nextcloud/s/Ab12Cd34'));
	}

	public static function dataPreviewFailure(): array {
		return [
			'no preview' => [new NotFoundException()],
			'preview not writable' => [new NotPermittedException()],
			'preview generation failed' => [new \RuntimeException('Unable to write preview file')],
		];
	}

	#[DataProvider('dataPreviewFailure')]
	public function testDominantColorWithoutPreviewIsNull(\Exception $failure): void {
		$this->mockShare('image/png');
		$this->preview->method('getPreview')->willThrowException($failure);

		$this->assertNull($this->mediaService->getDominantColor('https://cloud.example.com/nextcloud/s/Ab12Cd34'));
	}

	public function testDominantColorOfAnUnreadableShareIsNull(): void {
		$this->shareManager->method('getShareByToken')->willThrowException(new NotPermittedException());
		$this->preview->expects($this->never())->method('getPreview');

		$this->assertNull($this->mediaService->getDominantColor('https://cloud.example.com/nextcloud/s/Ab12Cd34'));
	}

	public function testDominantColorOfAMissingShareIsNull(): void {
		$this->shareManager->method('getShareByToken')->willThrowException(new ShareNotFound());
		$this->preview->expects($this->never())->method('getPreview');

		$this->assertNull($this->mediaService->getDominantColor('https://cloud.example.com/nextcloud/s/Ab12Cd34'));
	}

	public function testCurrentTypeOfARemovedShareIsNullAndNotThrottled(): void {
		$this->shareManager->expects($this->once())->method('getShareByToken')->willThrowException(new ShareNotFound());
		$this->throttler->expects($this->never())->method('sleepDelayOrThrowOnMax');
		$this->throttler->expects($this->never())->method('registerAttempt');

		$this->assertSame(
			['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'alt' => 'A cat', 'type' => null],
			$this->mediaService->withCurrentType(['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'alt' => 'A cat', 'type' => 'image']),
		);
	}

	public function testCurrentTypeOfAShareThatBecamePublicIsDetectedOncePerRequest(): void {
		$file = $this->createMock(File::class);
		$file->method('getMimetype')->willReturn('image/png');
		$share = $this->createMock(IShare::class);
		$share->method('getNode')->willReturn($file);
		$share->method('getShareType')->willReturn(IShare::TYPE_LINK);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_READ);
		$this->shareManager->expects($this->once())->method('getShareByToken')->willReturn($share);
		$this->throttler->expects($this->never())->method('registerAttempt');
		$media = ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'alt' => 'A cat', 'type' => null];

		$this->assertSame([...$media, 'type' => 'image'], $this->mediaService->withCurrentType($media));
		$this->assertSame([...$media, 'type' => 'image'], $this->mediaService->withCurrentType($media));
	}

	public function testCurrentTypeOfMediaWithoutAddressIsKept(): void {
		$this->shareManager->expects($this->never())->method('getShareByToken');

		$this->assertSame(['url' => null, 'alt' => 'A cat', 'type' => null], $this->mediaService->withCurrentType(['url' => null, 'alt' => 'A cat', 'type' => null]));
	}

	public function testCurrentTypeOfAVideoPlayerAddressIsVideoWithoutLookup(): void {
		$this->shareManager->expects($this->never())->method('getShareByToken');

		$this->assertSame(
			['url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'alt' => 'A talk', 'type' => 'video'],
			$this->mediaService->withCurrentType(['url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'alt' => 'A talk', 'type' => null]),
		);
	}

	public function testDetectTypeOfMissingShare(): void {
		$this->shareManager->method('getShareByToken')->willThrowException(new ShareNotFound());

		$this->assertNull($this->mediaService->detectType('https://cloud.example.com/nextcloud/s/Ab12Cd34'));
	}

	public function testDetectTypeOfShareWithoutFile(): void {
		$share = $this->createMock(IShare::class);
		$share->method('getNode')->willThrowException(new NotFoundException());
		$this->shareManager->method('getShareByToken')->willReturn($share);

		$this->assertNull($this->mediaService->detectType('https://cloud.example.com/nextcloud/s/Ab12Cd34'));
	}

	public function testDetectTypeOfSharedFolder(): void {
		$share = $this->createMock(IShare::class);
		$share->method('getNode')->willReturn($this->createMock(Folder::class));
		$share->method('getShareType')->willReturn(IShare::TYPE_LINK);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_READ);
		$this->shareManager->method('getShareByToken')->willReturn($share);

		$this->assertNull($this->mediaService->detectType('https://cloud.example.com/nextcloud/s/Ab12Cd34'));
	}

	public function testWithDetectedType(): void {
		$this->assertSame(
			['media' => ['url' => 'https://vimeo.com/76979871', 'type' => 'video'], 'next' => 'submit'],
			$this->mediaService->withDetectedType(['media' => ['url' => 'https://vimeo.com/76979871', 'type' => 'image'], 'next' => 'submit']),
		);
		$this->assertSame(['media' => null], $this->mediaService->withDetectedType(['media' => null]));
	}

	public function testWithDetectedTypeDropsEditable(): void {
		$this->assertSame(
			['media' => ['url' => 'https://vimeo.com/76979871', 'type' => 'video']],
			$this->mediaService->withDetectedType(['media' => ['url' => 'https://vimeo.com/76979871', 'type' => 'video', 'editable' => true]]),
		);
	}

	public static function dataWithEditableShares(): array {
		return [
			'read-only' => [Constants::PERMISSION_READ, false],
			'read-only and sharable' => [Constants::PERMISSION_READ | Constants::PERMISSION_SHARE, false],
			'editable' => [Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE, true],
			'deletable' => [Constants::PERMISSION_READ | Constants::PERMISSION_DELETE, true],
		];
	}

	/**
	 * @dataProvider dataWithEditableShares
	 */
	public function testWithEditableShares(int $permissions, bool $editable): void {
		$file = $this->createMock(File::class);
		$file->method('getMimetype')->willReturn('image/png');
		$share = $this->createMock(IShare::class);
		$share->method('getNode')->willReturn($file);
		$share->method('getShareType')->willReturn(IShare::TYPE_LINK);
		$share->method('getPermissions')->willReturn($permissions);
		$this->shareManager->expects($this->once())->method('getShareByToken')->with('Ab12Cd34')->willReturn($share);
		$this->throttler->expects($this->never())->method('sleepDelayOrThrowOnMax');
		$media = ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'type' => 'image'];

		$this->assertSame(
			[
				['id' => 1, 'extraSettings' => ['media' => [...$media, 'editable' => $editable]]],
				['id' => 2, 'extraSettings' => ['media' => [...$media, 'editable' => $editable]]],
				['id' => 3, 'extraSettings' => ['media' => ['url' => 'https://vimeo.com/76979871', 'type' => 'video', 'editable' => false]]],
				['id' => 4, 'extraSettings' => []],
			],
			$this->mediaService->withEditableShares([
				['id' => 1, 'extraSettings' => ['media' => $media]],
				['id' => 2, 'extraSettings' => ['media' => $media]],
				['id' => 3, 'extraSettings' => ['media' => ['url' => 'https://vimeo.com/76979871', 'type' => 'video']]],
				['id' => 4, 'extraSettings' => []],
			]),
		);
	}

	/**
	 * @dataProvider dataWithEditableShares
	 */
	public function testWithEditableSharesMarksOptionMedia(int $permissions, bool $editable): void {
		$file = $this->createMock(File::class);
		$file->method('getMimetype')->willReturn('image/png');
		$share = $this->createMock(IShare::class);
		$share->method('getNode')->willReturn($file);
		$share->method('getShareType')->willReturn(IShare::TYPE_LINK);
		$share->method('getPermissions')->willReturn($permissions);
		$this->shareManager->expects($this->once())->method('getShareByToken')->with('Ab12Cd34')->willReturn($share);
		$this->throttler->expects($this->never())->method('sleepDelayOrThrowOnMax');
		$media = ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'type' => 'image'];

		$this->assertSame(
			[
				['id' => 1, 'extraSettings' => ['media' => [...$media, 'editable' => $editable]], 'options' => [
					['id' => 1, 'media' => [...$media, 'editable' => $editable]],
					['id' => 2, 'media' => [...$media, 'editable' => $editable]],
					['id' => 3, 'media' => null],
				]],
				['id' => 2, 'extraSettings' => [], 'options' => [
					['id' => 4, 'media' => [...$media, 'editable' => $editable]],
					['id' => 5, 'media' => ['url' => 'https://example.com/cat.png', 'type' => null, 'editable' => false]],
				]],
			],
			$this->mediaService->withEditableShares([
				['id' => 1, 'extraSettings' => ['media' => $media], 'options' => [
					['id' => 1, 'media' => $media],
					['id' => 2, 'media' => $media],
					['id' => 3, 'media' => null],
				]],
				['id' => 2, 'extraSettings' => [], 'options' => [
					['id' => 4, 'media' => $media],
					['id' => 5, 'media' => ['url' => 'https://example.com/cat.png', 'type' => null]],
				]],
			]),
		);
	}

	public function testWithEditableSharesDoesNotCountAMissingShare(): void {
		$this->shareManager->method('getShareByToken')->willThrowException(new ShareNotFound());
		$this->throttler->expects($this->never())->method('sleepDelayOrThrowOnMax');
		$this->throttler->expects($this->never())->method('registerAttempt');

		$this->assertSame(
			[['extraSettings' => ['media' => ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'editable' => false]]]],
			$this->mediaService->withEditableShares([['extraSettings' => ['media' => ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34']]]]),
		);
	}

	/**
	 * @dataProvider dataWithEditableShares
	 */
	public function testWithEditableHeaderImage(int $permissions, bool $editable): void {
		$file = $this->createMock(File::class);
		$file->method('getMimetype')->willReturn('image/png');
		$share = $this->createMock(IShare::class);
		$share->method('getNode')->willReturn($file);
		$share->method('getShareType')->willReturn(IShare::TYPE_LINK);
		$share->method('getPermissions')->willReturn($permissions);
		$this->shareManager->expects($this->once())->method('getShareByToken')->with('Ab12Cd34')->willReturn($share);
		$this->throttler->expects($this->never())->method('sleepDelayOrThrowOnMax');
		$headerImage = ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'alt' => 'Our team'];

		$this->assertSame([...$headerImage, 'editable' => $editable], $this->mediaService->withEditableHeaderImage($headerImage));
	}

	public function testWithEditableHeaderImageWithoutAnImage(): void {
		$this->shareManager->expects($this->never())->method('getShareByToken');

		$this->assertNull($this->mediaService->withEditableHeaderImage(null));
	}

	public function testWithDetectedTypeKeepsTheStoredTypeOfAnUnchangedAddress(): void {
		$this->shareManager->expects($this->never())->method('getShareByToken');
		$stored = ['media' => ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'alt' => null, 'type' => 'image']];

		$this->assertSame(
			['media' => ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'alt' => 'A picture', 'type' => 'image'], 'next' => 'submit'],
			$this->mediaService->withDetectedType(['media' => ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'alt' => 'A picture', 'type' => 'video'], 'next' => 'submit'], $stored),
		);
	}

	public function testWithDetectedTypeDetectsAnUnchangedAddressWithoutTypeAgainWithoutThrottling(): void {
		$this->mockShare('image/png');
		$this->throttler->expects($this->never())->method('sleepDelayOrThrowOnMax');
		$this->throttler->expects($this->never())->method('registerAttempt');
		$stored = ['media' => ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'alt' => null, 'type' => null]];

		$this->assertSame(
			['media' => ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'alt' => null, 'type' => 'image']],
			$this->mediaService->withDetectedType(['media' => ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'alt' => null, 'type' => null]], $stored),
		);
	}

	public function testWithDetectedTypeDetectsTheTypeOfAChangedAddress(): void {
		$stored = ['media' => ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'type' => 'image']];

		$this->assertSame(
			['media' => ['url' => 'https://vimeo.com/76979871', 'type' => 'video']],
			$this->mediaService->withDetectedType(['media' => ['url' => 'https://vimeo.com/76979871', 'type' => 'image']], $stored),
		);
	}

	public static function dataIsHeaderImageValid(): array {
		$url = 'https://cloud.example.com/nextcloud/s/Ab12Cd34';
		return [
			'none' => [null, 'image/png', true],
			'image share' => [['url' => $url], 'image/png', true],
			'image share with a description' => [['url' => $url, 'alt' => 'Our team'], 'image/png', true],
			'image share without a description' => [['url' => $url, 'alt' => null], 'image/png', true],
			'video share' => [['url' => $url], 'video/mp4', false],
			'image without previews' => [['url' => $url], 'image/svg+xml', false],
			'video player' => [['url' => 'https://vimeo.com/76979871'], 'image/png', false],
			'other site' => [['url' => 'https://example.com/photo.png'], 'image/png', false],
			'no address' => [['alt' => 'Our team'], 'image/png', false],
			'empty address' => [['url' => ''], 'image/png', false],
			'address too long' => [['url' => $url . '/download/' . str_repeat('a', 2048 - strlen($url . '/download/') + 1)], 'image/png', false],
			'longest address' => [['url' => $url . '/download/' . str_repeat('a', 2048 - strlen($url . '/download/'))], 'image/png', true],
			'description too long' => [['url' => $url, 'alt' => str_repeat('a', 1025)], 'image/png', false],
			'description not a string' => [['url' => $url, 'alt' => 1], 'image/png', false],
			'unknown key' => [['url' => $url, 'type' => 'image'], 'image/png', false],
			'list' => [[$url], 'image/png', false],
			'not an array' => [$url, 'image/png', false],
			'library image' => [['library' => 'nextcloud-party.webp'], 'image/png', true],
			'library image with a description' => [['library' => 'nextcloud-party.webp', 'alt' => 'Balloons'], 'image/png', true],
			'library image without a description' => [['library' => 'nextcloud-party.webp', 'alt' => null], 'image/png', true],
			'unknown library image' => [['library' => 'team.webp'], 'image/png', false],
			'library path' => [['library' => '../../appinfo/info.xml'], 'image/png', false],
			'library name not a string' => [['library' => 1], 'image/png', false],
			'library image with an address' => [['library' => 'nextcloud-party.webp', 'url' => $url], 'image/png', false],
			'library image with a description too long' => [['library' => 'nextcloud-party.webp', 'alt' => str_repeat('a', 1025)], 'image/png', false],
		];
	}

	/**
	 * @dataProvider dataIsHeaderImageValid
	 */
	public function testIsHeaderImageValid(mixed $headerImage, string $mimeType, bool $expected): void {
		$this->mockShare($mimeType);

		$this->assertSame($expected, $this->mediaService->isHeaderImageValid($headerImage));
	}

	public function testIsHeaderImageValidRejectsAHiddenLibraryImageUnlessTheFormKeepsIt(): void {
		$mediaService = $this->createMediaService('192.0.2.1', ['nextcloud-party.webp']);

		$this->assertFalse($mediaService->isHeaderImageValid(['library' => 'nextcloud-party.webp']));
		$this->assertFalse($mediaService->isHeaderImageValid(['library' => 'nextcloud-party.webp'], ['library' => 'nextcloud-wedding.webp']));
		$this->assertTrue($mediaService->isHeaderImageValid(['library' => 'nextcloud-party.webp', 'alt' => 'Balloons'], ['library' => 'nextcloud-party.webp']));
		$this->assertFalse($mediaService->isHeaderImageValid(['library' => 'gone.png'], ['library' => 'gone.png']));
		$this->assertTrue($mediaService->isHeaderImageValid(['library' => 'nextcloud-wedding.webp']));
	}

	public static function dataIsHeaderImageValidCountsAnUnusableShare(): array {
		return [
			'video' => ['video/mp4'],
			'image without previews' => ['image/svg+xml'],
		];
	}

	/**
	 * @dataProvider dataIsHeaderImageValidCountsAnUnusableShare
	 */
	public function testIsHeaderImageValidCountsAnUnusableShare(string $mimeType): void {
		$this->mockShare($mimeType);
		$this->throttler->expects($this->once())->method('registerAttempt')
			->with(MediaService::THROTTLE_ACTION, '192.0.2.1', ['token' => 'Ab12Cd34']);

		$this->assertFalse($this->mediaService->isHeaderImageValid(['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34']));
	}

	public function testIsHeaderImageValidDoesNotCountAnImage(): void {
		$this->mockShare('image/png');
		$this->throttler->expects($this->once())->method('sleepDelayOrThrowOnMax')
			->with('192.0.2.1', MediaService::THROTTLE_ACTION);
		$this->throttler->expects($this->never())->method('registerAttempt');

		$this->assertTrue($this->mediaService->isHeaderImageValid(['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34']));
	}

	public function testIsHeaderImageValidKeepsAnUnchangedAddress(): void {
		$this->shareManager->expects($this->never())->method('getShareByToken');
		$url = 'https://cloud.example.com/nextcloud/s/Ab12Cd34';

		$this->assertTrue($this->mediaService->isHeaderImageValid(['url' => $url, 'alt' => 'Our team'], ['url' => $url, 'alt' => null]));
	}

	public function testIsHeaderImageValidRejectsAChangedAddressOfAPasswordProtectedShare(): void {
		$file = $this->createMock(File::class);
		$file->method('getMimetype')->willReturn('image/png');
		$share = $this->createMock(IShare::class);
		$share->method('getNode')->willReturn($file);
		$share->method('getShareType')->willReturn(IShare::TYPE_LINK);
		$share->method('getPassword')->willReturn('secret');
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_READ);
		$this->shareManager->expects($this->once())->method('getShareByToken')->with('Ef56Gh78')->willReturn($share);

		$this->assertFalse($this->mediaService->isHeaderImageValid(
			['url' => 'https://cloud.example.com/nextcloud/s/Ef56Gh78'],
			['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34'],
		));
	}
}
