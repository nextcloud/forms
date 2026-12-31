<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\Constants;
use OCA\Forms\ResponseDefinitions;
use OCP\AppFramework\Services\IAppConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IL10N;

/**
 * The library of header images that editors pick from: the images shipped with Forms in `img/headers/` that an admin
 * did not hide, and the images admins uploaded into the app data folder `headers`. The picker shows a smaller copy of
 * each image: `img/headers/preview/` for the shipped images, the app data folder `header-previews` for the uploaded ones.
 *
 * @psalm-import-type FormsLibraryImage from ResponseDefinitions
 */
class HeaderImageService {
	private const SHIPPED_DIRECTORY = __DIR__ . '/../../img/headers/';
	/** Horizontal position of the motif of the shipped images, as in FormPreview.vue */
	private const SHIPPED_FOCUS = 0.83;
	private const FOLDER = 'headers';
	private const PREVIEW_FOLDER = 'header-previews';
	private const THUMBNAIL_CACHE_SECONDS = 604800;
	private const CONFIG_KEY_TEXTS = 'header_image_texts';
	private const CONFIG_KEY_VERSIONS = 'header_image_versions';

	private readonly ICache $thumbnailCache;

	public function __construct(
		private readonly IL10N $l10n,
		private readonly IAppData $appData,
		private readonly IAppConfig $appConfig,
		private readonly IDBConnection $db,
		ICacheFactory $cacheFactory,
	) {
		$this->thumbnailCache = $cacheFactory->createDistributed('forms_header_thumbnails');
	}

	/**
	 * @param bool $includeHidden whether to list the images an admin hid as well, and the shipped images while an
	 *                            admin turned them all off
	 * @return list<FormsLibraryImage> the uploaded images by name, then the shipped images in their order
	 */
	public function getImages(bool $includeHidden = false): array {
		$hidden = $includeHidden ? [] : $this->getHiddenNames();
		$images = [];
		$uploaded = array_map(fn (ISimpleFile $file): string => $file->getName(), $this->getFolder(self::FOLDER)?->getDirectoryListing() ?? []);
		sort($uploaded, SORT_NATURAL | SORT_FLAG_CASE);
		$texts = $this->getTexts();
		foreach ($uploaded as $name) {
			if (!in_array($name, $hidden, true)) {
				$images[] = $this->toUploadedImage($name, $texts[$name] ?? null);
			}
		}
		foreach ($includeHidden || $this->allowsShipped() ? $this->getShippedImages() : [] as $name => [$title, $alt]) {
			if (!in_array($name, $hidden, true)) {
				$images[] = ['name' => $name, 'title' => $title, 'alt' => $alt, 'shipped' => true];
			}
		}
		return $images;
	}

	/**
	 * @param string $name the file name of an image
	 * @return bool whether the library has an image of this file name, also a hidden one
	 */
	public function exists(string $name): bool {
		return $this->isShipped($name) || $this->getUploadedFile($name) !== null;
	}

	/**
	 * @param string $name the file name of an image
	 * @return bool whether the library has an image of this file name that the picker offers, so a form can show it
	 */
	public function isAvailable(string $name): bool {
		return $this->exists($name) && !in_array($name, $this->getHiddenNames(), true)
			&& ($this->allowsShipped() || !$this->isShipped($name));
	}

	/**
	 * @param string $name the file name of an image
	 * @return bool whether Forms ships an image of this file name
	 */
	public function isShipped(string $name): bool {
		return array_key_exists($name, $this->getShippedImages());
	}

	/**
	 * @param string $name the file name of an image
	 * @param bool $preview whether to get the smaller copy for the picker instead of the image; an uploaded image
	 *                      without copy is returned itself
	 * @return ?array{content: string, mimeType: string, etag: string} the image, or null if the library has none of this name
	 */
	public function getImage(string $name, bool $preview = false): ?array {
		if ($this->isShipped($name)) {
			$content = file_get_contents(self::SHIPPED_DIRECTORY . ($preview ? 'preview/' : '') . $name);
			return $content === false ? null : ['content' => $content, 'mimeType' => 'image/webp', 'etag' => md5($content)];
		}
		$file = $this->getUploadedFile($name);
		if ($file === null) {
			return null;
		}
		$copy = $preview ? $this->getUploadedFile($name, self::PREVIEW_FOLDER) : null;
		$content = ($copy ?? $file)->getContent();
		$copyInfo = $copy !== null ? @getimagesizefromstring($content) : false;
		return ['content' => $content, 'mimeType' => $copyInfo !== false ? $copyInfo['mime'] : $file->getMimeType(), 'etag' => md5($content)];
	}

