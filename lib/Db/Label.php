<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCA\Forms\Constants;
use OCA\Forms\ResponseDefinitions;
use OCP\AppFramework\Db\Entity;

/**
 * A label a user created to group forms in the navigation, or the position of a built-in section
 *
 * @method string getUserId()
 * @method void setUserId(string $value)
 * @method string getName()
 * @method void setName(string $value)
 * @method int getSortOrder()
 * @method void setSortOrder(int $value)
 * @method 'custom'|'favorites'|'owned'|'shared' getType()
 * @method void setType(string $value)
 * @method bool getCollapsed()
 * @method void setCollapsed(bool $value)
 *
 * @psalm-import-type FormsLabel from ResponseDefinitions
 */
class Label extends Entity {
	protected ?string $userId = null;
	protected ?string $name = null;
	protected ?int $sortOrder = null;
	protected string $type = Constants::LABEL_TYPE_CUSTOM;
	protected bool $collapsed = false;

	public function __construct() {
		$this->addType('userId', 'string');
		$this->addType('name', 'string');
		$this->addType('sortOrder', 'integer');
		$this->addType('type', 'string');
		$this->addType('collapsed', 'boolean');
	}

	public function isCustom(): bool {
		return $this->getType() === Constants::LABEL_TYPE_CUSTOM;
	}

	/**
	 * @return FormsLabel
	 */
	public function read(): array {
		return [
			'id' => $this->getId(),
			'name' => $this->isCustom() ? $this->getName() : '',
			'type' => $this->getType(),
			'collapsed' => $this->getCollapsed(),
		];
	}
}
