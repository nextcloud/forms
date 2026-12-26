<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Command;

use OCA\Forms\Command\ImportForm;
use OCA\Forms\Db\Form;
use OCA\Forms\Exception\InvalidFormFileException;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormFileService;
use OCP\ITempManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

class ImportFormTest extends TestCase {
	private FormFileService&MockObject $formFileService;
	private ConfigService&MockObject $configService;
	private CommandTester $tester;
	private string $path;

	protected function setUp(): void {
		parent::setUp();
		$this->formFileService = $this->createMock(FormFileService::class);
		$this->configService = $this->createMock(ConfigService::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('owner');
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnMap([['owner', $user]]);
		$this->path = (string)\OCP\Server::get(ITempManager::class)->getTemporaryFile('.form.json');
		file_put_contents($this->path, '{}');
		$this->tester = new CommandTester(new ImportForm($this->formFileService, $this->configService, $userManager));
	}

	public function testImport(): void {
		$this->configService->method('canCreateForms')->willReturn(true);
		$this->formFileService->expects($this->once())->method('import')->with('{}', 'owner', true, false, true)
			->willReturn(['form' => Form::fromParams(['id' => 7]), 'labels' => [], 'droppedKeys' => ['form.theme'], 'skippedLabels' => ['<b>', "<</fg=red>\e[2J\r\nCreated form 999"]]);

		$this->assertSame(0, $this->tester->execute(['file' => $this->path, '--user' => 'owner', '--confirmation-mail' => true, '--labels' => true]));
		$this->assertStringContainsString('Created form 7', $this->tester->getDisplay());
		$this->assertStringContainsString('Left out: form.theme', $this->tester->getDisplay());
		$this->assertStringContainsString('Label not added: <b>', $this->tester->getDisplay());
		$this->assertStringContainsString('Label not added: <</fg=red>[2JCreated form 999', $this->tester->getDisplay());
	}

	public function testInvalidFile(): void {
		$this->configService->method('canCreateForms')->willReturn(true);
		$this->formFileService->method('import')->willThrowException(new InvalidFormFileException('This is not a form file.'));

		$this->assertSame(1, $this->tester->execute(['file' => $this->path, '--user' => 'owner']));
		$this->assertStringContainsString('This is not a form file.', $this->tester->getDisplay());
	}

	public function testMissingFile(): void {
		$this->configService->method('canCreateForms')->willReturn(true);
		$this->formFileService->expects($this->never())->method('import');

		$this->assertSame(1, $this->tester->execute(['file' => '/missing.form.json', '--user' => 'owner']));
		$this->assertSame(1, $this->tester->execute(['file' => 'relative.form.json', '--user' => 'owner']));
		$this->assertStringContainsString('must be absolute', $this->tester->getDisplay());
	}

	public function testUserMayNotCreateForms(): void {
		$this->configService->method('canCreateForms')->willReturn(false);
		$this->formFileService->expects($this->never())->method('import');

		$this->assertSame(1, $this->tester->execute(['file' => $this->path, '--user' => 'owner']));
	}

	public function testUserNotFound(): void {
		$this->formFileService->expects($this->never())->method('import');

		$this->assertSame(1, $this->tester->execute(['file' => $this->path]));
		$this->assertSame(1, $this->tester->execute(['file' => $this->path, '--user' => 'nobody']));
	}
}
