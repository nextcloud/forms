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
 */
class Share extends Entity {
	protected int $formId = 0;
	protected ?int $shareType = null;
	protected ?string $shareWith = null;
	protected ?string $permissionsJson = null;

	/**
	 * Option constructor.
	 */
	public function __construct() {
		$this->addType('formId', 'integer');
		$this->addType('shareType', 'integer');
		$this->addType('shareWith', 'string');
		$this->addType('permissionsJson', 'string');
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
	 * @return array{
	 *   id: int,
	 *   formId: int,
	 *   shareType: int,
	 *   shareWith: string,
	 *   permissions: list<FormsPermission>,
	 * }
	 */
	public function read(): array {
		return [
			'id' => $this->getId(),
			'formId' => $this->getFormId(),
			'shareType' => (int)$this->getShareType(),
			'shareWith' => $this->getShareWith(),
			'permissions' => $this->getPermissions(),
		];
	}
}
