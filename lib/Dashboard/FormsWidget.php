<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Dashboard;

use OCA\Forms\AppInfo\Application;
use OCA\Forms\Service\MediaService;
use OCP\Dashboard\IAPIWidget;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\Defaults;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * Base of the dashboard widgets that list the forms of the user or responses to them
 */
abstract class FormsWidget implements IAPIWidget, IAPIWidgetV2, IButtonWidget, IIconWidget {
	protected const MAX_ITEMS = 7;

	public function __construct(
		private readonly MediaService $mediaService,
		protected readonly IURLGenerator $urlGenerator,
		protected readonly IDateTimeFormatter $dateTimeFormatter,
		private readonly Defaults $defaults,
		protected readonly IL10N $l10n,
	) {
	}

	#[\Override]
	public function getIconClass(): string {
		return 'icon-forms';
	}

	#[\Override]
	public function getIconUrl(): string {
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'forms-dark.svg'));
	}

	#[\Override]
	public function getUrl(): string {
		return $this->urlGenerator->linkToRouteAbsolute('forms.page.index');
	}

	#[\Override]
	public function load(): void {
	}

	#[\Override]
	public function getItems(string $userId, ?string $since = null, int $limit = self::MAX_ITEMS): array {
		$items = $this->createItems($limit);
		return $since === null ? $items : array_values(array_filter($items, fn (WidgetItem $item): bool => version_compare($item->getSinceId(), $since, '>')));
	}

	#[\Override]
	public function getItemsV2(string $userId, ?string $since = null, int $limit = self::MAX_ITEMS): WidgetItems {
		$items = $this->getItems($userId, $since, $limit);
		return new WidgetItems($items, $items === [] ? $this->getEmptyContentMessage() : '');
	}

	/**
	 * @return list<WidgetButton> the link to all items, which the dashboard hides while it can show them all
	 */
	#[\Override]
	public function getWidgetButtons(string $userId): array {
		return [new WidgetButton(WidgetButton::TYPE_MORE, $this->getUrl(), $this->getMoreButtonText())];
	}

	/**
	 * @return list<WidgetItem> the newest items, each with its time and id as since id, separated by a dot
	 */
	abstract protected function createItems(int $limit): array;

	abstract protected function getMoreButtonText(): string;

	/**
	 * @return string the text shown if there are no items
	 */
	abstract protected function getEmptyContentMessage(): string;

	protected function getFormTitle(string $title): string {
		return $title === '' ? $this->l10n->t('New form') : $title;
	}

	/**
	 * @param ?array $headerImage the header image of the form
	 * @param ?string $color the colour of the form
	 * @return string the address of the header image as thumbnail, or of the app icon in the colour of the form
	 */
	protected function getFormIconUrl(?array $headerImage, ?string $color): string {
		return $this->mediaService->getHeaderImageThumbnailUrl($headerImage)
			?? $this->urlGenerator->linkToRouteAbsolute('forms.dashboard.getIcon', ['color' => ltrim($color ?? $this->defaults->getColorPrimary(), '#')]);
	}
}
