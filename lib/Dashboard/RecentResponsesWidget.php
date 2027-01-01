<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Dashboard;

use OCA\Forms\Service\MediaService;
use OCA\Forms\Service\SubmissionService;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Defaults;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * Lists the newest responses to all forms whose responses the user may see, like `GET /api/v3/submissions`
 */
class RecentResponsesWidget extends FormsWidget {
	/**
	 * @psalm-suppress PossiblyUnusedMethod
	 */
	public function __construct(
		private readonly SubmissionService $submissionService,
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
		return 'forms-responses';
	}

	#[\Override]
	public function getTitle(): string {
		return $this->l10n->t('Recent responses');
	}

	#[\Override]
	public function getOrder(): int {
		return 78;
	}

	#[\Override]
	public function getUrl(): string {
		return $this->urlGenerator->linkToRouteAbsolute('forms.page.listView', ['list' => 'responses']);
	}

	#[\Override]
	protected function createItems(int $limit): array {
		return array_map(fn (array $submission): WidgetItem => new WidgetItem(
			$this->getFormTitle($submission['form']['title']),
			$this->dateTimeFormatter->formatTimeSpan($submission['timestamp']) . ' · ' . $submission['userDisplayName'],
			$this->urlGenerator->linkToRouteAbsolute('forms.page.resultsViews', ['hash' => $submission['form']['hash'], 'view' => 'responses']),
			$this->getFormIconUrl($submission['form']['headerImage'], $submission['form']['color']),
			$submission['timestamp'] . '.' . $submission['id'],
		), $this->submissionService->getRecentSubmissions($limit));
	}

	#[\Override]
	protected function getMoreButtonText(): string {
		return $this->l10n->t('More responses');
	}

	#[\Override]
	protected function getEmptyContentMessage(): string {
		return $this->l10n->t('No recent responses');
	}
}
