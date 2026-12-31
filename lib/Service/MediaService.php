<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\Constants;
use OCA\Forms\ResponseDefinitions;
use OCP\Constants as OCPConstants;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\IPreview;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\Bruteforce\MaxDelayReached;
use OCP\Security\ITrustedDomainHelper;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

/**
 * @psalm-import-type FormsHeaderImage from ResponseDefinitions
 * @psalm-import-type FormsMedia from ResponseDefinitions
 */
class MediaService {
	public const THROTTLE_ACTION = 'forms_media_share_link';
	private const WRITE_PERMISSIONS = OCPConstants::PERMISSION_UPDATE | OCPConstants::PERMISSION_CREATE
		| OCPConstants::PERMISSION_DELETE;

	/** @var array<string, ?IShare> the share of each stored address looked up in this request */
	private array $storedShares = [];

	/** @var array<string, ?string> the address of the thumbnail of each library image looked up in this request */
	private array $libraryThumbnailUrls = [];

	/** @var array<string, true> the tokens that already count as a failed attempt of this request */
	private array $failedTokens = [];

	public function __construct(
		private readonly IShareManager $shareManager,
		private readonly ITrustedDomainHelper $trustedDomainHelper,
		private readonly IURLGenerator $urlGenerator,
		private readonly IThrottler $throttler,
		private readonly IRequest $request,
		private readonly IPreview $preview,
		private readonly HeaderImageService $headerImageService,
	) {
	}

	/**
	 * Set the type of the media in the extra settings from its address, keeping a stored type while the address is unchanged.
	 * An unchanged address without a stored type is detected again without counting towards the throttle, as it was
	 * counted when it was saved.
	 *
	 * @param array<string, mixed> $extraSettings the extra settings of a question, with a valid structure
	 * @param array<string, mixed> $storedExtraSettings the extra settings stored for the question so far
	 * @return array<string, mixed> the extra settings with `media.type` set and without `media.editable`, or unchanged
	 *                              without `media`
	 */
	public function withDetectedType(array $extraSettings, array $storedExtraSettings = []): array {
		if (!is_array($extraSettings['media'] ?? null)) {
			return $extraSettings;
		}
		unset($extraSettings['media']['editable']);
		$url = $extraSettings['media']['url'] ?? null;
		$stored = $storedExtraSettings['media'] ?? null;
		$unchanged = is_array($stored) && ($stored['url'] ?? null) === $url;
		$extraSettings['media']['type'] = $unchanged && ($stored['type'] ?? null) !== null
			? $stored['type']
			: $this->detectType($url, !$unchanged);
		return $extraSettings;
	}

	/**
	 * Whether a header image holds only an address and an optional description within their length limits, and a changed
	 * address is the public share link of an image of this instance, see {@see getSharedFile()}, that previews can show;
	 * or holds the file name of an image of the library that the picker offers, see {@see HeaderImageService::isAvailable()},
	 * or of the stored image while the library still has it, and an optional description
	 *
	 * @param mixed $headerImage the header image to store, or null to remove it
	 * @param ?array<string, mixed> $stored the header image stored so far
	 */
	public function isHeaderImageValid(mixed $headerImage, ?array $stored = null): bool {
		if ($headerImage === null) {
			return true;
		}
		if (!is_array($headerImage)) {
			return false;
		}
		$alt = $headerImage['alt'] ?? null;
		if ($alt !== null && (!is_string($alt) || mb_strlen($alt) > Constants::MAX_STRING_LENGTHS['headerImageAlt'])) {
			return false;
		}
		if (array_key_exists('library', $headerImage)) {
			return array_diff(array_keys($headerImage), ['library', 'alt']) === []
				&& is_string($headerImage['library'])
				&& ($headerImage['library'] === ($stored['library'] ?? null)
					? $this->headerImageService->exists($headerImage['library'])
					: $this->headerImageService->isAvailable($headerImage['library']));
		}
		if (array_diff(array_keys($headerImage), ['url', 'alt']) !== []) {
			return false;
		}
		$url = $headerImage['url'] ?? null;
		if (!is_string($url) || $url === '' || mb_strlen($url) > Constants::MAX_STRING_LENGTHS['headerImageUrl']) {
			return false;
		}
		if ($url === ($stored['url'] ?? null)) {
			return true;
		}
		return $this->getSharedFile($url, fn (File $file): bool => $this->getMediaType($file) === Constants::MEDIA_TYPE_IMAGE
			&& $this->preview->isAvailable($file)) !== null;
	}

