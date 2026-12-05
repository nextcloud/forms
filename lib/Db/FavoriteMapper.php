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
 * Favorite forms of users, one row per user and form
 */
class FavoriteMapper {
	private const TABLE = 'forms_v2_favorites';

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * Mark a form as favorite of a user; marking it again changes nothing
	 */
	public function add(string $userId, int $formId): void {
		$this->db->insertIgnoreConflict(self::TABLE, [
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
			->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));

		$result = $qb->executeQuery();
		$formIds = array_map(intval(...), $result->fetchFirstColumn());
		$result->closeCursor();
		return $formIds;
	}

	/**
	 * @return list<int> ids of the user's favorite forms owned by other users or deleted
	 */
	public function findFormIdsNotOwnedByUser(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('favorites.form_id')
			->from(self::TABLE, 'favorites')
			->leftJoin('favorites', 'forms_v2_forms', 'forms', $qb->expr()->eq('forms.id', 'favorites.form_id'))
			->where($qb->expr()->eq('favorites.user_id', $qb->createNamedParameter($userId)))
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
	 * @return list<string> ids of the users who marked the form as favorite
	 */
	public function findUserIdsByForm(int $formId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('user_id')
			->from(self::TABLE)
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
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('form_id', $qb->createParameter('formIds')));

		foreach (array_chunk($formIds, 1000) as $chunk) {
			$qb->setParameter('formIds', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$qb->executeStatement();
		}
	}

	public function deleteByForm(int $formId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('form_id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function deleteByUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}
}
