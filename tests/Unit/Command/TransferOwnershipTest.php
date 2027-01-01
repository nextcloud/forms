<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Command;

use OCA\Forms\Command\TransferOwnership;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

class TransferOwnershipTest extends TestCase {
	private FormMapper&MockObject $formMapper;
	private FormsService&MockObject $formsService;
	private IUserManager&MockObject $userManager;
	private CommandTester $tester;

	protected function setUp(): void {
		parent::setUp();
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->tester = new CommandTester(new TransferOwnership($this->formMapper, $this->formsService, $this->userManager));
	}

	public function testTransfer(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'oldOwner']);
		$newOwner = $this->createMock(IUser::class);
		$newOwner->method('getUID')->willReturn('newOwner');
		$this->formMapper->method('findById')->with(7, true)->willReturn($form);
		$this->userManager->method('get')->with('newOwner')->willReturn($newOwner);
		$this->formsService->expects($this->once())->method('transferOwnership')->with($form, $newOwner);

		$this->assertSame(0, $this->tester->execute(['form-id' => '7', 'new-owner' => 'newOwner']));
	}

	public function testFormOfATeam(): void {
		$this->formMapper->method('findById')->willReturn(Form::fromParams(['id' => 7, 'ownerId' => 'teamOwner', 'teamId' => 'team1']));
		$this->userManager->method('get')->willReturn($this->createMock(IUser::class));
		$this->formsService->expects($this->never())->method('transferOwnership');

		$this->assertSame(1, $this->tester->execute(['form-id' => '7', 'new-owner' => 'newOwner']));
		$this->assertStringContainsString('belongs to a team', $this->tester->getDisplay());
	}

	public function testFormNotFound(): void {
		$this->formMapper->method('findById')->willThrowException(new DoesNotExistException(''));
		$this->formsService->expects($this->never())->method('transferOwnership');

		$this->assertSame(1, $this->tester->execute(['form-id' => '7', 'new-owner' => 'newOwner']));
	}

	public function testNewOwnerNotFound(): void {
		$this->formMapper->method('findById')->willReturn(Form::fromParams(['id' => 7, 'ownerId' => 'oldOwner']));
		$this->userManager->method('get')->willReturn(null);
		$this->formsService->expects($this->never())->method('transferOwnership');

		$this->assertSame(1, $this->tester->execute(['form-id' => '7', 'new-owner' => 'newOwner']));
	}

	#[TestWith(['1O'])]
	#[TestWith(['12,13'])]
	#[TestWith(['1.5'])]
	#[TestWith([''])]
	public function testInvalidFormId(string $formId): void {
		$this->formMapper->expects($this->never())->method('findById');
		$this->formsService->expects($this->never())->method('transferOwnership');

		$this->assertSame(1, $this->tester->execute(['form-id' => $formId, 'new-owner' => 'newOwner']));
	}
}
