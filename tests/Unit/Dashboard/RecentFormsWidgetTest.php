<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Dashboard;

use OCA\Forms\Dashboard\RecentFormsWidget;
use OCA\Forms\Db\Form;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\MediaService;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Defaults;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class RecentFormsWidgetTest extends TestCase {
	private FormsService|MockObject $formsService;
	private MediaService|MockObject $mediaService;
	private RecentFormsWidget $widget;

	public function setUp(): void {
		parent::setUp();

		$this->formsService = $this->createMock(FormsService::class);
		$this->mediaService = $this->createMock(MediaService::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')
			->willReturnCallback(fn (string $route, array $parameters = []): string => implode('/', ['https://cloud', $route, ...$parameters]));
		$urlGenerator->method('imagePath')->willReturnCallback(fn (string $app, string $file): string => "/$app/$file");
		$urlGenerator->method('getAbsoluteURL')->willReturnCallback(fn (string $url): string => 'https://cloud' . $url);
		$dateTimeFormatter = $this->createMock(IDateTimeFormatter::class);
		$dateTimeFormatter->method('formatTimeSpan')->willReturnCallback(fn (int $timestamp): string => 'at ' . $timestamp);
		$defaults = $this->createMock(Defaults::class);
		$defaults->method('getColorPrimary')->willReturn('#00679e');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->widget = new RecentFormsWidget(
			$this->formsService,
			$this->mediaService,
			$urlGenerator,
			$dateTimeFormatter,
			$defaults,
			$l10n,
		);
	}

	private static function form(string $title, int $lastUpdated, ?string $color = '#aa0000', int $id = 1): Form {
		$form = new Form();
		$form->setId($id);
		$form->setTitle($title);
		$form->setHash('hash' . $lastUpdated);
		$form->setLastUpdated($lastUpdated);
		$form->setColor($color);
		return $form;
	}

	/**
	 * @param list<Form> $forms
	 */
	private function mockForms(array $forms): void {
		$this->formsService->method('getActiveForms')->willReturn($forms);
	}

	public function testItemsAreTheMostRecentForms(): void {
		$this->formsService->expects($this->exactly(3))->method('getActiveForms')->with(3)
			->willReturn([4 => self::form('Own new', 40), 2 => self::form('Shared new', 30), 9 => self::form('Shared old', 20)]);

		$items = $this->widget->getItems('user', null, 3);

		$this->assertSame(['Own new', 'Shared new', 'Shared old'], array_map(fn (WidgetItem $item): string => $item->getTitle(), $items));
		$this->assertSame('at 40', $items[0]->getSubtitle());
		$this->assertSame('https://cloud/forms.page.views/hash40/submit', $items[0]->getLink());
		$this->assertSame('40.1', $items[0]->getSinceId());
		$this->assertEquals($items, $this->widget->getItemsV2('user', null, 3)->getItems());
		$this->assertEquals([$items[0]], $this->widget->getItems('user', '30.1', 3));
	}

	public function testAFormChangedInTheSameSecondIsNew(): void {
		$this->mockForms([self::form('Second', 40, id: 10), self::form('First', 40, id: 9)]);

		$this->assertSame(['Second'], array_map(fn (WidgetItem $item): string => $item->getTitle(), $this->widget->getItems('user', '40.9')));
	}

	public function testFormsWithoutTimeOfTheirLastUpdateAreListed(): void {
		$this->mockForms([self::form('Old survey', 0)]);

		$this->assertCount(1, $this->widget->getItems('user'));
	}

	public function testItemShowsTheHeaderImage(): void {
		$this->mockForms([self::form('Survey', 10)]);
		$this->mediaService->method('getHeaderImageThumbnailUrl')->willReturn('https://cloud/thumbnail');

		$this->assertSame('https://cloud/thumbnail', $this->widget->getItems('user')[0]->getIconUrl());
	}

	public static function dataIconColor(): array {
		return [
			'form' => ['#aa0000', 'aa0000'],
			'theme' => [null, '00679e'],
		];
	}

	/**
	 * @dataProvider dataIconColor
	 */
	public function testItemWithoutHeaderImageShowsTheIconInItsColor(?string $color, string $expected): void {
		$this->mockForms([self::form('Survey', 10, color: $color)]);

		$icon = $this->widget->getItems('user')[0]->getIconUrl();

		$this->assertSame('https://cloud/forms.dashboard.getIcon/' . $expected, $icon);
	}

	public function testItemOfAFormWithoutTitle(): void {
		$untitled = new Form();
		$untitled->setHash('hash');
		$untitled->setLastUpdated(5);
		$this->mockForms([self::form('', 0), $untitled]);

		$this->assertSame(['New form', 'New form'], array_map(fn (WidgetItem $item): string => $item->getTitle(), $this->widget->getItems('user')));
	}

	public function testNoForms(): void {
		$this->mockForms([]);

		$this->assertSame([], $this->widget->getItemsV2('user')->getItems());
		$this->assertSame('No recent forms', $this->widget->getItemsV2('user')->getEmptyContentMessage());
	}

	public function testWidget(): void {
		$this->widget->load();

		$this->assertSame('forms', $this->widget->getId());
		$this->assertSame('Recent forms', $this->widget->getTitle());
		$this->assertSame(77, $this->widget->getOrder());
		$this->assertSame('icon-forms', $this->widget->getIconClass());
		$this->assertSame('https://cloud/forms/forms-dark.svg', $this->widget->getIconUrl());
		$this->assertSame('https://cloud/forms.page.index', $this->widget->getUrl());
	}

	public function testMoreButtonOpensTheOverviewWithoutLoadingTheForms(): void {
		$this->formsService->expects($this->never())->method('getActiveForms');

		$buttons = $this->widget->getWidgetButtons('user');

		$this->assertCount(1, $buttons);
		$this->assertSame(WidgetButton::TYPE_MORE, $buttons[0]->getType());
		$this->assertSame('https://cloud/forms.page.index', $buttons[0]->getLink());
	}

	public function testItemOfAFormTitledZero(): void {
		$this->mockForms([self::form('0', 10)]);

		$this->assertSame('0', $this->widget->getItems('user')[0]->getTitle());
	}
}
