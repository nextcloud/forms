<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Label>
 */
class LabelMapper extends QBMapper {
	use TTransactional;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'forms_v2_labels', Label::class);
	}

	/**
	 * @return list<Label> the labels of the user in their order
	 */
	public function findByUser(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('sort_order')
			->addOrderBy('id');
		return $this->findEntities($qb);
	}

	/**
	 * @throws DoesNotExistException the user has no label with this id
	 */
	public function findByIdAndUser(int $id, string $userId): Label {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return $this->findEntity($qb);
	}

	/**
	 * Store the position of each label in the list, in one transaction
	 *
	 * @param list<Label> $labels the labels of one user in their new order
	 */
	public function saveOrder(array $labels): void {
		$this->atomic(function () use ($labels): void {
			foreach ($labels as $sortOrder => $label) {
				if ($label->getSortOrder() !== $sortOrder) {
					$label->setSortOrder($sortOrder);
					$this->update($label);
				}
			}
		}, $this->db);
	}

	public function deleteByUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}
}
