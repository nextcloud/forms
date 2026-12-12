<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Controller;

use OCA\Forms\Constants;
use OCA\Forms\Db\FormLabelMapper;
use OCA\Forms\Db\Label;
use OCA\Forms\Db\LabelMapper;
use OCA\Forms\ResponseDefinitions;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\CORS;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\DB\Exception;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Personal labels that group forms in the navigation of the current user
 *
 * @psalm-import-type FormsLabel from ResponseDefinitions
 */
class LabelApiController extends OCSController {
	private readonly string $userId;

	public function __construct(
		string $appName,
		IRequest $request,
		IUserSession $userSession,
		private readonly LabelMapper $labelMapper,
		private readonly FormLabelMapper $formLabelMapper,
		private readonly FormsService $formsService,
	) {
		parent::__construct($appName, $request);
		$this->userId = $userSession->getUser()?->getUID() ?? '';
	}

	/**
	 * List the labels and built-in navigation sections of the current user in their order
	 *
	 * @return DataResponse<Http::STATUS_OK, list<FormsLabel>, array{}>
	 *
	 * 200: the labels
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[ApiRoute(verb: 'GET', url: '/api/v3/labels')]
	public function getLabels(): DataResponse {
		return new DataResponse($this->readLabels($this->labelMapper->findOrCreateByUser($this->userId)));
	}

	/**
	 * Create a label of the current user, placed after their last label, or after Favorites for the first one
	 *
	 * @param string $name the name of the label
	 * @return DataResponse<Http::STATUS_CREATED, FormsLabel, array{}>
	 * @throws OCSBadRequestException The name is empty, too long or already used, or the user has the most labels allowed
	 *
	 * 201: the created label
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[ApiRoute(verb: 'POST', url: '/api/v3/labels')]
	public function createLabel(string $name): DataResponse {
		$sections = $this->labelMapper->findOrCreateByUser($this->userId);
		$labels = array_filter($sections, fn (Label $label) => $label->isCustom());
		if (count($labels) >= Constants::MAX_LABELS_PER_USER) {
			throw new OCSBadRequestException('Too many labels');
		}

		$label = new Label();
		$label->setUserId($this->userId);
		$label->setName($this->checkName($name, $labels));
		$anchors = $labels !== [] ? $labels : array_filter($sections, fn (Label $label) => $label->getType() === Constants::LABEL_TYPE_FAVORITES);
		$sortOrder = max(array_map(fn (Label $label) => $label->getSortOrder(), $anchors !== [] ? $anchors : $sections)) + 1;
		$label->setSortOrder($sortOrder);

		return new DataResponse($this->saveLabel($label, true)->read(), Http::STATUS_CREATED);
	}

	/**
	 * Rename a label of the current user
	 *
	 * @param int $labelId the label id
	 * @param string $name the new name of the label
	 * @return DataResponse<Http::STATUS_OK, FormsLabel, array{}>
	 * @throws OCSBadRequestException The name is empty, too long or used by another label, or the label is a built-in section
	 * @throws OCSNotFoundException Label not found
	 *
	 * 200: the renamed label
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[ApiRoute(verb: 'PATCH', url: '/api/v3/labels/{labelId}', requirements: ['labelId' => '\d+'])]
	public function updateLabel(int $labelId, string $name): DataResponse {
		$label = $this->findCustomLabel($labelId);
		$otherLabels = array_filter(
			$this->labelMapper->findByUser($this->userId),
			fn (Label $other) => $other->isCustom() && $other->getId() !== $label->getId(),
		);
		$label->setName($this->checkName($name, $otherLabels));

		return new DataResponse($this->saveLabel($label, false)->read());
	}

	/**
	 * Delete a label of the current user and take it off all forms
	 *
	 * @param int $labelId the label id
	 * @return DataResponse<Http::STATUS_OK, int, array{}>
	 * @throws OCSBadRequestException The label is a built-in section
	 * @throws OCSNotFoundException Label not found
	 *
	 * 200: the id of the deleted label
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[ApiRoute(verb: 'DELETE', url: '/api/v3/labels/{labelId}', requirements: ['labelId' => '\d+'])]
	public function deleteLabel(int $labelId): DataResponse {
		$label = $this->findCustomLabel($labelId);
		$this->formLabelMapper->deleteByLabel($label->getId());
		$this->labelMapper->delete($label);

		return new DataResponse($labelId);
	}

	/**
	 * Collapse or expand the section of a label or a built-in section of the current user
	 *
	 * @param int $labelId the label id
	 * @param bool $collapsed whether the section is collapsed
	 * @return DataResponse<Http::STATUS_OK, FormsLabel, array{}>
	 * @throws OCSNotFoundException Label not found
	 *
	 * 200: the changed label
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[ApiRoute(verb: 'PUT', url: '/api/v3/labels/{labelId}/collapsed', requirements: ['labelId' => '\d+'])]
	public function setLabelCollapsed(int $labelId, bool $collapsed): DataResponse {
		$label = $this->findLabel($labelId);
		if ($label->getCollapsed() !== $collapsed) {
			$label->setCollapsed($collapsed);
			$this->labelMapper->update($label);
		}

		return new DataResponse($label->read());
	}

	/**
	 * Change the order of the labels and built-in navigation sections of the current user
	 *
	 * @param list<int> $labelIds the label ids in their new order; labels left out keep their order after the listed ones
	 * @return DataResponse<Http::STATUS_OK, list<FormsLabel>, array{}>
	 *
	 * 200: the labels in their new order
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[ApiRoute(verb: 'PUT', url: '/api/v3/labels/order')]
	public function reorderLabels(array $labelIds): DataResponse {
		$unlisted = [];
		foreach ($this->labelMapper->findByUser($this->userId) as $label) {
			$unlisted[$label->getId()] = $label;
		}
		$ordered = [];
		foreach ($this->toIds($labelIds) as $labelId) {
			if (isset($unlisted[$labelId])) {
				$ordered[] = $unlisted[$labelId];
				unset($unlisted[$labelId]);
			}
		}
		$ordered = [...$ordered, ...array_values($unlisted)];

		$this->labelMapper->saveOrder($ordered);

		return new DataResponse($this->readLabels($ordered));
	}

	/**
	 * Replace the labels the current user gave to a form
	 *
	 * @param int $formId the form id
	 * @param list<int> $labelIds ids of the user's labels; ids of unknown labels are left out
	 * @return DataResponse<Http::STATUS_OK, list<int>, array{}>
	 * @throws OCSBadRequestException More labels than allowed on one form
	 * @throws OCSForbiddenException User has no access to the form, or it is not listed in the user's navigation
	 * @throws OCSNotFoundException Form not found
	 *
	 * 200: the ids of the labels the form has now
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'PUT', url: '/api/v3/forms/{formId}/labels')]
	public function setFormLabels(int $formId, array $labelIds): DataResponse {
		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_SUBMIT);
		if (!$this->formsService->isFormListed($form)) {
			throw new OCSForbiddenException('The form is not listed for the user');
		}

		$ownedIds = array_map(
			fn (Label $label) => $label->getId(),
			array_filter($this->labelMapper->findByUser($this->userId), fn (Label $label) => $label->isCustom()),
		);
		$validIds = array_values(array_intersect(array_unique($this->toIds($labelIds)), $ownedIds));
		if (count($validIds) > Constants::MAX_LABELS_PER_FORM) {
			throw new OCSBadRequestException('Too many labels on this form');
		}
		sort($validIds);

		$this->formLabelMapper->setLabels($this->userId, $form->getId(), $validIds);

		return new DataResponse($validIds);
	}

	/**
	 * @throws OCSNotFoundException
	 */
	private function findLabel(int $labelId): Label {
		try {
			return $this->labelMapper->findByIdAndUser($labelId, $this->userId);
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException('Label not found');
		}
	}

