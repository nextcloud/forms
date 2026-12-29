<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Exception\InvalidFormFileException;
use OCA\Forms\Service\FormFileService;
use OCA\Forms\Service\TemplateService;
use OCA\Forms\Tests\Unit\UserFolderMockTrait;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Template\ITemplateManager;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class TemplateServiceTest extends TestCase {
	use UserFolderMockTrait;

	private FormFileService&MockObject $formFileService;
	private ITemplateManager&MockObject $templateManager;
	private Folder&MockObject $userFolder;
	private Folder&MockObject $folder;
	private Node $templateNode;
	private TemplateService $templateService;

	public function setUp(): void {
		parent::setUp();

		$this->formFileService = $this->createMock(FormFileService::class);
		$this->templateManager = $this->createMock(ITemplateManager::class);
		$this->templateManager->method('getTemplatePath')->willReturn('Templates/');
		$this->folder = $this->createMock(Folder::class);
		$this->templateNode = $this->folder;
		$this->userFolder = $this->createUserFolderMock();
		$this->userFolder->method('get')->with('Templates/')->willReturnCallback(fn (): Node => $this->templateNode);
		$this->userFolder->method('getRelativePath')->willReturnCallback(static fn (string $path): string => substr($path, strlen('/someUser/files')));
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('someUser')->willReturn($this->userFolder);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->templateService = new TemplateService($this->formFileService, $this->templateManager, $rootFolder, $l10n, $this->createMock(LoggerInterface::class));
	}

	private function file(int $id, string $name, string $content = '', int $mtime = 0): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getName')->willReturn($name);
		$file->method('getPath')->willReturn('/someUser/files/Templates/' . $name);
		$file->method('getSize')->willReturn(strlen($content));
		$file->method('getContent')->willReturn($content);
		$file->method('getMTime')->willReturn($mtime);
		return $file;
	}

	private static function summary(string $title): array {
		return ['title' => $title, 'color' => null, 'headerImage' => null, 'parts' => []];
	}

	public function testGetTemplates(): void {
		$this->templateManager->method('hasTemplateDirectory')->willReturn(true);
		$unreadable = $this->createMock(File::class);
		$unreadable->method('getName')->willReturn('locked.form.json');
		$unreadable->method('getSize')->willReturn(1);
		$unreadable->method('getContent')->willThrowException(new NotPermittedException());
		$folder = $this->createMock(Folder::class);
		$folder->method('getName')->willReturn('folder.form.json');
		$this->folder->method('search')->with('.form.json')->willReturn([
			$this->file(1, 'a.form.json', 'Zoo'),
			$this->file(5, 'd (2).form.json', 'Pets'),
			$this->file(2, 'b.FORM.JSON', 'invalid'),
			$this->file(3, 'c.form.json.bak', 'Backup'),
			$this->file(4, 'd.form.json', 'Pets'),
			$unreadable,
			$folder,
		]);
		$this->formFileService->method('getSummary')->willReturnCallback(static fn (string $content): array
			=> $content === 'invalid' ? throw new InvalidFormFileException() : self::summary($content));

		$this->assertSame([
			['id' => 4, 'name' => 'd'] + self::summary('Pets'),
			['id' => 5, 'name' => 'd (2)'] + self::summary('Pets'),
			['id' => 1, 'name' => 'a'] + self::summary('Zoo'),
		], $this->templateService->getTemplates('someUser'));
	}

	public function testGetTemplatesSkipsLargeFilesWithoutReadingThem(): void {
		$this->templateManager->method('hasTemplateDirectory')->willReturn(true);
		$file = $this->file(1, 'a.form.json');
		$file->expects($this->never())->method('getContent');
		$this->folder->method('search')->willReturn([$file]);
		$this->formFileService->method('checkSize')->willThrowException(new InvalidFormFileException());

		$this->assertSame([], $this->templateService->getTemplates('someUser'));
	}

	public function testGetTemplatesStopsAtTheLimit(): void {
		$this->templateManager->method('hasTemplateDirectory')->willReturn(true);
		$this->folder->method('search')->willReturn(array_map(fn (int $id): File => $this->file($id, $id . '.form.json', $id === 1 ? 'invalid' : 'Pets'), range(1, Constants::MAX_TEMPLATES + 2)));
		$this->formFileService->method('getSummary')->willReturnCallback(static fn (string $content): array
			=> $content === 'invalid' ? throw new InvalidFormFileException() : self::summary($content));

		$this->assertSame(range(2, Constants::MAX_TEMPLATES + 1), array_column($this->templateService->getTemplates('someUser'), 'id'));
	}

	public function testGetTemplatesReadsALimitedNumberOfInvalidFiles(): void {
		$this->templateManager->method('hasTemplateDirectory')->willReturn(true);
		$this->folder->method('search')->willReturn(array_map(fn (int $id): File => $this->file($id, $id . '.form.json', 'invalid'), range(1, Constants::MAX_TEMPLATE_FILES + 1)));
		$this->formFileService->expects($this->exactly(Constants::MAX_TEMPLATE_FILES))->method('getSummary')->willThrowException(new InvalidFormFileException());

		$this->assertSame([], $this->templateService->getTemplates('someUser'));
	}

	public function testGetTemplatesReadsOnlyTheMostRecentlyChanged(): void {
		$this->templateManager->method('hasTemplateDirectory')->willReturn(true);
		$oldest = $this->file(1, 'a.form.json', 'Apes', 1);
		$oldest->expects($this->never())->method('getContent');
		$this->folder->method('search')->willReturn([
			$oldest,
			$this->file(2, 'b.form.json', 'Bees', 2),
			$this->file(3, 'c.form.json', 'invalid', 3),
			$this->file(4, 'd.form.json', 'Zoo', 4),
		]);
		$this->formFileService->method('getSummary')->willReturnCallback(static fn (string $content): array
			=> $content === 'invalid' ? throw new InvalidFormFileException() : self::summary($content));

		$this->assertSame([4, 2], array_column($this->templateService->getTemplates('someUser', 2), 'id'));
	}

	public function testGetTemplatesWithoutTemplateFolder(): void {
		$this->templateManager->method('hasTemplateDirectory')->willReturn(false);
		$this->folder->expects($this->never())->method('search');

		$this->assertSame([], $this->templateService->getTemplates('someUser'));
	}

	public function testGetContent(): void {
		$this->templateManager->method('hasTemplateDirectory')->willReturn(true);
		$this->folder->method('getFirstNodeById')->with(4)->willReturn($this->file(4, 'd.form.json', 'Pets'));

		$this->assertSame('Pets', $this->templateService->getContent('someUser', 4));
	}

	public function testGetContentRefusesOtherFiles(): void {
		$this->templateManager->method('hasTemplateDirectory')->willReturn(true);
		$this->folder->method('getFirstNodeById')->willReturn($this->file(4, 'secret.txt'));

		$this->expectException(NotFoundException::class);
		$this->templateService->getContent('someUser', 4);
	}

	public function testGetContentRefusesFilesOutsideTheTemplateFolder(): void {
		$this->templateManager->method('hasTemplateDirectory')->willReturn(true);
		$this->folder->method('getFirstNodeById')->willReturn(null);

		$this->expectException(NotFoundException::class);
		$this->templateService->getContent('someUser', 4);
	}

	public function testGetContentWithoutTemplateFolder(): void {
		$this->templateManager->method('hasTemplateDirectory')->willReturn(false);
		$this->folder->expects($this->never())->method('getFirstNodeById');

		$this->expectException(NotFoundException::class);
		$this->templateService->getContent('someUser', 4);
	}

	public function testGetContentFailsIfTheTemplateFolderIsAFile(): void {
		$this->templateManager->method('hasTemplateDirectory')->willReturn(true);
		$this->templateNode = $this->file(4, 'Templates');

		$this->expectException(NotFoundException::class);
		$this->templateService->getContent('someUser', 4);
	}

	public function testSaveTemplateUsesTheNextFreeName(): void {
		$form = new Form();
		$this->templateManager->method('hasTemplateDirectory')->willReturn(true);
		$this->templateManager->expects($this->never())->method('initializeTemplateDirectory');
		$this->formFileService->expects($this->once())->method('export')->with($form, 'someUser', true, false, true)->willReturn('{}');
		$this->formFileService->method('getFileName')->willReturnCallback(static fn (Form $form, string $suffix = ''): string => 'Pets' . $suffix . '.form.json');
		$this->folder->method('nodeExists')->willReturnCallback(static fn (string $name): bool => in_array($name, ['Pets.form.json', 'Pets (2).form.json'], true));
		$this->folder->expects($this->once())->method('newFile')->with('Pets (3).form.json', '{}')->willReturn($this->file(5, 'Pets (3).form.json'));

		$this->assertSame('Templates/Pets (3).form.json', $this->templateService->saveTemplate($form, 'someUser', confirmationMail: true, labels: true));
	}

	public function testSaveTemplateCreatesTheTemplateFolder(): void {
		$this->templateManager->method('hasTemplateDirectory')->willReturn(false);
		$this->templateManager->expects($this->once())->method('initializeTemplateDirectory')->with('Templates', 'someUser', false)->willReturn('Templates');
		$this->formFileService->method('getFileName')->willReturn('Pets.form.json');
		$this->folder->method('newFile')->willReturn($this->file(5, 'Pets.form.json'));

		$this->assertSame('Templates/Pets.form.json', $this->templateService->saveTemplate(new Form(), 'someUser'));
	}

	public function testSaveTemplateFailsWithoutTemplateFolder(): void {
		$this->templateManager->method('hasTemplateDirectory')->willReturn(false);
		$this->templateManager->method('initializeTemplateDirectory')->willReturn('');
		$this->folder->expects($this->never())->method('newFile');

		$this->expectException(NotPermittedException::class);
		$this->templateService->saveTemplate(new Form(), 'someUser');
	}
}
