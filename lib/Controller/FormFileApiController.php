<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Controller;

use OCA\Forms\Constants;
use OCA\Forms\Exception\InvalidFormFileException;
use OCA\Forms\ResponseDefinitions;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormFileService;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\CORS;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Exports a form to a form file and creates a form from one
 *
 * @psalm-import-type FormsImportedForm from ResponseDefinitions
 */
class FormFileApiController extends OCSController {
	private readonly string $userId;

	public function __construct(
		string $appName,
		IRequest $request,
		IUserSession $userSession,
		private readonly FormFileService $formFileService,
		private readonly FormsService $formsService,
		private readonly ConfigService $configService,
	) {
		parent::__construct($appName, $request);
		$this->userId = $userSession->getUser()?->getUID() ?? '';
	}

	/**
	 * Export a form to a form file: its questions and settings, without responses and shares
	 *
	 * An optional part is only in the file if it is requested here and has content.
	 *
	 * @param int $formId the form id
	 * @param bool $confirmationMail (optional) Whether the file contains the confirmation mail. Defaults to `false`
	 * @param bool $datesAndAccess (optional) Whether the file contains the opening and expiration date and the access of all users. Defaults to `false`
	 * @param bool $labels (optional) Whether the file contains the names of the labels the current user gave the form. Defaults to `false`
	 * @return DataDownloadResponse<Http::STATUS_OK, 'application/json', array{}>
	 * @throws OCSForbiddenException The current user has no permission to edit the form
	 * @throws OCSNotFoundException Could not find form, or it is in the trash
	 *
	 * 200: the form file
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'GET', url: '/api/v3/forms/{formId}/export')]
	public function exportForm(int $formId, bool $confirmationMail = false, bool $datesAndAccess = false, bool $labels = false): DataDownloadResponse {
		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_EDIT);

		return new DataDownloadResponse(
			$this->formFileService->export($form, $this->userId, $confirmationMail, $datesAndAccess, $labels),
			$this->formFileService->getFileName($form),
			'application/json',
		);
	}

	/**
	 * Create a form from a form file
	 *
	 * An optional part is only applied if it is in the file and requested here; otherwise the form gets the settings of a new form.
	 *
	 * @param string $content the content of the form file, at most 5 MB
	 * @param bool $confirmationMail (optional) Whether to apply the confirmation mail. Defaults to `false`
	 * @param bool $datesAndAccess (optional) Whether to apply the opening and expiration date and the access of all users. Defaults to `false`
	 * @param bool $labels (optional) Whether to give the form the labels in the file, creating the ones the current user does not have. Defaults to `false`
	 * @return DataResponse<Http::STATUS_CREATED, FormsImportedForm, array{}>
	 * @throws OCSBadRequestException The content is no form file, is invalid or too large, or was exported by a newer version of Forms
	 * @throws OCSForbiddenException The user is not allowed to create forms
	 *
	 * 201: the created form, the ids of the labels it got, the keys in the file that were left out, and the labels that were skipped
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v3/forms/import')]
	public function importForm(string $content, bool $confirmationMail = false, bool $datesAndAccess = false, bool $labels = false): DataResponse {
		if (!$this->configService->canCreateForms()) {
			throw new OCSForbiddenException('This user is not allowed to create Forms.');
		}

		try {
			$imported = $this->formFileService->import($content, $this->userId, $confirmationMail, $datesAndAccess, $labels);
		} catch (InvalidFormFileException $e) {
			throw new OCSBadRequestException($e->getMessage(), $e);
		}

		return new DataResponse(['form' => $this->formsService->getForm($imported['form'])] + $imported, Http::STATUS_CREATED);
	}
}
