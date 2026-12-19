<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Activity;

use OCP\Activity\IFilter;
use OCP\IL10N;
use OCP\IURLGenerator;

class Filter implements IFilter {
	public function __construct(
		protected string $appName,
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
	) {
	}

	/**
	 * Filter ID
	 * @return string
	 */
	#[\Override]
	public function getIdentifier(): string {
		return $this->appName;
	}

	/**
	 * Translated, readable Filter-Name
	 * @return string
	 */
	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Forms');
	}

	/**
	 * Icon to use
	 * @return string Full Icon-URL
	 */
	#[\Override]
	public function getIcon(): string {
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath($this->appName, 'forms-dark.svg'));
	}

	/**
	 * Filter Priority within Activity App
	 * @return int
	 */
	#[\Override]
	public function getPriority(): int {
		return 60;
	}

	/**
	 * Only show Activities by Forms-App.
	 * @return string[] Array of allowed Apps
	 */
	#[\Override]
	public function allowedApps(): array {
		return [$this->appName];
	}

	/**
	 * No Sub-Filter within forms.
	 * @param string[] $types
	 * @return string[] An array of allowed Event-Types. Return param $types to allow all.
	 */
	#[\Override]
	public function filterTypes(array $types): array {
		return $types;
	}
}
