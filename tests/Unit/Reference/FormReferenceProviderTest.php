<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Reference;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Reference\FormReferenceProvider;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\HeaderImageService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class FormReferenceProviderTest extends TestCase {
	private const HASH = 'jiDFD9s7ZYfyDaR4';
	private const LINK = 'https://cloud.example/index.php/apps/forms/' . self::HASH;

	private FormMapper|MockObject $formMapper;
	private ShareMapper|MockObject $shareMapper;
	private SubmissionMapper|MockObject $submissionMapper;
	private FormsService|MockObject $formsService;
	private HeaderImageService|MockObject $headerImageService;
	private IUserManager|MockObject $userManager;
	private Form $form;

	public function setUp(): void {
		parent::setUp();
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->submissionMapper = $this->createMock(SubmissionMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->headerImageService = $this->createMock(HeaderImageService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->userManager->method('getDisplayName')->with('alice')->willReturn('Alice');

		$this->form = new Form();
		$this->form->setId(7);
		$this->form->setHash(self::HASH);
		$this->form->setTitle('Team offsite');
		$this->form->setDescription('**Where** do we go?');
		$this->form->setOwnerId('alice');
		$this->form->setExpires(2000000000);
		$this->form->setShowExpiration(true);
		$this->form->setHeaderImage(['library' => 'sea.webp', 'alt' => 'Sea']);
		$this->form->setColor('#336699');
	}

	private function createProvider(?string $userId = 'bob', string $language = 'en'): FormReferenceProvider {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getAbsoluteURL')->willReturnCallback(fn (string $path): string => 'https://cloud.example' . $path);
		$urlGenerator->method('imagePath')->willReturn('/apps/forms/img/forms-dark.svg');
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(
			fn (string $route, array $parameters): string => 'https://cloud.example/index.php/apps/forms/' . $parameters['hash']
				. ($route === 'forms.page.resultsViews' ? '/results/' : '/') . $parameters['view'],
		);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$l10n->method('getLanguageCode')->willReturn($language);

		return new FormReferenceProvider(
			$this->formMapper,
			$this->shareMapper,
			$this->submissionMapper,
			$this->formsService,
			$this->headerImageService,
			$urlGenerator,
			$this->userManager,
			$l10n,
			$userId,
		);
	}

	/**
	 * @param list<string> $permissions
	 */
	private function allowAccess(array $permissions, bool $canSubmit = true, bool $canSeeQuestions = true): void {
		$this->formMapper->method('findByHash')->with(self::HASH)->willReturn($this->form);
		$this->formsService->method('checkUserAccess')->willReturn(true);
		$this->formsService->method('getPermissions')->willReturn($permissions);
		$this->formsService->method('canSubmit')->willReturn($canSubmit);
		$this->formsService->method('canSeeQuestions')->with($this->form, $permissions)->willReturn($canSeeQuestions);
	}

	private function getCard(string $link = self::LINK): array {
		$reference = $this->createProvider()->resolveReference($link);
		$this->assertNotNull($reference);
		$this->assertSame('forms_form', $reference->getRichObjectType());
		return $reference->getRichObject();
	}

	public static function dataMatchReference(): array {
		$pretty = 'https://cloud.example/apps/forms/' . self::HASH;
		return [
			'internal link' => [self::LINK, true],
			'without index.php' => [$pretty, true],
			'trailing slash' => [$pretty . '/', true],
			'submit' => [self::LINK . '/submit', true],
			'own response' => [self::LINK . '/submit/12', true],
			'edit' => [self::LINK . '/edit', true],
			'results' => [self::LINK . '/results', true],
			'summary' => [self::LINK . '/results/summary', true],
			'responses' => [self::LINK . '/results/responses', true],
			'query' => [self::LINK . '/submit?name=Bob', true],
			'other view' => [self::LINK . '/settings', false],
			'other results view' => [self::LINK . '/results/export', false],
			'app' => ['https://cloud.example/apps/forms/', false],
			'archive' => ['https://cloud.example/apps/forms/archived', false],
			'short hash' => ['https://cloud.example/apps/forms/abc', false],
			'other instance' => ['https://other.example/apps/forms/' . self::HASH, false],
			'other host with this one as prefix' => ['https://cloud.example.evil/apps/forms/' . self::HASH, false],
			'inside a text' => ['See ' . self::LINK, false],
			'line break at the end' => [self::LINK . "\n", false],
			'public link' => ['https://cloud.example/apps/forms/s/K8o7BG9KCSfPFMopbjxGWxBF', false],
			'embedded link' => ['https://cloud.example/apps/forms/embed/K8o7BG9KCSfPFMopbjxGWxBF', false],
		];
	}

	#[DataProvider('dataMatchReference')]
	public function testMatchReference(string $link, bool $expected): void {
		$this->assertSame($expected, $this->createProvider()->matchReference($link));
	}

	public function testNoPreviewForMissingOrTrashedForm(): void {
		$this->formMapper->method('findByHash')->willThrowException(new DoesNotExistException(''));
		$this->assertNull($this->createProvider()->resolveReference(self::LINK));
	}

	public static function dataNoAccess(): array {
		return [[false], [null]];
	}

	#[DataProvider('dataNoAccess')]
	public function testNoPreviewWithoutAccess(?bool $access): void {
		$this->formMapper->method('findByHash')->willReturn($this->form);
		$this->formsService->method('checkUserAccess')->willReturn($access);
		$this->assertNull($this->createProvider()->resolveReference(self::LINK));
	}

	public function testNoPreviewForGuests(): void {
		$this->formMapper->expects($this->never())->method('findByHash');
		$this->assertNull($this->createProvider(null)->resolveReference(self::LINK));
	}

	public function testRespondent(): void {
		$this->allowAccess([Constants::PERMISSION_SUBMIT]);
		$this->headerImageService->method('getVersions')->with(true)->willReturn(['sea.webp' => 'v1']);

		$this->assertSame([
			'title' => 'Team offsite',
			'link' => self::LINK,
			'color' => '#336699',
			'opens' => 0,
			'expires' => 2000000000,
			'isClosed' => false,
			'description' => '**Where** do we go?',
			'headerImage' => ['library' => 'sea.webp', 'alt' => 'Sea'],
			'headerImageVersion' => 'v1',
			'isArchived' => false,
			'owner' => ['id' => 'alice', 'displayName' => 'Alice'],
			'isLimitReached' => false,
			'hasResponded' => false,
			'responseCount' => null,
			'view' => '',
			'links' => ['submit' => self::LINK, 'response' => null, 'edit' => null, 'results' => null],
		], $this->getCard());
	}

	public function testFormWithoutHeaderImage(): void {
		$this->form->setHeaderImage(null);
		$this->allowAccess([Constants::PERMISSION_SUBMIT]);
		$card = $this->getCard();
		$this->assertNull($card['headerImage']);
		$this->assertNull($card['headerImageVersion']);
	}

	public function testHiddenClosingDate(): void {
		$this->form->setShowExpiration(false);
		$this->allowAccess([Constants::PERMISSION_SUBMIT]);
		$this->assertSame(0, $this->getCard()['expires']);
	}

	public function testHiddenClosingDateIsShownToManagers(): void {
		$this->form->setShowExpiration(false);
		$this->allowAccess([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]);
		$this->assertSame(2000000000, $this->getCard()['expires']);
	}

	public function testRespondentSeesNoContentBeforeOpening(): void {
		$this->form->setOpens(1900000000);
		$this->allowAccess([Constants::PERMISSION_SUBMIT], canSeeQuestions: false);
		$card = $this->getCard();
		$this->assertSame(1900000000, $card['opens']);
		$this->assertSame('', $card['description']);
		$this->assertNull($card['headerImage']);
	}

	public function testResponded(): void {
		$this->allowAccess([Constants::PERMISSION_SUBMIT], canSubmit: false);
		$this->formsService->expects($this->once())->method('canSubmit')->with($this->form, [], true);
		$this->submissionMapper->method('hasFormSubmissionsByUser')->with($this->form, 'bob')->willReturn(true);
		$card = $this->getCard();
		$this->assertTrue($card['hasResponded']);
		$this->assertSame(['submit' => null, 'response' => self::LINK . '/results/responses', 'edit' => null, 'results' => null], $card['links']);
	}

	public function testManager(): void {
		$this->form->setMaxSubmissions(20);
		$this->allowAccess(Constants::PERMISSION_ALL);
		$this->submissionMapper->expects($this->once())->method('countSubmissions')->with(7)->willReturn(12);
		$this->submissionMapper->method('hasFormSubmissionsByUser')->willReturn(true);
		$card = $this->getCard();
		$this->assertSame(12, $card['responseCount']);
		$this->assertSame(['submit' => self::LINK, 'response' => null, 'edit' => self::LINK . '/edit', 'results' => self::LINK . '/results'], $card['links']);
	}

	public function testArchivedFormCannotBeEdited(): void {
		$this->allowAccess(Constants::PERMISSION_ALL);
		$this->formsService->method('isFormArchived')->willReturn(true);
		$card = $this->getCard();
		$this->assertTrue($card['isArchived']);
		$this->assertNull($card['links']['edit']);
		$this->assertNotNull($card['links']['results']);
	}

	public function testLimitReached(): void {
		$this->form->setMaxSubmissions(3);
		$this->allowAccess([Constants::PERMISSION_SUBMIT]);
		$this->submissionMapper->method('countSubmissions')->with(7)->willReturn(3);
		$this->formsService->method('hasReachedMaxSubmissions')->with($this->form, 3)->willReturn(true);
		$card = $this->getCard();
		$this->assertTrue($card['isLimitReached']);
		$this->assertNull($card['links']['submit']);
		$this->assertNull($card['responseCount']);
	}

	public function testLimitOfZeroIsNoLimit(): void {
		$this->form->setMaxSubmissions(0);
		$this->allowAccess([Constants::PERMISSION_SUBMIT]);
		$this->submissionMapper->method('countSubmissions')->with(7)->willReturn(0);
		$this->formsService->method('hasReachedMaxSubmissions')->with($this->form, 0)->willReturn(false);
		$card = $this->getCard();
		$this->assertFalse($card['isLimitReached']);
		$this->assertSame(self::LINK, $card['links']['submit']);
	}

	public static function dataLinkedView(): array {
		$submit = self::LINK . '/submit';
		$results = self::LINK . '/results';
		return [
			'form' => ['', '', self::LINK, $results],
			'submit with values' => ['/submit?name=Bob', 'submit', $submit . '?name=Bob', $results],
			'own response' => ['/submit/12', 'submit', $submit, $results],
			'edit' => ['/edit', 'edit', $submit, $results],
			'results' => ['/results', 'results', $submit, $results],
			'responses' => ['/results/responses', 'results', $submit, $results . '/responses'],
		];
	}

	#[DataProvider('dataLinkedView')]
	public function testLinkedView(string $path, string $view, string $submit, string $results): void {
		$this->allowAccess(Constants::PERMISSION_ALL);
		$card = $this->getCard(self::LINK . $path);
		$this->assertSame($view, $card['view']);
		$this->assertSame($submit, $card['links']['submit']);
		$this->assertSame($results, $card['links']['results']);
	}

	public static function dataTitle(): array {
		return [['', 'New form'], ['0', '0'], ['Team offsite', 'Team offsite']];
	}

	#[DataProvider('dataTitle')]
	public function testTitle(string $title, string $expected): void {
		$this->form->setTitle($title);
		$this->allowAccess([Constants::PERMISSION_SUBMIT]);
		$this->assertSame($expected, $this->createProvider()->resolveReference(self::LINK)->getTitle());
	}

	public function testCachePrefix(): void {
		$this->assertSame(self::HASH, $this->createProvider()->getCachePrefix(self::LINK . '/edit'));
	}

	public function testCacheKeyChangesWithFormAndAccess(): void {
		$permissions = [Constants::PERMISSION_SUBMIT];
		$access = true;
		$this->formMapper->method('findByHash')->willReturn($this->form);
		$this->formsService->method('checkUserAccess')->willReturnCallback(function () use (&$access): bool {
			return $access;
		});
		$this->formsService->method('getPermissions')->willReturnCallback(function () use (&$permissions): array {
			return $permissions;
		});

		$keys = [$this->createProvider()->getCacheKey(self::LINK)];
		$this->assertSame($keys[0], $this->createProvider()->getCacheKey(self::LINK));
		$this->assertSame($keys[0], $this->createProvider('jane')->getCacheKey(self::LINK));
		$keys[] = $this->createProvider(language: 'de')->getCacheKey(self::LINK);
		$this->form->setTitle('Renamed');
		$keys[] = $this->createProvider()->getCacheKey(self::LINK);
		$permissions = Constants::PERMISSION_ALL;
		$keys[] = $this->createProvider()->getCacheKey(self::LINK);
		$access = false;
		$keys[] = $this->createProvider()->getCacheKey(self::LINK);
		$this->assertCount(5, array_unique($keys));
	}
}
