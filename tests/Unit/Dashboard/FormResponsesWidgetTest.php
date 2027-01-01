<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Dashboard;

use OCA\Forms\Constants;
use OCA\Forms\Dashboard\FormResponsesWidget;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\MediaService;
use OCA\Forms\Service\SubmissionService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Config\IUserConfig;
use OCP\Defaults;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class FormResponsesWidgetTest extends TestCase {
	private FormMapper|MockObject $formMapper;
	private FormsService|MockObject $formsService;
	private SubmissionService|MockObject $submissionService;
	private IUserConfig|MockObject $userConfig;
	private IUserSession|MockObject $userSession;
	private FormResponsesWidget $widget;
	private Form $form;

	public function setUp(): void {
		parent::setUp();

		$this->form = new Form();
		$this->form->setId(3);
		$this->form->setHash('hash');
		$this->form->setTitle('Survey');
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->submissionService = $this->createMock(SubmissionService::class);
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')
			->willReturnCallback(fn (string $route, array $parameters = []): string => implode('/', ['https://cloud', $route, ...array_values($parameters)]));
		$dateTimeFormatter = $this->createMock(IDateTimeFormatter::class);
		$dateTimeFormatter->method('formatTimeSpan')->willReturnCallback(fn (int $timestamp): string => 'at ' . $timestamp);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$this->widget = new FormResponsesWidget(
			$this->formMapper,
			$this->formsService,
			$this->submissionService,
			$this->userConfig,
			$this->userSession,
			$this->createMock(MediaService::class),
			$urlGenerator,
			$dateTimeFormatter,
			$this->createMock(Defaults::class),
			$l10n,
		);
	}

	private function chooseForm(string $formId = '3', bool $canSeeAllResults = true): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('dana');
		$this->userSession->method('getUser')->willReturn($user);
		$this->userConfig->method('getValueString')->with('dana', 'forms', Constants::USER_CONFIG_DASHBOARD_FORM, '0')->willReturn($formId);
		$this->formMapper->method('findById')->with(3)->willReturn($this->form);
		$this->formsService->method('canSeeAllResults')->with($this->form)->willReturn($canSeeAllResults);
	}

	private static function submissions(int $count): array {
		return array_map(fn (int $timestamp): array => [
			'id' => $timestamp + 10,
			'userId' => 'user' . $timestamp,
			'timestamp' => $timestamp,
			'userDisplayName' => 'Respondent ' . $timestamp,
			'isAnonymous' => false,
		], range($count, 1));
	}

	public static function dataEnabled(): array {
		return [
			'all responses' => ['3', true, true],
			'only own responses' => ['3', false, false],
			'no form' => ['0', true, false],
		];
	}

	#[DataProvider('dataEnabled')]
	public function testOnlyEnabledWithAFormWhoseResponsesTheUserMaySee(string $formId, bool $canSeeAllResults, bool $enabled): void {
		$this->chooseForm($formId, $canSeeAllResults);

		$this->assertSame($enabled, $this->widget->isEnabled());
	}

	public function testDisabledIfTheFormIsDeleted(): void {
		$this->formMapper->method('findById')->willThrowException(new DoesNotExistException(''));
		$this->chooseForm();

		$this->assertFalse($this->widget->isEnabled());
	}

	public function testDisabledWithoutUser(): void {
		$this->submissionService->expects($this->never())->method('getRecentSubmissions');

		$this->assertFalse($this->widget->isEnabled());
		$this->assertSame('https://cloud/forms.page.index', $this->widget->getUrl());
		$this->assertSame([], $this->widget->getItems('dana'));
	}

	public function testWidgetShowsTheResponsesToTheForm(): void {
		$this->chooseForm();
		$this->submissionService->expects($this->once())->method('getRecentSubmissions')->with(5, $this->form)->willReturn(self::submissions(2));

		$this->formMapper->expects($this->once())->method('findById');

		$this->assertSame('forms-form-responses', $this->widget->getId());
		$this->assertSame('Survey: responses', $this->widget->getTitle());
		$this->assertSame(79, $this->widget->getOrder());
		$this->assertSame('https://cloud/forms.page.resultsViews/hash/responses', $this->widget->getUrl());
		$items = $this->widget->getItems('dana', null, 5);
		$this->assertCount(2, $items);
		$this->assertSame('Respondent 2', $items[0]->getTitle());
		$this->assertSame('at 2', $items[0]->getSubtitle());
		$this->assertSame('https://cloud/forms.page.resultsViews/hash/responses', $items[0]->getLink());
		$this->assertSame('2.12', $items[0]->getSinceId());
	}

	public function testWidgetShowsRoundAvatarsOfTheRespondents(): void {
		$this->chooseForm();
		$this->submissionService->method('getRecentSubmissions')->willReturn([
			['id' => 3, 'userId' => 'omar', 'timestamp' => 2, 'userDisplayName' => 'Omar Reyes', 'isAnonymous' => false],
			['id' => 2, 'userId' => 'mika@old.example/nextcloud', 'timestamp' => 2, 'userDisplayName' => 'mika@old.example/nextcloud', 'isAnonymous' => false],
			['id' => 1, 'userId' => 'anon-user-1', 'timestamp' => 1, 'userDisplayName' => 'Anonymous', 'isAnonymous' => true],
		]);

		$items = $this->widget->getItems('dana');
		$this->assertSame('https://cloud/core.avatar.getAvatar/omar/64/1', $items[0]->getIconUrl());
		$this->assertSame('https://cloud/core.avatar.getAvatar/mika@old.example nextcloud/64/1', $items[1]->getIconUrl());
		$this->assertSame('https://cloud/core.GuestAvatar.getAvatar/?/64', $items[2]->getIconUrl());
		$this->assertTrue($this->widget->getWidgetOptions()->withRoundItemIcons());
	}

	public function testNoResponses(): void {
		$this->chooseForm();

		$this->assertSame('No recent responses', $this->widget->getItemsV2('dana')->getEmptyContentMessage());
	}

	public function testMoreButtonOpensTheResponsesWithoutLoadingThem(): void {
		$this->chooseForm();
		$this->submissionService->expects($this->never())->method('getRecentSubmissions');

		$buttons = $this->widget->getWidgetButtons('dana');

		$this->assertCount(1, $buttons);
		$this->assertSame('More responses', $buttons[0]->getText());
		$this->assertSame('https://cloud/forms.page.resultsViews/hash/responses', $buttons[0]->getLink());
	}
}
