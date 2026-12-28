<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Teams;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Teams\TeamFormReferenceProvider;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class TeamFormReferenceProviderTest extends TestCase {
	private const HASH = 'abcdefghijklmnop';
	private const URL = 'https://cloud.example/apps/forms/' . self::HASH . '/edit#team';

	private FormMapper|MockObject $formMapper;
	private FormsService|MockObject $formsService;
	private TeamFormReferenceProvider $provider;

	protected function setUp(): void {
		parent::setUp();
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(static fn (string $route, array $parameters): string => 'https://cloud.example/apps/forms/' . implode('/', $parameters));
		$this->provider = new TeamFormReferenceProvider($this->formMapper, $this->formsService, $urlGenerator, 'member');
	}

	public static function dataMatch(): array {
		return [
			'embedded form' => [self::URL, true],
			'link to the editor' => ['https://cloud.example/apps/forms/' . self::HASH . '/edit', false],
			'link to the form' => ['https://cloud.example/apps/forms/' . self::HASH, false],
			'other view' => ['https://cloud.example/apps/forms/' . self::HASH . '/submit#team', false],
			'other server' => ['https://other.example/apps/forms/' . self::HASH . '/edit#team', false],
			'inside a text' => ['See ' . self::URL, false],
			'short hash' => ['https://cloud.example/apps/forms/abc/edit#team', false],
		];
	}

	#[DataProvider('dataMatch')]
	public function testMatch(string $url, bool $expected): void {
		$this->assertSame($expected, $this->provider->matchReference($url));
	}

	public function testReferenceUrl(): void {
		$this->assertSame(self::URL, TeamFormReferenceProvider::getReferenceUrl('https://cloud.example/apps/forms/' . self::HASH . '/edit'));
	}

	public static function dataResolve(): array {
		return [
			'member' => ['team1', [Constants::PERMISSION_EDIT, Constants::PERMISSION_RESULTS, Constants::PERMISSION_SUBMIT], true],
			'reader of the responses' => ['team1', [Constants::PERMISSION_RESULTS], true],
			'respondent' => ['team1', [Constants::PERMISSION_SUBMIT], false],
			'no access' => ['team1', [], false],
			'personal form' => [null, Constants::PERMISSION_ALL, false],
		];
	}

	#[DataProvider('dataResolve')]
	public function testResolve(?string $teamId, array $permissions, bool $resolved): void {
		$form = Form::fromParams(['id' => 7, 'hash' => self::HASH, 'title' => 'Secret', 'teamId' => $teamId]);
		$this->formMapper->method('findByHash')->with(self::HASH)->willReturn($form);
		$this->formsService->method('getPermissions')->with($form)->willReturn($permissions);

		$reference = $this->provider->resolveReference(self::URL);

		if (!$resolved) {
			$this->assertNull($reference);
			return;
		}
		$this->assertSame(TeamFormReferenceProvider::RICH_OBJECT_TYPE, $reference?->getRichObjectType());
		$this->assertSame(['id' => 7, 'hash' => self::HASH], $reference->getRichObject());
		$this->assertStringNotContainsString('Secret', json_encode($reference));
	}

	public function testMissingOrTrashedForm(): void {
		$this->formMapper->method('findByHash')->willThrowException(new DoesNotExistException(''));

		$this->assertNull($this->provider->resolveReference(self::URL));
	}

	public function testOtherLinkIsNotLookedUp(): void {
		$this->formMapper->expects($this->never())->method('findByHash');

		$this->assertNull($this->provider->resolveReference('https://cloud.example/apps/forms/' . self::HASH . '/edit'));
	}

	public function testCachedPerFormAndUser(): void {
		$this->assertSame(self::HASH, $this->provider->getCachePrefix(self::URL));
		$this->assertSame('member', $this->provider->getCacheKey(self::URL));
	}
}
