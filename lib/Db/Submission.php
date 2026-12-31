<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getFormId()
 * @method void setFormId(integer $value)
 * @method string getUserId()
 * @method void setUserId(string $value)
 * @method int getTimestamp()
 * @method void setTimestamp(integer $value)
 */
class Submission extends Entity {
	/** What the random user id of an anonymous respondent starts with */
	public const ANONYMOUS_USER_PREFIX = 'anon-user-';

	protected int $formId = 0;
	protected string $userId = '';
	protected ?int $timestamp = null;

	/**
	 * Submission constructor.
	 */
	public function __construct() {
		$this->addType('formId', 'integer');
		$this->addType('userId', 'string');
		$this->addType('timestamp', 'integer');
	}

	/**
	 * @return bool whether the respondent is anonymous, so the user id is a random one
	 */
	public function isAnonymous(): bool {
		return self::isAnonymousUserId($this->getUserId());
	}

	/**
	 * @return array{
	 *     id: int,
	 *     formId: int,
	 *     userId: string,
	 *     timestamp: int,
	 * }
	 */
	public function read(): array {
		return [
			'id' => $this->getId(),
			'formId' => $this->getFormId(),
			'userId' => $this->getUserId(),
			'timestamp' => $this->getTimestamp(),
		];
	}

	/**
	 * @param string $userId the user id stored with a submission
	 * @return bool whether it is the random one of an anonymous respondent
	 */
	public static function isAnonymousUserId(string $userId): bool {
		return str_starts_with($userId, self::ANONYMOUS_USER_PREFIX);
	}
}
