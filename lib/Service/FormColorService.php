<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\Db\Form;
use OCA\Forms\ResponseDefinitions;
use OCP\IAvatarManager;

/**
 * @psalm-import-type FormsHeaderImage from ResponseDefinitions
 */
class FormColorService {
	public function __construct(
		private readonly IAvatarManager $avatarManager,
		private readonly MediaService $mediaService,
		private readonly HeaderImageService $headerImageService,
	) {
	}

	/**
	 * The colour of a form: the dominant colour of its header image, or else the colour Nextcloud gives an avatar of its title
	 *
	 * @param ?string $title the title of the form
	 * @param ?FormsHeaderImage $headerImage the header image of the form
	 * @return string the colour as `#rrggbb`
	 */
	public function getColor(?string $title, ?array $headerImage): string {
		if (isset($headerImage['library'])) {
			$image = $this->headerImageService->getImage($headerImage['library']);
			$color = $image === null ? null : $this->mediaService->getDominantColorOf($image['content']);
		} else {
			$url = $headerImage['url'] ?? null;
			$color = $url === null ? null : $this->mediaService->getDominantColor($url);
		}
		return $color ?? $this->avatarManager->getGuestAvatar('')->avatarBackgroundColor($title ?? '')->name();
	}

	/**
	 * Set the colour of a form from its title and header image, see {@see getColor()}
	 */
	public function updateColor(Form $form): void {
		$form->setColor($this->getColor($form->getTitle(), $form->getHeaderImage()));
	}
}
