<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Command;

use OCA\Forms\Command\ExportForm;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\FormFileService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\ITempManager;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

class ExportFormTest extends TestCase {
	private FormMapper&MockObject $formMapper;
	private FormFileService&MockObject $formFileService;
	private CommandTester $tester;

	protected function setUp(): void {
		parent::setUp();
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formFileService = $this->createMock(FormFileService::class);
		$this->tester = new CommandTester(new ExportForm($this->formMapper, $this->formFileService));
	}

	public function testExportPrintsTheFileUnchanged(): void {
		$form = Form::fromParams(['id' => 7, 'ownerId' => 'owner']);
		$this->formMapper->method('findById')->with(7)->willReturn($form);
		$this->formFileService->expects($this->once())->method('export')->with($form, 'owner', false, true, true)->willReturn('{"title":"<info>x</info>"}');

		$this->assertSame(0, $this->tester->execute(['form-id' => '7', '--dates-and-access' => true, '--labels' => true]));
		$this->assertSame('{"title":"<info>x</info>"}', trim($this->tester->getDisplay()));
	}

	public function testExportToFile(): void {
		$path = \OCP\Server::get(ITempManager::class)->getTemporaryFile('.form.json');
		$this->formMapper->method('findById')->willReturn(Form::fromParams(['id' => 7, 'ownerId' => 'owner']));
		$this->formFileService->method('export')->willReturn('{}');

		$this->assertSame(0, $this->tester->execute(['form-id' => '7', '--output' => $path]));
		$this->assertSame('{}', file_get_contents($path));
	}

	public function testExportRefusesARelativePath(): void {
		$this->formFileService->expects($this->never())->method('export');

		$this->assertSame(1, $this->tester->execute(['form-id' => '7', '--output' => 'a.form.json']));
		$this->assertStringContainsString('must be absolute', $this->tester->getDisplay());
	}

	public function testExportToMissingFolder(): void {
		$this->formMapper->method('findById')->willReturn(Form::fromParams(['id' => 7, 'ownerId' => 'owner']));
		$this->formFileService->method('export')->willReturn('{}');

		$this->assertSame(1, $this->tester->execute(['form-id' => '7', '--output' => '/missing/folder/a.form.json']));
	}

	public function testFormNotFound(): void {
		$this->formMapper->method('findById')->willThrowException(new DoesNotExistException(''));
		$this->formFileService->expects($this->never())->method('export');

		$this->assertSame(1, $this->tester->execute(['form-id' => '7'], ['capture_stderr_separately' => true]));
		$this->assertSame('', $this->tester->getDisplay());
		$this->assertStringContainsString('Form not found', $this->tester->getErrorOutput());
	}

	public function testInvalidFormId(): void {
		$this->formMapper->expects($this->never())->method('findById');

		$this->assertSame(1, $this->tester->execute(['form-id' => '7a']));
	}
}
