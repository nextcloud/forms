<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Rows users keep on forms for themselves, in a table with `user_id` and `form_id` columns
 */
abstract class UserFormMapper {
	public function __construct(
		protected readonly IDBConnection $db,
		protected readonly string $table,
	) {
	}

	/**
	 * @return list<int> ids of the forms the user has rows on that are owned by other users or deleted
	 */
	public function findFormIdsNotOwnedByUser(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('user_rows.form_id')
			->from($this->table, 'user_rows')
			->leftJoin('user_rows', 'forms_v2_forms', 'forms', $qb->expr()->eq('forms.id', 'user_rows.form_id'))
			->where($qb->expr()->eq('user_rows.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('forms.id'),
				$qb->expr()->neq('forms.owner_id', $qb->createNamedParameter($userId)),
			));

		$result = $qb->executeQuery();
		$formIds = array_map(intval(...), $result->fetchFirstColumn());
		$result->closeCursor();
		return $formIds;
	}

	/**
	 * @return list<string> ids of the users who have rows on the form
	 */
	public function findUserIdsByForm(int $formId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('user_id')
			->from($this->table)
			->where($qb->expr()->eq('form_id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT)));

		$result = $qb->executeQuery();
		$userIds = array_map(strval(...), $result->fetchFirstColumn());
		$result->closeCursor();
		return $userIds;
	}

	/**
	 * @param list<int> $formIds
	 */
	public function deleteByUserAndForms(string $userId, array $formIds): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->table)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('form_id', $qb->createParameter('formIds')));

		foreach (array_chunk($formIds, 1000) as $chunk) {
			$qb->setParameter('formIds', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$qb->executeStatement();
		}
	}

	public function deleteByForm(int $formId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->table)
			->where($qb->expr()->eq('form_id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function deleteByUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->table)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}
}
