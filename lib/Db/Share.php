<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCA\Forms\Constants;
use OCA\Forms\ResponseDefinitions;
use OCP\AppFramework\Db\Entity;

/**
 * @psalm-import-type FormsPermission from ResponseDefinitions
 * @method int getFormId()
 * @method void setFormId(integer $value)
 * @method int getShareType()
 * @method void setShareType(integer $value)
 * @method string getShareWith()
 * @method void setShareWith(string $value)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $value)
 * @method ?string getReadOnlyAnswersJson()
 * @method void setReadOnlyAnswersJson(?string $value)
 */
class Share extends Entity {
	protected int $formId = 0;
	protected ?int $shareType = null;
	protected ?string $shareWith = null;
	protected ?string $permissionsJson = null;
	protected ?string $createdBy = null;
	protected ?string $readOnlyAnswersJson = null;

	/**
	 * Option constructor.
	 */
	public function __construct() {
		$this->addType('formId', 'integer');
		$this->addType('shareType', 'integer');
		$this->addType('shareWith', 'string');
		$this->addType('permissionsJson', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('readOnlyAnswersJson', 'string');
	}

	/**
	 * @return list<FormsPermission>
	 */
	public function getPermissions(): array {
		// Fallback to submit permission
		$permissions = json_decode($this->getPermissionsJson() ?: 'null', true);
		return is_array($permissions) ? array_values($permissions) : [ Constants::PERMISSION_SUBMIT ];
	}

	/**
	 * @param array<FormsPermission> $permissions
	 */
	public function setPermissions(array $permissions): void {
		$this->setPermissionsJson(
			// Make sure to only encode array values as the indices might be non consecutively so it would be encoded as a json object
			json_encode(array_values($permissions))
		);
	}

	/**
	 * The answers respondents cannot change, by question id and in the format of a submission
	 *
	 * @return array<array>
	 */
	public function getReadOnlyAnswers(): array {
		$answers = json_decode($this->getReadOnlyAnswersJson() ?: 'null', true);
		return is_array($answers) ? $answers : [];
	}

	/**
	 * @param array<array> $answers the answers by question id, empty for none
	 */
	public function setReadOnlyAnswers(array $answers): void {
		$this->setReadOnlyAnswersJson($answers === [] ? null : json_encode($answers, JSON_THROW_ON_ERROR));
	}

	/**
	 * @return array{
	 *   id: int,
	 *   formId: int,
	 *   shareType: int,
	 *   shareWith: string,
	 *   permissions: list<FormsPermission>,
	 *   createdBy: ?string,
	 *   readOnlyAnswers: array<array>|null,
	 * }
	 */
	public function read(): array {
		return [
			'id' => $this->getId(),
			'formId' => $this->getFormId(),
			'shareType' => (int)$this->getShareType(),
			'shareWith' => $this->getShareWith(),
			'permissions' => $this->getPermissions(),
			'createdBy' => $this->getCreatedBy(),
			'readOnlyAnswers' => $this->getReadOnlyAnswers() ?: null,
		];
	}
}