	/**
	 * Get a square cutout of an image of at most {@see Constants::HEADER_IMAGE_THUMBNAIL_SIZE} pixels, or its smaller
	 * copy if this server cannot cut the image. The cutout is kept in the distributed cache.
	 *
	 * @param string $name the file name of an image
	 * @return ?array{content: string, mimeType: string, etag: string} the cutout, or null if the library has no image of this name
	 */
	public function getThumbnail(string $name): ?array {
		$preview = $this->getImage($name, true);
		if ($preview === null) {
			return null;
		}
		$focus = $this->isShipped($name) ? self::SHIPPED_FOCUS : 0.5;
		$cacheKey = $preview['etag'] . '-' . (string)$focus;
		$content = base64_decode((string)$this->thumbnailCache->get($cacheKey));
		if ($content === '') {
			$content = $this->cutThumbnail($preview['content'], $preview['mimeType'], $focus);
			if ($content === null) {
				return $preview;
			}
			$this->thumbnailCache->set($cacheKey, base64_encode($content), self::THUMBNAIL_CACHE_SECONDS);
		}
		$mimeType = $preview['mimeType'] === 'image/gif' ? 'image/png' : $preview['mimeType'];
		return ['content' => $content, 'mimeType' => $mimeType, 'etag' => md5($content)];
	}

	/**
	 * @param string $content the image to cut
	 * @param string $type its type, one of {@see Constants::HEADER_IMAGE_UPLOAD_TYPES}
	 * @param float $focus the horizontal position of the cutout, from 0 for the left edge to 1 for the right edge
	 * @return ?string the square cutout, or null if this server cannot cut the image
	 */
	private function cutThumbnail(string $content, string $type, float $focus): ?string {
		$image = @imagecreatefromstring($content);
		if ($image === false) {
			return null;
		}
		$size = min(imagesx($image), imagesy($image));
		$x = (int)((float)(imagesx($image) - $size) * $focus);
		$y = intdiv(imagesy($image) - $size, 2);
		$thumbnailSize = min($size, Constants::HEADER_IMAGE_THUMBNAIL_SIZE);
		return $this->encode($this->resample($image, $x, $y, $size, $size, $thumbnailSize, $thumbnailSize), $type);
	}

	/**
	 * Add an uploaded image to the library under its file name. JPEG and PNG images are decoded and encoded again in
	 * their format, which drops their metadata, turned as their EXIF orientation says and scaled down to
	 * {@see Constants::HEADER_IMAGE_UPLOAD_MAX_WIDTH} pixels wide; GIF and WebP images are stored as uploaded. Images of more than
	 * {@see Constants::HEADER_IMAGE_UPLOAD_MAX_PIXELS} pixels are rejected. An image wider than {@see Constants::HEADER_IMAGE_PREVIEW_WIDTH} pixels gets a copy of
	 * that width for the picker.
	 *
	 * @param string $name the file name of the uploaded image
	 * @param string $path the path of the uploaded file
	 * @return FormsLibraryImage the added image
	 * @throws \InvalidArgumentException if the name is not a usable file name or already taken, or the file is no
	 *                                   JPEG, PNG, GIF or WebP image with an extension of its type, or too large
	 */
	public function addImage(string $name, string $path): array {
		if ($name === '' || mb_strlen($name) > Constants::HEADER_IMAGE_NAME_MAX_LENGTH || str_starts_with($name, '.')
			|| preg_match('/[\/\\\\\x00-\x1f\x7f]/', $name) === 1) {
			throw new \InvalidArgumentException($this->l10n->t('The file name cannot be used.'));
		}
		$type = $this->getType($name, $path);
		if ($type === null) {
			throw new \InvalidArgumentException($this->l10n->t('Upload a JPEG, PNG, GIF or WebP image whose file name ends in the extension of its type.'));
		}
		if ($this->exists($name)) {
			throw new \InvalidArgumentException($this->l10n->t('An image named "%s" is already in the library.', [$name]));
		}
		$this->store($name, $path, $type);
		return $this->toUploadedImage($name, null);
	}

