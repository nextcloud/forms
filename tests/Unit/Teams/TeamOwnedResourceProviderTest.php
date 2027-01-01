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
use OCA\Forms\Db\Share;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Exception\NoSuchFormException;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\TeamFormsService;
use OCA\Forms\Teams\TeamOwnedResourceProvider;
use OCA\Forms\Teams\TeamResourceProvider;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\Common\Exception\NotPermittedException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IShare;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\TeamResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class TeamOwnedResourceProviderTest extends TestCase {
	private FormMapper|MockObject $formMapper;
	private ShareMapper|MockObject $shareMapper;
	private FormsService|MockObject $formsService;
	private TeamFormsService|MockObject $teamFormsService;
	private IURLGenerator|MockObject $urlGenerator;
	private IL10N|MockObject $l10n;
	private TeamResourceProvider $provider;

	private bool $canCreateForms = true;
	private bool $allowTrash = true;

	protected function setUp(): void {
		parent::setUp();
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formMapper->method('findTeamIds')->willReturnCallback(static fn (array $formIds): array => array_intersect_key([7 => 'team1', 8 => 'team2'], array_flip($formIds)));
		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->teamFormsService = $this->createMock(TeamFormsService::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(static fn (string $route, array $parameters): string => $route . ':' . implode('/', $parameters));
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnArgument(0);
		if (!interface_exists(ITeamOwnedResourceProvider::class)) {
			$this->provider = new TeamResourceProvider($this->formMapper, $this->shareMapper, $this->urlGenerator, $this->l10n);
			return;
		}

		$circlesService = $this->createMock(CirclesService::class);
		$circlesService->method('getTeamsForForms')->willReturn([['id' => 'team1', 'displayName' => 'Marketing']]);
		$configService = $this->createMock(ConfigService::class);
		$configService->method('canCreateForms')->willReturnCallback(fn (): bool => $this->canCreateForms);
		$configService->method('getAllowTrash')->willReturnCallback(fn (): bool => $this->allowTrash);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('member');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		$this->provider = new TeamOwnedResourceProvider($this->formMapper, $this->shareMapper, $this->urlGenerator, $this->l10n,
			$circlesService, $configService, $this->formsService, $this->teamFormsService, $userSession);
	}

	private function getOwnedProvider(): TeamOwnedResourceProvider {
		if (!$this->provider instanceof TeamOwnedResourceProvider) {
			$this->markTestSkipped('This server has no team-owned resources');
		}
		return $this->provider;
	}

	private static function createForm(array $values = []): Form {
		return Form::fromParams($values + ['id' => 7, 'hash' => 'hash7', 'title' => 'Survey', 'ownerId' => 'owner', 'teamId' => 'team1']);
	}

	/**
	 * @return array{string, string, string}
	 */
	private static function describe(TeamResource $resource): array {
		return [$resource->getId(), $resource->getLabel(), $resource->getUrl()];
	}

	public function testFormsSharedWithTheTeam(): void {
		$this->formMapper->method('findSharedWithTeam')->with('team1')
			->willReturn([self::createForm(['id' => 9, 'hash' => 'hash9', 'teamId' => null]), self::createForm(['id' => 10, 'hash' => 'hash10', 'title' => '', 'teamId' => null])]);
		$this->shareMapper->method('findFormIdsByShareWith')->with(IShare::TYPE_CIRCLE, 'team1')->willReturn([9, 10]);
		$this->shareMapper->method('findByForm')->with(9)->willReturn([
			Share::fromParams(['shareType' => IShare::TYPE_USER, 'shareWith' => 'team3']),
			Share::fromParams(['shareType' => IShare::TYPE_CIRCLE, 'shareWith' => 'team1']),
		]);

		$this->assertSame([
			['9', 'Survey', 'forms.page.views:hash9/submit'],
			['10', 'New form', 'forms.page.views:hash10/submit'],
		], array_map(self::describe(...), $this->provider->getSharedWith('team1')));
		$this->assertTrue($this->provider->isSharedWithTeam('team1', '9'));
		$this->assertFalse($this->provider->isSharedWithTeam('team1', '11'));
		$this->assertSame(['team1'], $this->provider->getTeamsForResource('9'));
		$this->assertStringContainsString('<svg', $this->provider->getIconSvg());
	}

	public function testFormOfAnotherTeamSharedWithTheTeam(): void {
		$this->formMapper->method('findSharedWithTeam')->willReturn([self::createForm(['teamId' => 'team2'])]);

		$resources = $this->getOwnedProvider()->getSharedWith('team1');

		$this->assertSame([['7', 'Survey', 'forms.page.views:hash7/submit']], array_map(self::describe(...), $resources));
		$this->assertStringContainsString('<svg', (string)$resources[0]->getIconSvg());
		$this->assertFalse($resources[0]->canRename());
		$this->assertFalse($resources[0]->canDelete());
	}

	/** @return array<string, array{bool, bool, bool, bool, bool}> whether the trash is used, whether the user has the rights of the owner, whether they may use the trash, whether the form is archived, whether they can delete it */
	public static function dataActionsOnAForm(): array {
		return [
			'owner' => [true, true, true, false, true],
			'creator' => [true, false, true, false, true],
			'creator without trash' => [false, false, true, false, false],
			'owner without trash' => [false, true, true, true, true],
			'other member' => [true, false, false, true, false],
		];
	}

	#[DataProvider('dataActionsOnAForm')]
	public function testActionsOnAForm(bool $allowTrash, bool $isOwner, bool $canTrash, bool $isArchived, bool $canDelete): void {
		$provider = $this->getOwnedProvider();
		$this->allowTrash = $allowTrash;
		$this->formsService->method('isFormOwner')->willReturn($isOwner);
		$this->formsService->method('canTrashForm')->willReturn($canTrash);
		$this->formsService->method('isFormArchived')->willReturn($isArchived);
		$this->formMapper->method('findByTeam')->willReturn([self::createForm()]);

		$resource = $provider->getOwnedByTeam('team1', ['7'])[0];

		$this->assertSame([!$isArchived, $canDelete], [$resource->canRename(), $resource->canDelete()]);
	}

	public function testRequestedFormsOfTheTeam(): void {
		$provider = $this->getOwnedProvider();
		$this->formMapper->method('findByTeam')->with('team1')
			->willReturn([self::createForm(), self::createForm(['id' => 12]), self::createForm(['id' => 13, 'deletedAt' => 1000])]);

		$resources = $provider->getOwnedByTeam('team1', ['7', '13', '99']);
		$this->assertSame([['7', 'Survey', 'forms.page.views:hash7/edit']], array_map(self::describe(...), $resources));
		$this->assertSame('forms.page.views:hash7/edit#team', $resources[0]->getReferenceUrl());
		$this->assertStringContainsString('<svg', (string)$resources[0]->getIconSvg());
		$this->assertSame([], $provider->getOwnedByTeam('team1', []));
	}

	public function testCreate(): void {
		$provider = $this->getOwnedProvider();
		$this->assertSame([['id' => 'form', 'label' => 'Create form']], $provider->getCreateActions('team1', 'member', null));

		$this->teamFormsService->expects($this->once())->method('createForm')->with('team1', 'member')->willReturn(self::createForm(['title' => '']));
		$this->assertSame(['7', 'New form', 'forms.page.views:hash7/edit'], self::describe($provider->createResourceForAction('form', 'team1', 'Marketing', 'member', null)));
	}

	public static function dataCreateNotPermitted(): array {
		return [
			'no member of the team' => ['team2', 'member', true],
			'not the signed-in user' => ['team1', 'other', true],
			'may not create forms' => ['team1', 'member', false],
		];
	}

	#[DataProvider('dataCreateNotPermitted')]
	public function testCreateNotPermitted(string $teamId, string $userId, bool $canCreateForms): void {
		$provider = $this->getOwnedProvider();
		$this->canCreateForms = $canCreateForms;
		$this->teamFormsService->expects($this->never())->method('createForm');
		$this->assertSame([], $provider->getCreateActions($teamId, $userId, null));

		$this->expectException(NotPermittedException::class);
		$provider->createResourceForAction('form', $teamId, 'Marketing', $userId, null);
	}

	public function testUnknownAction(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->getOwnedProvider()->createResourceForAction('board', 'team1', 'Marketing', 'member', null);
	}

	public function testRename(): void {
		$provider = $this->getOwnedProvider();
		$form = self::createForm();
		$this->formsService->expects($this->once())->method('getFormIfAllowed')->with(7, Constants::PERMISSION_EDIT)->willReturn($form);
		$this->teamFormsService->expects($this->once())->method('renameForm')->with($form, 'Party')
			->willReturnCallback(static fn (Form $form, string $title) => $form->setTitle($title));

		$this->assertSame('Party', $provider->renameResource('team1', '7', 'member', ' Party ')->getLabel());
	}

	public static function dataInvalidRename(): array {
		return [
			'empty title' => ['7', '  '],
			'too long title' => ['7', str_repeat('a', Constants::MAX_STRING_LENGTHS['formTitle'] + 1)],
			'form of another team' => ['8', 'Party'],
			'personal form' => ['9', 'Party'],
		];
	}

	#[DataProvider('dataInvalidRename')]
	public function testInvalidRename(string $resourceId, string $name): void {
		$provider = $this->getOwnedProvider();
		$this->teamFormsService->expects($this->never())->method('renameForm');

		$this->expectException(\InvalidArgumentException::class);
		$provider->renameResource('team1', $resourceId, 'member', $name);
	}

	public static function dataDelete(): array {
		return [
			'to the trash' => [true, Constants::FORM_ACTION_TRASH, 'moveFormToTrash', 'deleteForm'],
			'permanently' => [false, 'all', 'deleteForm', 'moveFormToTrash'],
		];
	}

	#[DataProvider('dataDelete')]
	public function testDelete(bool $allowTrash, string $permission, string $expected, string $unexpected): void {
		$provider = $this->getOwnedProvider();
		$this->allowTrash = $allowTrash;
		$form = self::createForm();
		$this->formsService->expects($this->once())->method('getFormIfAllowed')->with(7, $permission)->willReturn($form);
		$this->formsService->expects($this->once())->method($expected)->with($form);
		$this->formsService->expects($this->never())->method($unexpected);

		$provider->deleteResource('team1', '7', 'member');
	}

	public static function dataErrors(): array {
		return [
			'locked' => [new OCSForbiddenException('locked'), NotPermittedException::class],
			'no permission' => [new NoSuchFormException('forbidden', Http::STATUS_FORBIDDEN), NotPermittedException::class],
			'gone' => [new NoSuchFormException('gone'), \InvalidArgumentException::class],
			'bad request' => [new OCSBadRequestException('bad'), \InvalidArgumentException::class],
		];
	}

	#[DataProvider('dataErrors')]
	public function testErrors(\Exception $error, string $expected): void {
		$provider = $this->getOwnedProvider();
		$this->formsService->method('getFormIfAllowed')->willThrowException($error);

		$this->expectException($expected);
		$this->expectExceptionMessage($error->getMessage());
		$provider->deleteResource('team1', '7', 'member');
	}

	public function testOnlyTheSignedInUserChangesForms(): void {
		$provider = $this->getOwnedProvider();
		$this->formsService->expects($this->never())->method('getFormIfAllowed');

		$this->expectException(NotPermittedException::class);
		$provider->deleteResource('team1', '7', 'other');
	}

	public function testOwningTeamOfActivities(): void {
		$provider = $this->getOwnedProvider();
		$this->assertSame('team1', $provider->getOwningTeamId('form', '7'));
		$this->assertNull($provider->getOwningTeamId('form', '9'));
		$this->assertNull($provider->getOwningTeamId('deck_board', '7'));
	}
}
