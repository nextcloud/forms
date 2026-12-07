<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCP\IDBConnection;

/**
 * Favorite forms of users, one row per user and form
 */
class FavoriteMapper extends UserFormMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'forms_v2_favorites');
	}

	/**
	 * Mark a form as favorite of a user; marking it again changes nothing
	 */
	public function add(string $userId, int $formId): void {
		$this->db->insertIgnoreConflict($this->table, [
			'user_id' => $userId,
			'form_id' => $formId,
		]);
	}

	/**
	 * @return list<int> ids of the user's favorite forms
	 */
	public function findFormIdsByUser(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('form_id')
			->from($this->table)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));

		$result = $qb->executeQuery();
		$formIds = array_map(intval(...), $result->fetchFirstColumn());
		$result->closeCursor();
		return $formIds;
	}
}
