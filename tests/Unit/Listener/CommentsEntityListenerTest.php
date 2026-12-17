<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Listener;

use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Listener\CommentsEntityListener;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Comments\CommentsEntityEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class CommentsEntityListenerTest extends TestCase {
	private FormMapper|MockObject $formMapper;
	private FormsService|MockObject $formsService;
	private ConfigService|MockObject $configService;
	private CommentsEntityListener $listener;

	public function setUp(): void {
		parent::setUp();
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->listener = new CommentsEntityListener($this->formMapper, $this->formsService, $this->configService);
	}

	private function getCallback(): \Closure {
		$event = new CommentsEntityEvent();
		$this->listener->handle($event);
		return $event->getEntityCollections()['forms'];
	}

	public static function dataCommentsAllowed(): array {
		return [
			'all allowed' => [true, true, true, true],
			'admin disabled comments' => [false, true, true, false],
			'form disabled comments' => [true, false, true, false],
			'no access to the form' => [true, true, false, false],
		];
	}

	/**
	 * @dataProvider dataCommentsAllowed
	 */
	public function testCommentsAllowed(bool $adminAllows, bool $formAllows, bool $hasAccess, bool $expected): void {
		$form = new Form();
		$form->setId(7);
		$form->setAllowComments($formAllows);
		$this->formMapper->method('findById')->with(7)->willReturn($form);
		$this->formsService->method('hasUserAccess')->with($form)->willReturn($hasAccess);
		$this->configService->method('getAllowComments')->willReturn($adminAllows);

		$this->assertSame($expected, ($this->getCallback())('7'));
	}

	public function testUnknownForm(): void {
		$this->configService->method('getAllowComments')->willReturn(true);
		$this->formMapper->method('findById')->willThrowException(new DoesNotExistException('missing'));

		$this->assertFalse(($this->getCallback())('7'));
	}
}
