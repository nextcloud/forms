<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Answer>
 */
class AnswerMapper extends QBMapper {
	private const CHUNK_SIZE = 1000;

	/**
	 * AnswerMapper constructor.
	 * @param IDBConnection $db
	 */
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'forms_v2_answers', Answer::class);
	}

	/**
	 * @param int $submissionId
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if not found
	 * @return Answer[]
	 */
	public function findBySubmission(int $submissionId): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('submission_id', $qb->createNamedParameter($submissionId, IQueryBuilder::PARAM_INT))
			);

		return $this->findEntities($qb);
	}

	/**
	 * @return Answer[]
	 */
	public function findByQuestion(int $questionId): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT))
			);

		return $this->findEntities($qb);
	}

	/**
	 * Count the submissions with an answer to each of the questions
	 *
	 * @param list<int> $questionIds
	 * @return array<int, int> the numbers by question id, without the questions nobody answered
	 */
	public function countSubmissionsByQuestions(array $questionIds): array {
		$counts = [];
		foreach (array_chunk(array_unique($questionIds), self::CHUNK_SIZE) as $questionIdsChunk) {
			$qb = $this->db->getQueryBuilder();

			$qb->select('question_id')
				->selectAlias($qb->createFunction('COUNT(DISTINCT ' . $qb->getColumnName('submission_id') . ')'), 'submission_count')
				->from($this->getTableName())
				->where($qb->expr()->in('question_id', $qb->createNamedParameter($questionIdsChunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->groupBy('question_id');

			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$counts[(int)$row['question_id']] = (int)$row['submission_count'];
			}
			$result->closeCursor();
		}

		return $counts;
	}

	/**
	 * @param list<int> $submissionIds
	 * @param list<int>|null $questionIds only the answers to these questions
	 * @return Answer[]
	 */
	public function findBySubmissions(array $submissionIds, ?array $questionIds = null): array {
		$answers = [];

		foreach (array_chunk(array_unique($submissionIds), self::CHUNK_SIZE) as $submissionIdsChunk) {
			$qb = $this->db->getQueryBuilder();

			$qb->select('*')
				->from($this->getTableName())
				->where(
					$qb->expr()->in('submission_id', $qb->createNamedParameter($submissionIdsChunk, IQueryBuilder::PARAM_INT_ARRAY))
				);
			if ($questionIds !== null) {
				$qb->andWhere($qb->expr()->in('question_id', $qb->createNamedParameter($questionIds, IQueryBuilder::PARAM_INT_ARRAY)));
			}

			$answers[] = $this->findEntities($qb);
		}

		return array_merge([], ...$answers);
	}

	/**
	 * @param int $submissionId
	 */
	public function deleteBySubmission(int $submissionId): void {
		$qb = $this->db->getQueryBuilder();

		$qb->delete($this->getTableName())
			->where(
				$qb->expr()->eq('submission_id', $qb->createNamedParameter($submissionId, IQueryBuilder::PARAM_INT))
			);

		$qb->executeStatement();
	}

	/**
	 * Delete the answers of several submissions, in chunks of CHUNK_SIZE submissions
	 *
	 * @param list<int> $submissionIds
	 */
	public function deleteBySubmissions(array $submissionIds): void {
		foreach (array_chunk(array_unique($submissionIds), self::CHUNK_SIZE) as $submissionIdsChunk) {
			$qb = $this->db->getQueryBuilder();

			$qb->delete($this->getTableName())
				->where(
					$qb->expr()->in('submission_id', $qb->createNamedParameter($submissionIdsChunk, IQueryBuilder::PARAM_INT_ARRAY))
				);

			$qb->executeStatement();
		}
	}
}
