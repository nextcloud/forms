<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Controller;

use OCA\Forms\ResponseDefinitions;
use OCA\Forms\Service\HeaderImageService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\CORS;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * The library of header images that editors pick from
 *
 * @psalm-import-type FormsLibraryImage from ResponseDefinitions
 */
class HeaderImageApiController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly HeaderImageService $headerImageService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List the images of the header image library; a form stores one as `headerImage.library` with its file name, and
	 * `/index.php/apps/forms/header-images/{name}` serves it without login
	 *
	 * @return DataResponse<Http::STATUS_OK, list<FormsLibraryImage>, array{}>
	 *
	 * 200: the images in the order of the picker
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[ApiRoute(verb: 'GET', url: '/api/v3/header-images')]
	public function getHeaderImages(): DataResponse {
		return new DataResponse($this->headerImageService->getImages());
	}
}
