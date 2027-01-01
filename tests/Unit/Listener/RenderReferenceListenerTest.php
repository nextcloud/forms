<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Listener;

use OCA\Forms\Listener\RenderReferenceListener;
use OCA\Forms\Service\ConfigService;
use OCP\AppFramework\Services\IInitialState;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\EventDispatcher\Event;
use OCP\Util;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class RenderReferenceListenerTest extends TestCase {
	private IInitialState|MockObject $initialState;
	private RenderReferenceListener $listener;

	public function setUp(): void {
		parent::setUp();
		$this->initialState = $this->createMock(IInitialState::class);
		$configService = $this->createMock(ConfigService::class);
		$configService->method('getAllowPublicLink')->willReturn(true);
		$configService->method('getAllowPermitAll')->willReturn(false);
		$this->listener = new RenderReferenceListener($this->initialState, $configService);
	}

	public function testLoadsScript(): void {
		$state = [];
		$this->initialState->method('provideInitialState')->willReturnCallback(function (string $key, bool $value) use (&$state): void {
			$state[$key] = $value;
		});
		$this->listener->handle(new RenderReferenceEvent());
		$this->assertSame(['pickerAllowPublicLink' => true, 'pickerAllowPermitAll' => false], $state);
		$this->assertContains('forms/js/forms-reference', Util::getScripts());
	}

	public function testIgnoresOtherEvents(): void {
		$this->initialState->expects($this->never())->method('provideInitialState');
		$this->listener->handle(new Event());
	}
}
