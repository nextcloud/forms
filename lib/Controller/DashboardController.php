<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\NotFoundResponse;

/**
 * Serves the icons of the items in the dashboard widgets
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class DashboardController extends Controller {
	private const CACHE_SECONDS = 86400;
	private const ICON_PATH = __DIR__ . '/../../img/forms-dark.svg';

	/**
	 * Serve the app icon in a colour on a light shade of it, for forms without header image
	 *
	 * @param string $color the colour as three or six hexadecimal digits
	 * @return DataDisplayResponse<Http::STATUS_OK, array{'Content-Type': string}>|NotFoundResponse<Http::STATUS_NOT_FOUND, array{}> the icon, or 404 for anything but a colour
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/dashboard-icons/{color}')]
	public function getIcon(string $color): DataDisplayResponse|NotFoundResponse {
		if (preg_match('/^([0-9a-f]{3}){1,2}$/iD', $color) !== 1) {
			return new NotFoundResponse();
		}
		$icon = str_replace('<svg ', '<svg x="8" y="8" fill="#' . $color . '" ', (string)file_get_contents(self::ICON_PATH));
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" width="36" height="36" viewBox="0 0 36 36">'
			. '<rect width="36" height="36" fill="#' . $color . '" fill-opacity=".1"/>' . $icon . '</svg>';
		$response = new DataDisplayResponse($svg, Http::STATUS_OK, ['Content-Type' => 'image/svg+xml']);
		$response->cacheFor(self::CACHE_SECONDS);
		return $response;
	}
}
