<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Option>
 */
class OptionMapper extends QBMapper {
	private const CHUNK_SIZE = 1000;

	/**
	 * OptionMapper constructor.
	 * @param IDBConnection $db
	 */
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'forms_v2_options', Option::class);
	}

	/**
	 * Inserts the option, with a new correlation ID unless it already has one
	 *
	 * @param Option $entity
	 * @return Option
	 */
	#[\Override]
	public function insert(Entity $entity): Entity {
		$entity->assignCorrelationId();
		return parent::insert($entity);
	}

	/**
	 * @param int|float $questionId
	 * @param string|null $optionType
	 * @return Option[]
	 */
	public function findByQuestion(int|float $questionId, ?string $optionType = null): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)));
		if ($optionType) {
			$qb->andWhere($qb->expr()->eq('option_type', $qb->createNamedParameter($optionType)));
		}
		$qb
			->orderBy('order')
			->addOrderBy('id');

		return $this->findEntities($qb);
	}

	/**
	 * @param list<int|float> $questionIds
	 * @return Option[]
	 */
	public function findByQuestions(array $questionIds): array {
		$options = [];
		foreach (array_chunk(array_unique($questionIds), self::CHUNK_SIZE) as $questionIdsChunk) {
			$qb = $this->db->getQueryBuilder();

			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->in('question_id', $qb->createNamedParameter($questionIdsChunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->orderBy('order')
				->addOrderBy('id');

			$options[] = $this->findEntities($qb);
		}

		return array_merge([], ...$options);
	}

	public function deleteByQuestion(int $questionId): void {
		$qb = $this->db->getQueryBuilder();

		$qb->delete($this->getTableName())
			->where(
				$qb->expr()->eq('question_id', $qb->createNamedParameter($questionId))
			);

		$qb->executeStatement();
	}

	/**
	 * @param int|float $optionId The option ID (int but for 32bit systems PHP will use float)
	 */
	public function findById(int|float $optionId): Option {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('id', $qb->createNamedParameter($optionId))
			);

		return $this->findEntity($qb);
	}
}
