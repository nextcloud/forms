<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Migration;

use Closure;
use OCA\Forms\Constants;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[AddColumn(table: 'forms_v2_answers', name: 'option_id', type: ColumnType::BIGINT, description: 'Option of a choice, checkbox or dropdown answer')]
class Version060000Date20261224120000 extends SimpleMigrationStep {
	private const CHUNK_SIZE = 1000;

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('forms_v2_answers');

		if ($table->hasColumn('option_id')) {
			return null;
		}

		$table->addColumn('option_id', Types::BIGINT, [
			'notnull' => false,
			'default' => null,
			'comment' => 'Option of a choice, checkbox or dropdown answer, null for other answers and answers that match no option',
		]);

		return $schema;
	}

	/**
	 * Set the option of choice, checkbox and dropdown answers whose text is the text of an option of their question,
	 * in chunks of answers, each with the options of its questions and in its own transaction
	 */
	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$select = $this->db->getQueryBuilder();
		$select->select('a.id', 'a.question_id', 'a.text')
			->from('forms_v2_answers', 'a')
			->innerJoin('a', 'forms_v2_questions', 'q', $select->expr()->eq('a.question_id', 'q.id'))
			->where($select->expr()->in('q.type', $select->createNamedParameter(Constants::ANSWER_TYPES_OPTION_ID, IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($select->expr()->isNull('a.option_id'))
			->andWhere($select->expr()->gt('a.id', $select->createParameter('last'), IQueryBuilder::PARAM_INT))
			->orderBy('a.id')
			->setMaxResults(self::CHUNK_SIZE);
		$update = $this->db->getQueryBuilder();
		$update->update('forms_v2_answers')
			->set('option_id', $update->createParameter('option_id'))
			->where($update->expr()->eq('id', $update->createParameter('id')));

		$last = 0;
		do {
			$result = $select->setParameter('last', $last, IQueryBuilder::PARAM_INT)->executeQuery();
			$rows = $result->fetchAll();
			$result->closeCursor();
			if ($rows === []) {
				break;
			}
			$optionIds = $this->getOptionIdsByText(array_values(array_unique(array_map(static fn (array $row): int => (int)$row['question_id'], $rows))));
			$this->db->beginTransaction();
			try {
				foreach ($rows as $row) {
					$last = (int)$row['id'];
					$optionId = $optionIds[(int)$row['question_id']][(string)$row['text']] ?? null;
					if ($optionId !== null) {
						$update->setParameter('option_id', $optionId, IQueryBuilder::PARAM_INT)
							->setParameter('id', $last, IQueryBuilder::PARAM_INT)
							->executeStatement();
					}
				}
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		} while (count($rows) === self::CHUNK_SIZE);
	}

	/**
	 * @param list<int> $questionIds at most {@see CHUNK_SIZE} questions
	 * @return array<int, array<string, int>> the first option with each text, by question
	 */
	private function getOptionIdsByText(array $questionIds): array {
		$select = $this->db->getQueryBuilder();
		$select->select('id', 'question_id', 'text')
			->from('forms_v2_options')
			->where($select->expr()->in('question_id', $select->createNamedParameter($questionIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('question_id')
			->addOrderBy('order')
			->addOrderBy('id');
		$result = $select->executeQuery();
		$optionIds = [];
		while ($row = $result->fetch()) {
			$optionIds[(int)$row['question_id']][(string)$row['text']] ??= (int)$row['id'];
		}
		$result->closeCursor();
		return $optionIds;
	}
}
