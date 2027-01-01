<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Listener;

use OCA\Forms\Listener\RenderReferenceListener;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\EventDispatcher\Event;
use OCP\Util;
use Test\TestCase;

class RenderReferenceListenerTest extends TestCase {
	private RenderReferenceListener $listener;

	public function setUp(): void {
		parent::setUp();
		$this->listener = new RenderReferenceListener();
	}

	public function testLoadsScript(): void {
		$this->listener->handle(new RenderReferenceEvent());
		$this->assertContains('forms/js/forms-reference', Util::getScripts());
	}

	public function testIgnoresOtherEvents(): void {
		$scripts = Util::getScripts();
		$this->listener->handle(new Event());
		$this->assertSame($scripts, Util::getScripts());
	}
}
