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
use OCP\Dashboard\Model\WidgetItem;
use OCP\Defaults;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * Lists the own and shared forms of the user that are not archived or in the trash, most recently updated first
 */
class RecentFormsWidget extends FormsWidget {
	/**
	 * @psalm-suppress PossiblyUnusedMethod
	 */
	public function __construct(
		private readonly FormsService $formsService,
		MediaService $mediaService,
		IURLGenerator $urlGenerator,
		IDateTimeFormatter $dateTimeFormatter,
		Defaults $defaults,
		IL10N $l10n,
	) {
		parent::__construct($mediaService, $urlGenerator, $dateTimeFormatter, $defaults, $l10n);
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
	protected function createItems(int $limit): array {
		return array_map($this->createItem(...), array_values($this->formsService->getActiveForms($limit)));
	}

	#[\Override]
	protected function getMoreButtonText(): string {
		return $this->l10n->t('More forms');
	}

	#[\Override]
	protected function getEmptyContentMessage(): string {
		return $this->l10n->t('No recent forms');
	}

	private function createItem(Form $form): WidgetItem {
		return new WidgetItem(
			$this->getFormTitle((string)$form->getTitle()),
			$this->dateTimeFormatter->formatTimeSpan($form->getLastUpdated()),
			$this->urlGenerator->linkToRouteAbsolute('forms.page.views', ['hash' => $form->getHash(), 'view' => 'submit']),
			$this->getFormIconUrl($form->getHeaderImage(), $form->getColor()),
			$form->getLastUpdated() . '.' . $form->getId(),
		);
	}
}
