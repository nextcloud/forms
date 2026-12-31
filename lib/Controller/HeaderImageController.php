<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Controller;

use OCA\Forms\Service\HeaderImageService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\IRequest;

/**
 * Serves the images of the header image library to the app, share links and embedded forms
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class HeaderImageController extends Controller {
	public const CACHE_SECONDS = 86400;

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly HeaderImageService $headerImageService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Serve an image of the header image library, cached for a day and revalidated by its ETag
	 *
	 * @param string $name the file name of the image
	 * @return DataDisplayResponse<Http::STATUS_OK, array{'Content-Type': string}>|NotFoundResponse<Http::STATUS_NOT_FOUND, array{}> the image, or 404 if the library has none of this name
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'forms_header_image')]
	#[UserRateLimit(limit: 300, period: 60)]
	#[AnonRateLimit(limit: 300, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/header-images/{name}')]
	public function getHeaderImage(string $name): DataDisplayResponse|NotFoundResponse {
		return $this->serve($this->headerImageService->getImage($name));
	}

	/**
	 * Serve the smaller copy of an image of the header image library that the picker shows, cached for a day and
	 * revalidated by its ETag
	 *
	 * @param string $name the file name of the image
	 * @return DataDisplayResponse<Http::STATUS_OK, array{'Content-Type': string}>|NotFoundResponse<Http::STATUS_NOT_FOUND, array{}> the copy, or 404 if the library has no image of this name
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'forms_header_image')]
	#[UserRateLimit(limit: 300, period: 60)]
	#[AnonRateLimit(limit: 300, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/header-images/{name}/preview')]
	public function getHeaderImagePreview(string $name): DataDisplayResponse|NotFoundResponse {
		return $this->serve($this->headerImageService->getImage($name, true));
	}

	/**
	 * Serve a square cutout of an image of the header image library, cached for a day and revalidated by its ETag
	 *
	 * @param string $name the file name of the image
	 * @return DataDisplayResponse<Http::STATUS_OK, array{'Content-Type': string}>|NotFoundResponse<Http::STATUS_NOT_FOUND, array{}> the cutout, or 404 if the library has no image of this name
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'forms_header_image')]
	#[UserRateLimit(limit: 300, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/header-images/{name}/thumbnail')]
	public function getHeaderImageThumbnail(string $name): DataDisplayResponse|NotFoundResponse {
		return $this->serve($this->headerImageService->getThumbnail($name));
	}

	/**
	 * @param ?array{content: string, mimeType: string, etag: string} $image the image to serve, or null for none
	 * @return DataDisplayResponse<Http::STATUS_OK, array{'Content-Type': string}>|NotFoundResponse<Http::STATUS_NOT_FOUND, array{}>
	 */
	private function serve(?array $image): DataDisplayResponse|NotFoundResponse {
		if ($image === null) {
			$response = new NotFoundResponse();
			$response->throttle();
			return $response;
		}
		$response = new DataDisplayResponse($image['content'], Http::STATUS_OK, ['Content-Type' => $image['mimeType']]);
		$response->cacheFor(self::CACHE_SECONDS, true);
		$response->setETag($image['etag']);
		return $response;
	}
}