	/**
	 * Replace the file of an uploaded image, keeping its file name, title, description and hidden state. The file
	 * is checked, encoded and copied as by {@see addImage()}.
	 *
	 * @param string $name the file name of the image
	 * @param string $path the path of the uploaded file
	 * @return ?FormsLibraryImage the image, or null if the library has no uploaded image of this name
	 * @throws \InvalidArgumentException if the file is no JPEG, PNG, GIF or WebP image of the type the extension of the
	 *                                   file name stands for, or too large
	 */
	public function replaceImage(string $name, string $path): ?array {
		if ($this->isShipped($name) || $this->getUploadedFile($name) === null) {
			return null;
		}
		$type = $this->getType($name, $path);
		if ($type === null) {
			throw new \InvalidArgumentException($this->l10n->t('Upload an image of the type of "%s", with the same file extension.', [$name]));
		}
		$this->store($name, $path, $type);
		return $this->toUploadedImage($name, $this->getTexts()[$name] ?? null);
	}

	/**
	 * @param string $name the file name of an image
	 * @param string $path the path of an uploaded file
	 * @return ?string the type of the file, or null if it is no JPEG, PNG, GIF or WebP image whose type the
	 *                 extension of the file name stands for
	 */
	private function getType(string $name, string $path): ?string {
		$type = @mime_content_type($path);
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		return $type !== false && in_array($extension, Constants::HEADER_IMAGE_UPLOAD_TYPES[$type] ?? [], true) ? $type : null;
	}

	/**
	 * Store an uploaded file as an image of the library with its copy for the picker, replacing those of the same name
	 *
	 * @param string $name the file name of the image
	 * @param string $path the path of the uploaded file
	 * @param string $type its type, one of {@see Constants::HEADER_IMAGE_UPLOAD_TYPES}
	 * @throws \InvalidArgumentException if the image is too large or cannot be read
	 */
	private function store(string $name, string $path, string $type): void {
		$size = @getimagesize($path);
		if ($size === false || $size[0] * $size[1] > Constants::HEADER_IMAGE_UPLOAD_MAX_PIXELS) {
			throw new \InvalidArgumentException($this->l10n->t('The image is too large. Use an image of at most %s megapixels.', [Constants::HEADER_IMAGE_UPLOAD_MAX_PIXELS / 1_000_000]));
		}
		$content = file_get_contents($path);
		if ($content === false) {
			throw new \InvalidArgumentException($this->l10n->t('The image could not be read.'));
		}
		$image = @imagecreatefromstring($content);
		if ($type === 'image/jpeg' || $type === 'image/png') {
			if ($image === false) {
				throw new \InvalidArgumentException($this->l10n->t('The image could not be read.'));
			}
			$exif = $type === 'image/jpeg' && function_exists('exif_read_data') ? @exif_read_data($path) : false;
			$image = $this->turnUpright($image, is_array($exif) ? (int)($exif['Orientation'] ?? 1) : 1);
			$content = $this->encode($this->scaleDown($image, Constants::HEADER_IMAGE_UPLOAD_MAX_WIDTH), $type) ?? $content;
		}
		$this->putFile(self::FOLDER, $name, $content);
		$versions = $this->getVersions(true);
		$versions[$name] = substr(md5($content), 0, 8);
		$this->appConfig->setAppValueArray(self::CONFIG_KEY_VERSIONS, $versions);
		$preview = $image !== false && imagesx($image) > Constants::HEADER_IMAGE_PREVIEW_WIDTH
			? $this->encode($this->scaleDown($image, Constants::HEADER_IMAGE_PREVIEW_WIDTH), $type)
			: null;
		if ($preview !== null) {
			$this->putFile(self::PREVIEW_FOLDER, $name, $preview);
		} else {
			$this->getUploadedFile($name, self::PREVIEW_FOLDER)?->delete();
		}
	}

	/**
	 * Set the title and the description for screen readers of an uploaded image
	 *
	 * @param string $name the file name of the image
	 * @param string $title the title shown in the picker, empty for the file name without extension
	 * @param string $alt the description for screen readers that the picker prefills, empty for none
	 * @return ?FormsLibraryImage the image, or null if the library has no uploaded image of this name
	 * @throws \InvalidArgumentException if the title or the description is too long
	 */
	public function updateImage(string $name, string $title, string $alt): ?array {
		if (mb_strlen($title) > Constants::HEADER_IMAGE_TITLE_MAX_LENGTH || mb_strlen($alt) > Constants::MAX_STRING_LENGTHS['headerImageAlt']) {
			throw new \InvalidArgumentException($this->l10n->t('The title or the description is too long.'));
		}
		if ($this->isShipped($name) || $this->getUploadedFile($name) === null) {
			return null;
		}
		$texts = $this->getTexts();
		$texts[$name] = ['title' => $title, 'alt' => $alt];
		$this->appConfig->setAppValueArray(self::CONFIG_KEY_TEXTS, $texts);
		return $this->toUploadedImage($name, $texts[$name]);
	}