	/**
	 * Detect the type of a media item again, so an item whose share was removed or is no longer public loses
	 * its type and an item whose share became public gets it. The lookup is not throttled, as the address was
	 * stored by an editor and not sent by the requesting user, and its result is kept for the request.
	 *
	 * @param FormsMedia $media the media item
	 * @return FormsMedia the media item with its current type
	 */
	public function withCurrentType(array $media): array {
		$url = $media['url'] ?? null;
		if ($url === null || $url === '') {
			return $media;
		}
		if (self::isVideoPlayerUrl($url)) {
			$media['type'] = Constants::MEDIA_TYPE_VIDEO;
		} else {
			$share = $this->getStoredShare($url);
			$media['type'] = $share === null ? null : $this->getMediaType($share->getNode());
		}
		return $media;
	}

	/**
	 * The most frequent colour of the image a stored address shares, counting colours that differ only in their
	 * lower four bits per channel as one and leaving out transparent pixels
	 *
	 * @param string $url the address of a stored header image
	 * @return ?string the average of the most frequent colours as `#rrggbb`, or null if the image cannot be read
	 */
	public function getDominantColor(string $url): ?string {
		try {
			$file = $this->getStoredShare($url)?->getNode();
			if (!$file instanceof File) {
				return null;
			}
			return $this->getDominantColorOf($this->preview->getPreview($file, 32, 32)->getContent());
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * The most frequent colour of an image, see {@see getDominantColor()}; a wide image is scaled down to 32 pixels wide first
	 *
	 * @param string $content the content of the image file
	 * @return ?string the average of the most frequent colours as `#rrggbb`, or null if the image cannot be read
	 */
	public function getDominantColorOf(string $content): ?string {
		$image = @imagecreatefromstring($content);
		if ($image === false || !imagepalettetotruecolor($image)) {
			return null;
		}
		if (imagesx($image) > 32) {
			$image = imagescale($image, 32);
		}
		if ($image === false) {
			return null;
		}
		$counts = [];
		$sums = [];
		for ($x = imagesx($image) - 1; $x >= 0; $x--) {
			for ($y = imagesy($image) - 1; $y >= 0; $y--) {
				$pixel = imagecolorat($image, $x, $y);
				if ($pixel === false || ($pixel >> 24) === 127) {
					continue;
				}
				$rgb = [($pixel >> 16) & 0xff, ($pixel >> 8) & 0xff, $pixel & 0xff];
				$bucket = ($rgb[0] >> 4) << 8 | ($rgb[1] >> 4) << 4 | $rgb[2] >> 4;
				$counts[$bucket] = ($counts[$bucket] ?? 0) + 1;
				$sums[$bucket] = array_map(fn (int $sum, int $value): int => $sum + $value, $sums[$bucket] ?? [0, 0, 0], $rgb);
			}
		}
		if ($counts === []) {
			return null;
		}
		$bucket = array_search(max($counts), $counts, true);
		return vsprintf('#%02x%02x%02x', array_map(fn (int $sum): int => intdiv($sum, $counts[$bucket]), $sums[$bucket]));
	}

	/**
	 * Detect what an address shows: a YouTube or Vimeo video, or the image, video or audio file of a
	 * public share link of this instance that can be downloaded without a password, see {@see getSharedFile()}
	 *
	 * @param ?string $url the address
	 * @param bool $throttled whether a lookup of a share link counts towards the throttle of the requesting address
	 * @return null|'image'|'video'|'audio' one of {@see Constants::MEDIA_TYPES}, or null for an address that is shown as a link
	 */
	public function detectType(?string $url, bool $throttled = true): ?string {
		if ($url === null || $url === '') {
			return null;
		}
		if (self::isVideoPlayerUrl($url)) {
			return Constants::MEDIA_TYPE_VIDEO;
		}

		$share = $this->getSharedFile($url, $this->isMediaFile(...), $throttled);
		return $share === null ? null : $this->getMediaType($share->getNode());
	}

	/**
	 * Mark the media of questions and of their options with `editable`: whether the share link of the file it shows
	 * also allows changing, adding or deleting files. The lookups do not count towards the throttle of the requesting
	 * address, as an editor stored the addresses, and their results are kept for the request.
	 *
	 * @template T of array
	 * @param list<T> $questions the questions, with the extra settings and options as stored
	 * @return list<T> the questions, with `editable` set on each media of `extraSettings.media` and `options[].media`
	 */
	public function withEditableShares(array $questions): array {
		return array_map(function (array $question): array {
			if (is_array($question['extraSettings'] ?? null) && is_array($question['extraSettings']['media'] ?? null)) {
				$question['extraSettings']['media']['editable'] = $this->isEditableShare($question['extraSettings']['media']['url'] ?? null);
			}
			if (is_array($question['options'] ?? null)) {
				foreach ($question['options'] as $key => $option) {
					if (is_array($option) && is_array($option['media'] ?? null)) {
						$question['options'][$key]['media']['editable'] = $this->isEditableShare($option['media']['url'] ?? null);
					}
				}
			}
			return $question;
		}, $questions);
	}

	/**
	 * Mark a header image with `editable`: whether the share link of the image also allows changing, adding or
	 * deleting files. The lookup does not count towards the throttle of the requesting address, as an editor stored
	 * the address, and its result is kept for the request.
	 *
	 * @param ?FormsHeaderImage $headerImage the header image as stored, or null
	 * @return ?FormsHeaderImage the header image with `editable` set, or null
	 */
	public function withEditableHeaderImage(?array $headerImage): ?array {
		if ($headerImage === null || isset($headerImage['library'])) {
			return $headerImage;
		}
		$headerImage['editable'] = $this->isEditableShare($headerImage['url'] ?? null);
		return $headerImage;
	}

	/**
	 * Get the address of a square thumbnail of a header image. The lookup of a share link does not count towards the
	 * throttle of the requesting address, and the result of each lookup is kept for the request.
	 *
	 * @param ?FormsHeaderImage $headerImage the header image as stored, or null
	 * @return ?string the absolute address, or null for no header image or one that is no longer available
	 */
	public function getHeaderImageThumbnailUrl(?array $headerImage): ?string {
		if (isset($headerImage['library'])) {
			$name = $headerImage['library'];
			if (!array_key_exists($name, $this->libraryThumbnailUrls)) {
				$this->libraryThumbnailUrls[$name] = $this->findLibraryThumbnailUrl($name);
			}
			return $this->libraryThumbnailUrls[$name];
		}
		$share = isset($headerImage['url']) ? $this->getStoredShare($headerImage['url']) : null;
		if ($share === null || $this->getMediaType($share->getNode()) !== Constants::MEDIA_TYPE_IMAGE) {
			return null;
		}
		return $this->urlGenerator->linkToRouteAbsolute('files_sharing.PublicPreview.getPreview', [
			'token' => $share->getToken(),
			'x' => Constants::HEADER_IMAGE_THUMBNAIL_SIZE,
			'y' => Constants::HEADER_IMAGE_THUMBNAIL_SIZE,
		]);
	}

	/**
	 * @param string $name the file name of an image of the library
	 * @return ?string the absolute address of its thumbnail, or null if the library has no image of this name
	 */
	private function findLibraryThumbnailUrl(string $name): ?string {
		if (!$this->headerImageService->exists($name)) {
			return null;
		}
		$version = $this->headerImageService->getVersions(true)[$name] ?? null;
		return $this->urlGenerator->linkToRouteAbsolute('forms.headerImage.getHeaderImageThumbnail', ['name' => $name] + ($version === null ? [] : ['v' => $version]));
	}

	/**
	 * @param ?string $url the address
	 * @return bool whether the address is a share link of a shown file that also allows changing, adding or deleting files
	 */
	private function isEditableShare(?string $url): bool {
		if ($url === null || $url === '') {
			return false;
		}
		$share = $this->getStoredShare($url);
		return $share !== null && ($share->getPermissions() & self::WRITE_PERMISSIONS) !== 0;
	}

	/**
	 * Get the share of an address that an editor stored, see {@see getSharedFile()}. The lookup does not count
	 * towards the throttle of the requesting address, and its result is kept for the request.
	 *
	 * @param string $url the address
	 * @return ?IShare the share of the shown file, or null for any other address
	 */
	private function getStoredShare(string $url): ?IShare {
		if (!array_key_exists($url, $this->storedShares)) {
			$this->storedShares[$url] = $this->getSharedFile($url, $this->isMediaFile(...), false);
		}
		return $this->storedShares[$url];
	}

	/**
	 * @param File $file the file
	 * @return bool whether the file is an image this instance can preview, a video or an audio file
	 */
	private function isMediaFile(File $file): bool {
		return $this->getMediaType($file) !== null;
	}

	/**
	 * @param File $file the file
	 * @return null|'image'|'video'|'audio' the media type of the file, one of {@see Constants::MEDIA_TYPES}, or null for another file
	 *                                      or an image this instance cannot preview
	 */
	private function getMediaType(File $file): ?string {
		$mimeType = $file->getMimetype();
		$type = explode('/', $mimeType, 2)[0];
		if ($type === Constants::MEDIA_TYPE_IMAGE && !$this->preview->isMimeSupported($mimeType)) {
			return null;
		}
		return in_array($type, Constants::MEDIA_TYPES, true) ? $type : null;
	}

	/**
	 * Get the share of a public share link of this instance to a file that can be downloaded without a password and
	 * that the caller accepts. Within a request, a share link that leads to no such file counts once as a failed attempt of
	 * the requesting address under {@see THROTTLE_ACTION}, and no lookup runs once the address has reached the maximum
	 * of failed attempts of the instance.
	 *
	 * @param string $url the address
	 * @param \Closure(File): bool $accepts whether the caller can use the shared file
	 * @param bool $throttled whether the lookup counts towards the throttle of the requesting address
	 * @return ?IShare the share of the file, or null for any other address
	 * @throws MaxDelayReached if the requesting address has reached the maximum delay
	 */
	private function getSharedFile(string $url, \Closure $accepts, bool $throttled = true): ?IShare {
		$token = $this->getShareToken($url);
		if ($token === null) {
			return null;
		}
		$ip = $throttled ? $this->request->getRemoteAddress() : '';
		if ($ip !== '') {
			$this->throttler->sleepDelayOrThrowOnMax($ip, self::THROTTLE_ACTION);
		}
		try {
			$share = $this->shareManager->getShareByToken($token);
			$node = $share->getNode();
			if ($share->getShareType() === IShare::TYPE_LINK
				&& $share->getPassword() === null
				&& !$share->getHideDownload()
				&& ($share->getPermissions() & OCPConstants::PERMISSION_READ) !== 0
				&& $node instanceof File
				&& $accepts($node)) {
				return $share;
			}
		} catch (ShareNotFound|NotFoundException) {
		}
		if ($ip !== '' && !isset($this->failedTokens[$token])) {
			$this->failedTokens[$token] = true;
			$this->throttler->registerAttempt(self::THROTTLE_ACTION, $ip, ['token' => $token]);
		}
		return null;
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
		$webroot = preg_quote($this->urlGenerator->getWebroot(), '#');
		if ($webroot === '') {
			$configured = (string)preg_replace('#(/index\.php)?/?$#D', '', (string)parse_url($this->urlGenerator->getAbsoluteURL('/'), PHP_URL_PATH), 1);
			$webroot = '(?:' . preg_quote($configured, '#') . ')?';
		}
		$pattern = '#^' . $webroot . '(?:/index\.php)?/s/([A-Za-z0-9-]+)(?:/download(?:/[^/]+)?)?/?$#';
		return is_string($path) && preg_match($pattern, $path, $matches) === 1 ? $matches[1] : null;
	}
}
