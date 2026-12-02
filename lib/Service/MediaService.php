<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\Constants;
use OCP\Constants as OCPConstants;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\IURLGenerator;
use OCP\Security\ITrustedDomainHelper;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

class MediaService {
	public function __construct(
		private readonly IShareManager $shareManager,
		private readonly ITrustedDomainHelper $trustedDomainHelper,
		private readonly IURLGenerator $urlGenerator,
	) {
	}

	/**
	 * Set the type of the media in the extra settings from its address, keeping the stored type while the address is unchanged
	 *
	 * @param array<string, mixed> $extraSettings the extra settings of a question, with a valid structure
	 * @param array<string, mixed> $storedExtraSettings the extra settings stored for the question so far
	 * @return array<string, mixed> the extra settings with `media.type` set, or unchanged without `media`
	 */
	public function withDetectedType(array $extraSettings, array $storedExtraSettings = []): array {
		if (!is_array($extraSettings['media'] ?? null)) {
			return $extraSettings;
		}
		$url = $extraSettings['media']['url'] ?? null;
		$stored = $storedExtraSettings['media'] ?? null;
		$extraSettings['media']['type'] = is_array($stored) && ($stored['url'] ?? null) === $url
			? $stored['type'] ?? null
			: $this->detectType($url);
		return $extraSettings;
	}

	/**
	 * Detect what an address shows: a YouTube or Vimeo video, or the image, video or audio file of a
	 * public share link of this instance that can be downloaded without a password
	 *
	 * @param ?string $url the address
	 * @return ?string one of {@see Constants::MEDIA_TYPES}, or null for an address that is shown as a link
	 */
	public function detectType(?string $url): ?string {
		if ($url === null || $url === '') {
			return null;
		}
		if (self::isVideoPlayerUrl($url)) {
			return Constants::MEDIA_TYPE_VIDEO;
		}

		$token = $this->getShareToken($url);
		if ($token === null) {
			return null;
		}
		try {
			$share = $this->shareManager->getShareByToken($token);
			$node = $share->getNode();
		} catch (ShareNotFound|NotFoundException) {
			return null;
		}
		if ($share->getShareType() !== IShare::TYPE_LINK
			|| $share->getPassword() !== null
			|| $share->getHideDownload()
			|| ($share->getPermissions() & OCPConstants::PERMISSION_READ) === 0
			|| !$node instanceof File) {
			return null;
		}

		$type = explode('/', $node->getMimetype(), 2)[0];
		return in_array($type, Constants::MEDIA_TYPES, true) ? $type : null;
	}

	/**
	 * Whether the address is a YouTube or Vimeo video that a player of {@see Constants::VIDEO_PLAYER_ORIGINS} can show
	 *
	 * @param string $url the address
	 */
	private static function isVideoPlayerUrl(string $url): bool {
		$parts = parse_url($url);
		if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
			return false;
		}
		$host = preg_replace('/^(www|m)\./', '', strtolower($parts['host'] ?? ''));
		$path = $parts['path'] ?? '';
		parse_str($parts['query'] ?? '', $query);

		if (in_array($host, ['youtube.com', 'youtube-nocookie.com'], true)) {
			$id = $query['v'] ?? (preg_match('#^/(?:embed|shorts|live)/([^/]+)#', $path, $matches) === 1 ? $matches[1] : null);
		} elseif ($host === 'youtu.be') {
			$id = explode('/', $path)[1] ?? null;
		} elseif (in_array($host, ['vimeo.com', 'player.vimeo.com'], true)) {
			return preg_match('#^/(?:video/)?\d+#', $path) === 1;
		} else {
			return false;
		}
		return is_string($id) && preg_match('/^[\w-]{11}$/', $id) === 1;
	}

	/**
	 * Get the token of a public share link of this instance, or of its download address
	 *
	 * @param string $url the address
	 * @return ?string the share token, or null for any other address
	 */
	private function getShareToken(string $url): ?string {
		if (!$this->trustedDomainHelper->isTrustedUrl($url)) {
			return null;
		}
		$path = parse_url($url, PHP_URL_PATH);
		$pattern = '#^' . preg_quote($this->urlGenerator->getWebroot(), '#') . '(?:/index\.php)?/s/([A-Za-z0-9-]+)(?:/download(?:/[^/]+)?)?/?$#';
		return is_string($path) && preg_match($pattern, $path, $matches) === 1 ? $matches[1] : null;
	}
}
