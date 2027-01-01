<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Dashboard;

use OCA\Forms\Dashboard\RecentResponsesWidget;
use OCA\Forms\Service\MediaService;
use OCA\Forms\Service\SubmissionService;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Defaults;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class RecentResponsesWidgetTest extends TestCase {
	private SubmissionService|MockObject $submissionService;
	private RecentResponsesWidget $widget;

	public function setUp(): void {
		parent::setUp();

		$this->submissionService = $this->createMock(SubmissionService::class);
		$mediaService = $this->createMock(MediaService::class);
		$mediaService->method('getHeaderImageThumbnailUrl')
			->willReturnCallback(fn (?array $image): ?string => $image === null ? null : 'https://cloud/' . $image['library']);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')
			->willReturnCallback(fn (string $route, array $parameters = []): string => implode('/', ['https://cloud', $route, ...array_values($parameters)]));
		$dateTimeFormatter = $this->createMock(IDateTimeFormatter::class);
		$dateTimeFormatter->method('formatTimeSpan')->willReturnCallback(fn (int $timestamp): string => 'at ' . $timestamp);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->widget = new RecentResponsesWidget(
			$this->submissionService,
			$mediaService,
			$urlGenerator,
			$dateTimeFormatter,
			$this->createMock(Defaults::class),
			$l10n,
		);
	}

	private static function submission(int $timestamp, string $title = 'Survey', ?array $headerImage = null): array {
		return [
			'id' => $timestamp,
			'formId' => 3,
			'userId' => 'dana',
			'timestamp' => $timestamp,
			'userDisplayName' => 'Dana Fischer',
			'isAnonymous' => false,
			'form' => ['id' => 3, 'hash' => 'hash', 'title' => $title, 'headerImage' => $headerImage, 'color' => '#aa0000'],
		];
	}

	public function testWidget(): void {
		$this->assertSame('forms-responses', $this->widget->getId());
		$this->assertSame('Recent responses', $this->widget->getTitle());
		$this->assertSame(78, $this->widget->getOrder());
		$this->assertSame('https://cloud/forms.page.listView/responses', $this->widget->getUrl());
	}

	public function testItems(): void {
		$this->submissionService->expects($this->exactly(2))->method('getRecentSubmissions')->with(5)
			->willReturn([self::submission(50, headerImage: ['library' => 'party.webp']), self::submission(40, '')]);

		[$first, $second] = $this->widget->getItems('user', null, 5);

		$this->assertSame('Survey', $first->getTitle());
		$this->assertSame('at 50 · Dana Fischer', $first->getSubtitle());
		$this->assertSame('https://cloud/forms.page.resultsViews/hash/responses', $first->getLink());
		$this->assertSame('https://cloud/party.webp', $first->getIconUrl());
		$this->assertSame('50.50', $first->getSinceId());
		$this->assertEquals([$first], $this->widget->getItems('user', '40.40', 5));
		$this->assertSame('New form', $second->getTitle());
		$this->assertSame('https://cloud/forms.dashboard.getIcon/aa0000', $second->getIconUrl());
	}

	public function testNoResponses(): void {
		$items = $this->widget->getItemsV2('user');

		$this->assertSame([], $items->getItems());
		$this->assertSame('No recent responses', $items->getEmptyContentMessage());
	}

	public function testMoreButtonOpensTheRecentResponsesWithoutLoadingThem(): void {
		$this->submissionService->expects($this->never())->method('getRecentSubmissions');

		$buttons = $this->widget->getWidgetButtons('user');

		$this->assertCount(1, $buttons);
		$this->assertSame(WidgetButton::TYPE_MORE, $buttons[0]->getType());
		$this->assertSame('More responses', $buttons[0]->getText());
		$this->assertSame('https://cloud/forms.page.listView/responses', $buttons[0]->getLink());
	}
}
