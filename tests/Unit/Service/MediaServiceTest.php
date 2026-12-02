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
use OCP\IURLGenerator;
use OCP\Security\ITrustedDomainHelper;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class MediaServiceTest extends TestCase {
	private MediaService $mediaService;
	private IShareManager|MockObject $shareManager;

	public function setUp(): void {
		parent::setUp();

		$this->shareManager = $this->createMock(IShareManager::class);
		$trustedDomainHelper = $this->createMock(ITrustedDomainHelper::class);
		$trustedDomainHelper->method('isTrustedUrl')
			->willReturnCallback(static fn (string $url): bool => parse_url($url, PHP_URL_HOST) === 'cloud.example.com');
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getWebroot')->willReturn('/nextcloud');

		$this->mediaService = new MediaService($this->shareManager, $trustedDomainHelper, $urlGenerator);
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
