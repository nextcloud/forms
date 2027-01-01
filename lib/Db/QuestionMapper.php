<?php

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\QBMapper;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Question>
 */
class QuestionMapper extends QBMapper {
	use TTransactional;

	public function __construct(
		IDBConnection $db,
		private readonly OptionMapper $optionMapper,
	) {
		parent::__construct($db, 'forms_v2_questions', Question::class);
	}

	/**
	 * Runs the callback in one database transaction, rolled back when it throws
	 *
	 * @template T
	 * @param callable(): T $fn the callback
	 * @return T the result of the callback
	 */
	public function inTransaction(callable $fn): mixed {
		return $this->atomic($fn, $this->db);
	}

	/**
	 * Inserts the question, with a new correlation ID unless it already has one
	 *
	 * @param Question $entity
	 * @return Question
	 */
	#[\Override]
	public function insert(Entity $entity): Entity {
		$entity->assignCorrelationId();
		return parent::insert($entity);
	}

	/**
	 * Find out which forms have a question of a type
	 *
	 * @param list<int> $formIds
	 * @return list<int> the ids of the forms that have one
	 */
	public function findFormIdsWithType(array $formIds, string $type): array {
		$found = [];
		foreach (array_chunk($formIds, 1000) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->selectDistinct('form_id')
				->from($this->getTableName())
				->where($qb->expr()->in('form_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->eq('type', $qb->createNamedParameter($type)))
				->andWhere($qb->expr()->neq('order', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
			$result = $qb->executeQuery();
			$found = [...$found, ...array_map(intval(...), $result->fetchFirstColumn())];
			$result->closeCursor();
		}
		return $found;
	}

	/**
	 * @param int $formId
	 * @throws DoesNotExistException if not found
	 * @return Question[]
	 */
	public function findByForm(int $formId, bool $loadDeleted = false): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('form_id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT))
			);

		if (!$loadDeleted) {
			// Don't load questions, that are marked as deleted (marked by order==0).
			$qb->andWhere(
				$qb->expr()->neq('order', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			);
		}

		// Sort Questions by order
		$qb->orderBy('order');

		return $this->findEntities($qb);
	}

	/**
	 * @param int $formId
	 */
	public function deleteByForm(int $formId): void {
		$qb = $this->db->getQueryBuilder();

		// First delete corresponding options.
		$questionEntities = $this->findByForm($formId, true); // findByForm - loadDeleted=true
		foreach ($questionEntities as $questionEntity) {
			$this->optionMapper->deleteByQuestion($questionEntity->id);
		}

		// Delete Questions
		$qb->delete($this->getTableName())
			->where(
				$qb->expr()->eq('form_id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT))
			);

		$qb->executeStatement();
	}

	/**
	 * The questions with the given ids that are not deleted, in no particular order
	 *
	 * @param list<int> $questionIds ids of the questions
	 * @return list<Question>
	 */
	public function findByIds(array $questionIds): array {
		$questions = [];
		foreach (array_chunk(array_unique($questionIds), 1000) as $questionIdsChunk) {
			$qb = $this->db->getQueryBuilder();

			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->in('id', $qb->createNamedParameter($questionIdsChunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->neq('order', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));

			$questions[] = $this->findEntities($qb);
		}

		return array_merge([], ...$questions);
	}

	/**
	 * Find Question by its ID, unless it is deleted
	 * @param int|float $questionId The question ID (int but for 32bit systems PHP uses float)
	 * @throws DoesNotExistException if the question does not exist or is deleted
	 */
	public function findById(int|float $questionId): Question {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT))
			)
			->andWhere(
				$qb->expr()->neq('order', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			);

		return $this->findEntity($qb);
	}
}
