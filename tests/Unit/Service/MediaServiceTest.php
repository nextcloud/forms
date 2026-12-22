<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\Service\MediaService;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\Bruteforce\MaxDelayReached;
use OCP\Security\ITrustedDomainHelper;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class MediaServiceTest extends TestCase {
	private MediaService $mediaService;
	private IShareManager|MockObject $shareManager;
	private IThrottler|MockObject $throttler;
	private ITrustedDomainHelper|MockObject $trustedDomainHelper;
	private IURLGenerator|MockObject $urlGenerator;

	public function setUp(): void {
		parent::setUp();

		$this->shareManager = $this->createMock(IShareManager::class);
		$this->trustedDomainHelper = $this->createMock(ITrustedDomainHelper::class);
		$this->trustedDomainHelper->method('isTrustedUrl')
			->willReturnCallback(static fn (string $url): bool => parse_url($url, PHP_URL_HOST) === 'cloud.example.com');
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->urlGenerator->method('getWebroot')->willReturn('/nextcloud');
		$this->throttler = $this->createMock(IThrottler::class);

		$this->mediaService = $this->createMediaService('192.0.2.1');
	}

	private function createMediaService(string $remoteAddress): MediaService {
		$request = $this->createMock(IRequest::class);
		$request->method('getRemoteAddress')->willReturn($remoteAddress);
		return new MediaService($this->shareManager, $this->trustedDomainHelper, $this->urlGenerator, $this->throttler, $request);
	}

	private function mockShare(string $mimeType, ?string $password = null): void {
		$file = $this->createMock(File::class);
		$file->method('getMimetype')->willReturn($mimeType);
		$share = $this->createMock(IShare::class);
		$share->method('getNode')->willReturn($file);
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

	public function testWithEditableSharesDoesNotCountAMissingShare(): void {
		$this->shareManager->method('getShareByToken')->willThrowException(new ShareNotFound());
		$this->throttler->expects($this->never())->method('sleepDelayOrThrowOnMax');
		$this->throttler->expects($this->never())->method('registerAttempt');

		$this->assertSame(
			[['extraSettings' => ['media' => ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'editable' => false]]]],
			$this->mediaService->withEditableShares([['extraSettings' => ['media' => ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34']]]]),
		);
	}

	public function testWithDetectedTypeKeepsTheStoredTypeOfAnUnchangedAddress(): void {
		$this->shareManager->expects($this->never())->method('getShareByToken');
		$stored = ['media' => ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'alt' => null, 'type' => 'image']];

		$this->assertSame(
			['media' => ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'alt' => 'A picture', 'type' => 'image'], 'next' => 'submit'],
			$this->mediaService->withDetectedType(['media' => ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'alt' => 'A picture', 'type' => 'video'], 'next' => 'submit'], $stored),
		);
	}

	public function testWithDetectedTypeDetectsTheTypeOfAChangedAddress(): void {
		$stored = ['media' => ['url' => 'https://cloud.example.com/nextcloud/s/Ab12Cd34', 'type' => 'image']];

		$this->assertSame(
			['media' => ['url' => 'https://vimeo.com/76979871', 'type' => 'video']],
			$this->mediaService->withDetectedType(['media' => ['url' => 'https://vimeo.com/76979871', 'type' => 'image']], $stored),
		);
	}
}
