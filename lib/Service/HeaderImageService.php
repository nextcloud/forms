<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\ResponseDefinitions;
use OCP\IL10N;

/**
 * The library of header images that editors pick from: the images shipped with Forms in `img/headers/`, with a smaller
 * copy for the picker in `img/headers/preview/`
 *
 * @psalm-import-type FormsLibraryImage from ResponseDefinitions
 */
class HeaderImageService {
	private const SHIPPED_DIRECTORY = __DIR__ . '/../../img/headers/';

	public function __construct(
		private readonly IL10N $l10n,
	) {
	}

	/**
	 * @return list<FormsLibraryImage> the images of the library in the order of the picker
	 */
	public function getImages(): array {
		$images = [];
		foreach ($this->getShippedImages() as $name => [$title, $alt]) {
			$images[] = [
				'name' => $name,
				'title' => $title,
				'alt' => $alt,
			];
		}
		return $images;
	}

	/**
	 * @param string $name the file name of an image
	 * @return bool whether the library has an image of this file name
	 */
	public function exists(string $name): bool {
		return array_key_exists($name, $this->getShippedImages());
	}

	/**
	 * @param string $name the file name of an image
	 * @param bool $preview whether to get the smaller copy for the picker instead of the image
	 * @return ?array{content: string, mimeType: string, etag: string} the image, or null if the library has none of this name
	 */
	public function getImage(string $name, bool $preview = false): ?array {
		if (!$this->exists($name)) {
			return null;
		}
		$content = file_get_contents(self::SHIPPED_DIRECTORY . ($preview ? 'preview/' : '') . $name);
		if ($content === false) {
			return null;
		}
		return ['content' => $content, 'mimeType' => 'image/webp', 'etag' => md5($content)];
	}

	/**
	 * @return array<string, array{string, string}> the title and the description for screen readers of each shipped image, by file name
	 */
	private function getShippedImages(): array {
		return [
			'nextcloud-event-registration.webp' => [$this->l10n->t('Event registration'), $this->l10n->t('Clipboard with a check mark and a calendar on a blue gradient')],
			'nextcloud-party.webp' => [$this->l10n->t('Party'), $this->l10n->t('Balloons on a purple to pink gradient')],
			'nextcloud-birthday.webp' => [$this->l10n->t('Birthday'), $this->l10n->t('Birthday cake with candles on an orange gradient')],
			'nextcloud-wedding.webp' => [$this->l10n->t('Wedding'), $this->l10n->t('Two rings and a heart on a pale pink gradient')],
			'nextcloud-graduation.webp' => [$this->l10n->t('Graduation'), $this->l10n->t('Graduation caps under the moon on a dark blue gradient')],
			'nextcloud-school.webp' => [$this->l10n->t('School'), $this->l10n->t('Blackboard, books and an apple on a teal gradient')],
			'nextcloud-quiz.webp' => [$this->l10n->t('Quiz'), $this->l10n->t('Question marks on a violet gradient')],
			'nextcloud-feedback.webp' => [$this->l10n->t('Feedback'), $this->l10n->t('Speech bubbles on a turquoise gradient')],
			'nextcloud-survey.webp' => [$this->l10n->t('Survey'), $this->l10n->t('Bar chart and pie chart on a light blue gradient')],
			'nextcloud-job-application.webp' => [$this->l10n->t('Job application'), $this->l10n->t('Résumé and briefcase on a dark blue gradient')],
			'nextcloud-meeting.webp' => [$this->l10n->t('Meeting'), $this->l10n->t('Calendar and clock on a pink to blue gradient')],
			'nextcloud-volunteering.webp' => [$this->l10n->t('Volunteering'), $this->l10n->t('A heart between two people on an orange gradient')],
			'nextcloud-sports.webp' => [$this->l10n->t('Sports'), $this->l10n->t('Football and trophy on a green gradient')],
			'nextcloud-travel.webp' => [$this->l10n->t('Travel'), $this->l10n->t('Airplane on a dashed flight path on a blue gradient')],
			'nextcloud-food.webp' => [$this->l10n->t('Food'), $this->l10n->t('Plate, cutlery and a cup on a peach background')],
			'nextcloud-health.webp' => [$this->l10n->t('Health'), $this->l10n->t('Heart rate line and a heart on a light blue gradient')],
			'nextcloud-holidays.webp' => [$this->l10n->t('Holidays'), $this->l10n->t('Palm tree, sun and sea on an orange gradient')],
			'nextcloud-nature.webp' => [$this->l10n->t('Nature'), $this->l10n->t('Trees on green hills under the sun')],
			'nextcloud-music.webp' => [$this->l10n->t('Music'), $this->l10n->t('Record and music notes on a purple gradient')],
			'nextcloud-it-support.webp' => [$this->l10n->t('IT support'), $this->l10n->t('Laptop with a gear on a dark blue gradient')],
			'nextcloud-contact.webp' => [$this->l10n->t('Contact'), $this->l10n->t('Envelope and phone on a pale turquoise gradient')],
			'nextcloud-newsletter.webp' => [$this->l10n->t('Newsletter'), $this->l10n->t('Paper plane and envelope on a pink gradient')],
			'nextcloud-workshop.webp' => [$this->l10n->t('Workshop'), $this->l10n->t('Flip chart with a rising line on a pink gradient')],
			'nextcloud-abstract-waves.webp' => [$this->l10n->t('Waves'), $this->l10n->t('Light waves on a blue gradient')],
			'nextcloud-abstract-shapes.webp' => [$this->l10n->t('Shapes'), $this->l10n->t('Abstract shapes on a pink to purple gradient')],
		];
	}
}
