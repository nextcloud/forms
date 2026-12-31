<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Dashboard;

use OCA\Forms\AppInfo\Application;
use OCA\Forms\Db\Form;
use OCA\Forms\Service\FormsService;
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
 * Lists the own and shared forms of the user that are not archived or in the trash, most recently updated first
 */
class RecentFormsWidget implements IAPIWidget, IAPIWidgetV2, IButtonWidget, IIconWidget {
	private const MAX_ITEMS = 7;

	/**
	 * @psalm-suppress PossiblyUnusedMethod
	 */
	public function __construct(
		private readonly FormsService $formsService,
		private readonly MediaService $mediaService,
		private readonly IURLGenerator $urlGenerator,
		private readonly IDateTimeFormatter $dateTimeFormatter,
		private readonly Defaults $defaults,
		private readonly IL10N $l10n,
	) {
	}

	#[\Override]
	public function getId(): string {
		return Application::APP_ID;
	}

	#[\Override]
	public function getTitle(): string {
		return $this->l10n->t('Recent forms');
	}

	#[\Override]
	public function getOrder(): int {
		return 77;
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
		$items = array_map($this->createItem(...), array_values($this->formsService->getActiveForms($limit)));
		return $since === null ? $items : array_values(array_filter($items, fn (WidgetItem $item): bool => version_compare($item->getSinceId(), $since, '>')));
	}

	#[\Override]
	public function getItemsV2(string $userId, ?string $since = null, int $limit = self::MAX_ITEMS): WidgetItems {
		$items = $this->getItems($userId, $since, $limit);
		return new WidgetItems($items, $items === [] ? $this->l10n->t('No recent forms') : '');
	}

	/**
	 * @return list<WidgetButton> the link to all forms, which the dashboard hides while it can show all items
	 */
	#[\Override]
	public function getWidgetButtons(string $userId): array {
		return [
			new WidgetButton(WidgetButton::TYPE_MORE, $this->getUrl(), $this->l10n->t('More forms')),
		];
	}

	private function createItem(Form $form): WidgetItem {
		return new WidgetItem(
			(string)$form->getTitle() === '' ? $this->l10n->t('New form') : (string)$form->getTitle(),
			$this->dateTimeFormatter->formatTimeSpan($form->getLastUpdated()),
			$this->urlGenerator->linkToRouteAbsolute('forms.page.views', ['hash' => $form->getHash(), 'view' => 'submit']),
			$this->mediaService->getHeaderImageThumbnailUrl($form->getHeaderImage()) ?? $this->getFormIconUrl($form),
			$form->getLastUpdated() . '.' . $form->getId(),
		);
	}

	/**
	 * @return string the address of the app icon in the colour of the form
	 */
	private function getFormIconUrl(Form $form): string {
		$color = $form->getColor() ?? $this->defaults->getColorPrimary();
		return $this->urlGenerator->linkToRouteAbsolute('forms.dashboard.getIcon', ['color' => ltrim($color, '#')]);
	}
}