	/**
	 * @throws OCSBadRequestException the label is a built-in section
	 * @throws OCSNotFoundException
	 */
	private function findCustomLabel(int $labelId): Label {
		$label = $this->findLabel($labelId);
		if (!$label->isCustom()) {
			throw new OCSBadRequestException('Built-in sections cannot be changed');
		}
		return $label;
	}

	/**
	 * @param array<Label> $otherLabels the user's labels the name must differ from
	 * @return string the trimmed name
	 * @throws OCSBadRequestException
	 */
	private function checkName(string $name, array $otherLabels): string {
		$name = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $name) ?? '';
		if ($name === '' || mb_strlen($name) > Constants::MAX_STRING_LENGTHS['labelName']) {
			throw new OCSBadRequestException('Invalid label name');
		}
		foreach ($otherLabels as $other) {
			if (mb_strtolower($other->getName()) === mb_strtolower($name)) {
				throw new OCSBadRequestException('Label name already used');
			}
		}
		return $name;
	}

	/**
	 * @throws OCSBadRequestException a label of the user got the same name meanwhile
	 */
	private function saveLabel(Label $label, bool $new): Label {
		try {
			return $new ? $this->labelMapper->insertAt($label) : $this->labelMapper->update($label);
		} catch (Exception $e) {
			if ($e->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new OCSBadRequestException('Label name already used');
			}
			throw $e;
		}
	}

	/**
	 * @param array<mixed> $ids
	 * @return list<int> the integer ids, in their order
	 */
	private function toIds(array $ids): array {
		return array_values(array_map(intval(...), array_filter(
			$ids,
			fn (mixed $id) => is_int($id) || (is_string($id) && ctype_digit($id)),
		)));
	}

	/**
	 * @param list<Label> $labels
	 * @return list<FormsLabel>
	 */
	private function readLabels(array $labels): array {
		return array_map(fn (Label $label) => $label->read(), $labels);
	}
}
