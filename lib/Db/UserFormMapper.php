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
	 * @return list<int> ids of those forms that any user has rows on
	 */
	public function filterFormIds(array $formIds): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('form_id')
			->from($this->table)
			->where($qb->expr()->in('form_id', $qb->createParameter('formIds')));

		$found = [];
		foreach (array_chunk($formIds, 1000) as $chunk) {
			$qb->setParameter('formIds', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$result = $qb->executeQuery();
			array_push($found, ...array_map(intval(...), $result->fetchFirstColumn()));
			$result->closeCursor();
		}
		return $found;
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

	/**
	 * @param list<string> $userIds
	 */
	public function deleteByFormAndUsers(int $formId, array $userIds): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->table)
			->where($qb->expr()->eq('form_id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('user_id', $qb->createParameter('userIds')));

		foreach (array_chunk($userIds, 1000) as $chunk) {
			$qb->setParameter('userIds', $chunk, IQueryBuilder::PARAM_STR_ARRAY);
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
