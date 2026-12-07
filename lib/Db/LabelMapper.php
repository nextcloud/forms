<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCA\Forms\Constants;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\Exception;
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
	 * @return list<Label> the labels and built-in sections of the user in their order, creating the missing built-in sections
	 */
	public function findOrCreateByUser(string $userId): array {
		$labels = $this->findByUser($userId);
		$missing = array_diff(Constants::LABEL_TYPES_BUILT_IN, array_map(fn (Label $label) => $label->getType(), $labels));
		if ($missing === []) {
			return $labels;
		}

		$sortOrders = array_map(fn (Label $label) => $label->getSortOrder(), $labels);
		$first = $sortOrders === [] ? 0 : min($sortOrders);
		$last = $sortOrders === [] ? 0 : max($sortOrders);
		foreach ($missing as $type) {
			$label = new Label();
			$label->setUserId($userId);
			$label->setName($type);
			$label->setType($type);
			$label->setSortOrder($type === Constants::LABEL_TYPE_FAVORITES ? $first - 1 : ++$last);
			try {
				$this->insert($label);
			} catch (Exception $e) {
				if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
			}
		}
		return $this->findByUser($userId);
	}

	/**
	 * Insert a label at its sort order, moving the user's labels and sections at or after it one place down
	 */
	public function insertAt(Label $label): Label {
		return $this->atomic(function () use ($label): Label {
			$this->shiftSortOrders($label->getUserId(), $label->getSortOrder());
			return $this->insert($label);
		}, $this->db);
	}

	/**
	 * Move the user's labels and sections at or after a position one place down
	 */
	private function shiftSortOrders(string $userId, int $from): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('sort_order', $qb->func()->add('sort_order', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->gte('sort_order', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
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
