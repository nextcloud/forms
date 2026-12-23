<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Command;

use OCA\Forms\Command\DeleteForm;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

class DeleteFormTest extends TestCase {
	private FormMapper&MockObject $formMapper;
	private FormsService&MockObject $formsService;
	private CommandTester $tester;

	protected function setUp(): void {
		parent::setUp();
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->tester = new CommandTester(new DeleteForm($this->formMapper, $this->formsService));
	}

	public function testDelete(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'owner']);
		$this->formMapper->method('findById')->with(7, true)->willReturn($form);
		$this->formsService->expects($this->once())->method('deleteForm')->with($form);

		$this->assertSame(0, $this->tester->execute(['form-id' => '7']));
	}

	public function testFormNotFound(): void {
		$this->formMapper->method('findById')->willThrowException(new DoesNotExistException(''));
		$this->formsService->expects($this->never())->method('deleteForm');

		$this->assertSame(1, $this->tester->execute(['form-id' => '7']));
	}

	#[TestWith(['1O'])]
	#[TestWith(['12,13'])]
	#[TestWith(['1.5'])]
	#[TestWith([''])]
	public function testInvalidFormId(string $formId): void {
		$this->formMapper->expects($this->never())->method('findById');
		$this->formsService->expects($this->never())->method('deleteForm');

		$this->assertSame(1, $this->tester->execute(['form-id' => $formId]));
	}
}
