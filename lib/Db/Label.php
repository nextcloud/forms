<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCA\Forms\ResponseDefinitions;
use OCP\AppFramework\Db\Entity;

/**
 * A label a user created to group forms in the navigation
 *
 * @method string getUserId()
 * @method void setUserId(string $value)
 * @method string getName()
 * @method void setName(string $value)
 * @method int getSortOrder()
 * @method void setSortOrder(int $value)
 *
 * @psalm-import-type FormsLabel from ResponseDefinitions
 */
class Label extends Entity {
	protected ?string $userId = null;
	protected ?string $name = null;
	protected ?int $sortOrder = null;

	public function __construct() {
		$this->addType('userId', 'string');
		$this->addType('name', 'string');
		$this->addType('sortOrder', 'integer');
	}

	/**
	 * @return FormsLabel
	 */
	public function read(): array {
		return [
			'id' => $this->getId(),
			'name' => $this->getName(),
		];
	}
}