	/**
	 * Delete an uploaded image with its copy, title, description and hidden state, and take it off the forms showing it
	 *
	 * @param string $name the file name of the image
	 * @return bool whether an uploaded image of this name was deleted
	 */
	public function deleteImage(string $name): bool {
		$file = $this->getUploadedFile($name);
		if ($file === null) {
			return false;
		}
		$file->delete();
		$this->getUploadedFile($name, self::PREVIEW_FOLDER)?->delete();
		$texts = $this->getTexts();
		if (array_key_exists($name, $texts)) {
			unset($texts[$name]);
			$this->appConfig->setAppValueArray(self::CONFIG_KEY_TEXTS, $texts);
		}
		$hidden = $this->getHiddenNames();
		if (in_array($name, $hidden, true)) {
			$this->appConfig->setAppValueArray(Constants::CONFIG_KEY_HIDDENHEADERIMAGES, array_values(array_diff($hidden, [$name])));
		}
		$versions = $this->getVersions(true);
		if (array_key_exists($name, $versions)) {
			unset($versions[$name]);
			$this->appConfig->setAppValueArray(self::CONFIG_KEY_VERSIONS, $versions);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('forms_v2_forms')
			->set('header_image_json', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($this->showsImage($qb, $name));
		$qb->executeStatement();
		return true;
	}

	/**
	 * @param bool $includeHidden whether to give the versions of the images an admin hid as well
	 * @return array<string, string> the version of the file of each uploaded image by its file name, new whenever the
	 *                               file is replaced
	 */
	public function getVersions(bool $includeHidden = false): array {
		$versions = array_filter($this->appConfig->getAppValueArray(self::CONFIG_KEY_VERSIONS, []), fn ($version, $name): bool => is_string($name) && is_string($version), ARRAY_FILTER_USE_BOTH);
		return $includeHidden ? $versions : array_diff_key($versions, array_flip($this->getHiddenNames()));
	}

	/**
	 * @param string $name the file name of an image of the library
	 * @return int how many forms, also those in the trash, show the image as header image
	 */
	public function countForms(string $name): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from('forms_v2_forms')
			->where($this->showsImage($qb, $name));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * @return bool whether the picker offers the shipped images, which an admin can turn off all at once, also those
	 *              of later versions
	 */
	/**
	 * @param IQueryBuilder $qb the query to add the condition to
	 * @param string $name the file name of an image of the library
	 * @return string the condition that a form shows the image as header image
	 */
	private function showsImage(IQueryBuilder $qb, string $name): string {
		return $qb->expr()->like('header_image_json', $qb->createNamedParameter(
			'%' . $this->db->escapeLikeParameter('"library":' . json_encode($name, JSON_THROW_ON_ERROR)) . '%',
		));
	}

	private function allowsShipped(): bool {
		return $this->appConfig->getAppValueBool(Constants::CONFIG_KEY_ALLOWSHIPPEDHEADERIMAGES, true);
	}

	/**
	 * @return list<string> the file names of the images an admin hid from the picker
	 */
	private function getHiddenNames(): array {
		return array_values(array_filter($this->appConfig->getAppValueArray(Constants::CONFIG_KEY_HIDDENHEADERIMAGES, []), 'is_string'));
	}

	/**
	 * @return array<string, array{title: string, alt: string}> the title and the description of the uploaded images that have them, by file name
	 */
	private function getTexts(): array {
		$texts = [];
		foreach ($this->appConfig->getAppValueArray(self::CONFIG_KEY_TEXTS, []) as $name => $text) {
			if (is_string($name) && is_array($text)) {
				$texts[$name] = ['title' => (string)($text['title'] ?? ''), 'alt' => (string)($text['alt'] ?? '')];
			}
		}
		return $texts;
	}

	/**
	 * @param string $name the file name of an uploaded image
	 * @param ?array{title: string, alt: string} $text its title and description, if set
	 * @return FormsLibraryImage
	 */
	private function toUploadedImage(string $name, ?array $text): array {
		$title = $text['title'] ?? '';
		return [
			'name' => $name,
			'title' => $title !== '' ? $title : pathinfo($name, PATHINFO_FILENAME),
			'alt' => $text['alt'] ?? '',
			'shipped' => false,
		];
	}

	/**
	 * @param \GdImage $image an image
	 * @param int $orientation its EXIF orientation, 1 to 8
	 * @return \GdImage the image turned upright
	 */
	private function turnUpright(\GdImage $image, int $orientation): \GdImage {
		$angle = [3 => 180, 5 => -90, 6 => -90, 7 => 90, 8 => 90][$orientation] ?? 0;
		if ($angle !== 0) {
			$rotated = imagerotate($image, $angle, 0);
			$image = $rotated === false ? $image : $rotated;
		}
		if (in_array($orientation, [2, 5, 7], true)) {
			imageflip($image, IMG_FLIP_HORIZONTAL);
		} elseif ($orientation === 4) {
			imageflip($image, IMG_FLIP_VERTICAL);
		}
		return $image;
	}

	/**
	 * @param \GdImage $image an image
	 * @param int $width the largest width
	 * @return \GdImage the image, scaled down to the width if it is wider
	 */
	private function scaleDown(\GdImage $image, int $width): \GdImage {
		if (imagesx($image) <= $width) {
			return $image;
		}
		return $this->resample($image, 0, 0, imagesx($image), imagesy($image), $width, max(1, intdiv(imagesy($image) * $width, imagesx($image))));
	}

	/**
	 * @param \GdImage $image an image
	 * @param int $x the left edge of the area to copy
	 * @param int $y the top edge of the area to copy
	 * @param int $sourceWidth the width of the area to copy
	 * @param int $sourceHeight the height of the area to copy
	 * @param int $width the width of the copy
	 * @param int $height the height of the copy
	 * @return \GdImage the area of the image in the new size, as transparent as in the image
	 */
	private function resample(\GdImage $image, int $x, int $y, int $sourceWidth, int $sourceHeight, int $width, int $height): \GdImage {
		$copy = imagecreatetruecolor($width, $height);
		if ($copy === false) {
			return $image;
		}
		imagealphablending($copy, false);
		imagesavealpha($copy, true);
		imagecopyresampled($copy, $image, 0, 0, $x, $y, $width, $height, $sourceWidth, $sourceHeight);
		return $copy;
	}

	/**
	 * @param \GdImage $image an image
	 * @param string $type the type to encode it in, one of {@see Constants::HEADER_IMAGE_UPLOAD_TYPES}
	 * @return ?string the encoded image, or null if this server cannot encode the type. A GIF becomes a PNG of its
	 *                 first frame, which can be partly transparent
	 */
	private function encode(\GdImage $image, string $type): ?string {
		ob_start();
		$encoded = match ($type) {
			'image/png', 'image/gif' => imagealphablending($image, false) && imagesavealpha($image, true) && imagepng($image),
			'image/jpeg' => imagejpeg($image, null, Constants::HEADER_IMAGE_UPLOAD_JPEG_QUALITY),
			'image/webp' => function_exists('imagewebp') && imagewebp($image),
			default => false,
		};
		$content = (string)ob_get_clean();
		return $encoded && $content !== '' ? $content : null;
	}

	private function getFolder(string $folder): ?ISimpleFolder {
		try {
			return $this->appData->getFolder($folder);
		} catch (NotFoundException) {
			return null;
		}
	}

	private function getOrCreateFolder(string $folder): ISimpleFolder {
		return $this->getFolder($folder) ?? $this->appData->newFolder($folder);
	}

	private function putFile(string $folder, string $name, string $content): void {
		$file = $this->getUploadedFile($name, $folder);
		if ($file !== null) {
			$file->putContent($content);
		} else {
			$this->getOrCreateFolder($folder)->newFile($name, $content);
		}
	}

	private function getUploadedFile(string $name, string $folder = self::FOLDER): ?ISimpleFile {
		if ($name === '' || mb_strlen($name) > Constants::HEADER_IMAGE_NAME_MAX_LENGTH || str_contains($name, '/') || str_contains($name, '\\') || str_starts_with($name, '.')) {
			return null;
		}
		try {
			return $this->getFolder($folder)?->getFile($name);
		} catch (NotFoundException) {
			return null;
		}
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
