<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Controller;

use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
use OCA\Forms\ResponseDefinitions;
use OCA\Forms\Service\HeaderImageService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\CORS;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The library of header images that editors pick from and admins extend
 *
 * @psalm-import-type FormsLibraryImage from ResponseDefinitions
 */
class HeaderImageApiController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly HeaderImageService $headerImageService,
		private readonly IL10N $l10n,
		private readonly AuditLogger $auditLogger,
		private readonly IGroupManager $groupManager,
		private readonly IUserSession $userSession,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List the images of the header image library; a form stores one as `headerImage.library` with its file name, and
	 * `/index.php/apps/forms/header-images/{name}` serves it without login
	 *
	 * @param bool $includeHidden whether to list the images an admin hid from the picker as well, and the shipped images
	 *                            while an admin turned them all off; only for admins
	 * @return DataResponse<Http::STATUS_OK, list<FormsLibraryImage>, array{}>
	 *
	 * 200: the uploaded images by name, then the shipped images in the order of the picker
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[ApiRoute(verb: 'GET', url: '/api/v3/header-images')]
	public function getHeaderImages(bool $includeHidden = false): DataResponse {
		$user = $this->userSession->getUser();
		$isAdmin = $user !== null && $this->groupManager->isAdmin($user->getUID());
		return new DataResponse($this->headerImageService->getImages($includeHidden && $isAdmin));
	}

	/**
	 * Add an image to the header image library, uploaded as `image`. JPEG and PNG images are encoded again without
	 * their metadata and scaled down to 4096 pixels wide; GIF and WebP images are stored as uploaded. The picker shows
	 * a copy of 800 pixels wide of wider images.
	 *
	 * @return DataResponse<Http::STATUS_CREATED, FormsLibraryImage, array{}>
	 * @throws OCSBadRequestException No image was uploaded, or it is no JPEG, PNG, GIF or WebP image whose file name ends in the extension of its type, or its file name cannot be used or is already taken
	 *
	 * 201: the added image
	 */
	#[ApiRoute(verb: 'POST', url: '/api/v3/header-images')]
	public function uploadHeaderImage(): DataResponse {
		$upload = $this->request->getUploadedFile('image');
		if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
			|| !is_string($upload['tmp_name'] ?? null) || !is_string($upload['name'] ?? null)) {
			throw new OCSBadRequestException($this->l10n->t('No image was uploaded.'));
		}
		try {
			$image = $this->headerImageService->addImage($upload['name'], $upload['tmp_name']);
		} catch (\InvalidArgumentException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
		$this->auditLogger->log(Operation::HeaderImageUploaded, 'Header image "%s" was added to the library', [
			'name' => $image['name'],
		]);
		return new DataResponse($image, Http::STATUS_CREATED);
	}

	/**
	 * Replace the file of an uploaded image of the header image library, uploaded as `image`, keeping its file name,
	 * title, description and hidden state; forms showing it show the new file from then on. The file is checked,
	 * encoded and copied as an added image.
	 *
	 * @param string $name the file name of the image
	 * @return DataResponse<Http::STATUS_OK, FormsLibraryImage, array{}>
	 * @throws OCSBadRequestException No image was uploaded, or it is no JPEG, PNG, GIF or WebP image of the type the extension of the file name stands for
	 * @throws OCSNotFoundException The library has no uploaded image of this name
	 *
	 * 200: the image
	 */
	#[ApiRoute(verb: 'POST', url: '/api/v3/header-images/{name}')]
	public function replaceHeaderImage(string $name): DataResponse {
		$upload = $this->request->getUploadedFile('image');
		if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null)) {
			throw new OCSBadRequestException($this->l10n->t('No image was uploaded.'));
		}
		try {
			$image = $this->headerImageService->replaceImage($name, $upload['tmp_name']);
		} catch (\InvalidArgumentException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
		if ($image === null) {
			throw new OCSNotFoundException('Header image not found');
		}
		$this->auditLogger->log(Operation::HeaderImageReplaced, 'The file of header image "%s" was replaced', [
			'name' => $name,
		]);
		return new DataResponse($image);
	}

	/**
	 * Set the title and the description for screen readers of an uploaded image of the header image library
	 *
	 * @param string $name the file name of the image
	 * @param string $title the title shown in the picker, at most 200 characters; empty for the file name without extension
	 * @param string $alt the description for screen readers that the picker prefills, at most 1024 characters; empty for none
	 * @return DataResponse<Http::STATUS_OK, FormsLibraryImage, array{}>
	 * @throws OCSBadRequestException The title or the description is too long
	 * @throws OCSNotFoundException The library has no uploaded image of this name
	 *
	 * 200: the image
	 */
	#[ApiRoute(verb: 'PATCH', url: '/api/v3/header-images/{name}')]
	public function updateHeaderImage(string $name, string $title = '', string $alt = ''): DataResponse {
		try {
			$image = $this->headerImageService->updateImage($name, $title, $alt);
		} catch (\InvalidArgumentException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
		if ($image === null) {
			throw new OCSNotFoundException('Header image not found');
		}
		return new DataResponse($image);
	}

	/**
	 * Count the forms, also those in the trash, that show an image of the library as header image
	 *
	 * @param string $name the file name of the image
	 * @return DataResponse<Http::STATUS_OK, array{forms: int}, array{}>
	 * @throws OCSNotFoundException The library has no image of this name
	 *
	 * 200: the number of forms
	 */
	#[ApiRoute(verb: 'GET', url: '/api/v3/header-images/{name}/usage')]
	public function getHeaderImageUsage(string $name): DataResponse {
		if (!$this->headerImageService->exists($name)) {
			throw new OCSNotFoundException('Header image not found');
		}
		return new DataResponse(['forms' => $this->headerImageService->countForms($name)]);
	}

	/**
	 * Delete an uploaded image of the header image library; forms showing it show no header image from then on.
	 * Shipped images cannot be deleted, only hidden from the picker.
	 *
	 * @param string $name the file name of the image
	 * @return DataResponse<Http::STATUS_OK, string, array{}>
	 * @throws OCSBadRequestException The image is shipped with Forms
	 * @throws OCSNotFoundException The library has no image of this name
	 *
	 * 200: the file name of the deleted image
	 */
	#[ApiRoute(verb: 'DELETE', url: '/api/v3/header-images/{name}')]
	public function deleteHeaderImage(string $name): DataResponse {
		if ($this->headerImageService->isShipped($name)) {
			throw new OCSBadRequestException('Shipped header images can only be hidden');
		}
		$forms = $this->headerImageService->countForms($name);
		if (!$this->headerImageService->deleteImage($name)) {
			throw new OCSNotFoundException('Header image not found');
		}
		$this->auditLogger->log(Operation::HeaderImageDeleted, 'Header image "%s" was deleted from the library and removed from %s forms', [
			'name' => $name,
			'forms' => $forms,
		]);
		return new DataResponse($name);
	}
}
