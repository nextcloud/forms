<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\Db\Form;
use OCA\Forms\Service\FormColorService;
use OCA\Forms\Service\HeaderImageService;
use OCA\Forms\Service\MediaService;
use OCP\Color;
use OCP\IAvatar;
use OCP\IAvatarManager;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class FormColorServiceTest extends TestCase {
	private IAvatar|MockObject $avatar;
	private MediaService|MockObject $mediaService;
	private HeaderImageService|MockObject $headerImageService;
	private FormColorService $formColorService;

	public function setUp(): void {
		parent::setUp();

		$this->avatar = $this->createMock(IAvatar::class);
		$avatarManager = $this->createMock(IAvatarManager::class);
		$avatarManager->method('getGuestAvatar')->willReturn($this->avatar);
		$this->mediaService = $this->createMock(MediaService::class);
		$this->headerImageService = $this->createMock(HeaderImageService::class);
		$this->formColorService = new FormColorService($avatarManager, $this->mediaService, $this->headerImageService);
	}

	public function testColorOfATitle(): void {
		$this->mediaService->expects($this->never())->method('getDominantColor');
		$this->avatar->expects($this->once())->method('avatarBackgroundColor')->with('Team survey')
			->willReturn(new Color(0, 130, 201));

		$this->assertSame('#0082c9', $this->formColorService->getColor('Team survey', null));
	}

	public function testColorOfAHeaderImage(): void {
		$this->mediaService->expects($this->once())->method('getDominantColor')
			->with('https://cloud.example.com/s/Ab12Cd34')->willReturn('#336699');
		$this->avatar->expects($this->never())->method('avatarBackgroundColor');

		$this->assertSame('#336699', $this->formColorService->getColor('Team survey', ['url' => 'https://cloud.example.com/s/Ab12Cd34', 'alt' => '']));
	}

	public function testColorOfAHeaderImageThatCannotBeReadComesFromTheTitle(): void {
		$this->mediaService->method('getDominantColor')->willReturn(null);
		$this->avatar->expects($this->once())->method('avatarBackgroundColor')->with('')
			->willReturn(new Color(182, 70, 157));

		$this->assertSame('#b6469d', $this->formColorService->getColor(null, ['url' => 'https://cloud.example.com/s/Ab12Cd34', 'alt' => '']));
	}

	public function testColorOfALibraryImage(): void {
		$this->headerImageService->expects($this->once())->method('getImage')->with('nextcloud-party.webp')
			->willReturn(['content' => 'webp', 'mimeType' => 'image/webp', 'etag' => 'abc']);
		$this->mediaService->expects($this->once())->method('getDominantColorOf')->with('webp')->willReturn('#7b2cbf');
		$this->mediaService->expects($this->never())->method('getDominantColor');
		$this->avatar->expects($this->never())->method('avatarBackgroundColor');

		$this->assertSame('#7b2cbf', $this->formColorService->getColor('Team party', ['library' => 'nextcloud-party.webp', 'alt' => null]));
	}

	public function testColorOfAMissingLibraryImageComesFromTheTitle(): void {
		$this->headerImageService->method('getImage')->willReturn(null);
		$this->mediaService->expects($this->never())->method('getDominantColorOf');
		$this->avatar->expects($this->once())->method('avatarBackgroundColor')->with('Team party')
			->willReturn(new Color(0, 130, 201));

		$this->assertSame('#0082c9', $this->formColorService->getColor('Team party', ['library' => 'team.webp']));
	}

	public function testUpdateColor(): void {
		$this->avatar->method('avatarBackgroundColor')->willReturn(new Color(221, 203, 85));
		$form = new Form();
		$form->setTitle('Team survey');

		$this->formColorService->updateColor($form);

		$this->assertSame('#ddcb55', $form->getColor());
	}
}
