<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Migration;

use Closure;
use OCA\Forms\Vendor\Symfony\Component\Uid\Uuid;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Adds the correlation ID to questions and options and assigns a UUID v7 to every existing row
 */
#[AddColumn(table: 'forms_v2_questions', name: 'correlation_id', type: ColumnType::STRING, description: 'UUID v7 shared by copies of a question')]
#[AddColumn(table: 'forms_v2_options', name: 'correlation_id', type: ColumnType::STRING, description: 'UUID v7 shared by copies of an option')]
class Version060000Date20261212000000 extends SimpleMigrationStep {
	use TTransactional;

	private const TABLES = ['forms_v2_questions', 'forms_v2_options'];
	private const CHUNK_SIZE = 1000;

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		foreach (self::TABLES as $tableName) {
			$table = $schema->getTable($tableName);
			if ($table->hasColumn('correlation_id')) {
				continue;
			}
			$table->addColumn('correlation_id', Types::STRING, [
				'notnull' => false,
				'default' => null,
				'length' => 36,
				'comment' => 'UUID v7 shared by copies of the form element',
			]);
			$changed = true;
		}

		return $changed ? $schema : null;
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		foreach (self::TABLES as $tableName) {
			$this->assignCorrelationIds($tableName);
		}
	}

	private function assignCorrelationIds(string $tableName): void {
		$select = $this->db->getQueryBuilder();
		$select->select('id', 'correlation_id')
			->from($tableName)
			->where($select->expr()->gt('id', $select->createParameter('lastId')))
			->orderBy('id')
			->setMaxResults(self::CHUNK_SIZE);

		$update = $this->db->getQueryBuilder();
		$update->update($tableName)
			->set('correlation_id', $update->createParameter('correlationId'))
			->where($update->expr()->eq('id', $update->createParameter('id')))
			->andWhere($update->expr()->isNull('correlation_id'));

		$lastId = 0;
		do {
			$select->setParameter('lastId', $lastId, IQueryBuilder::PARAM_INT);
			$result = $select->executeQuery();
			$rows = $result->fetchAllAssociative();
			$result->closeCursor();

			$this->atomic(function () use ($rows, $update, &$lastId): void {
				foreach ($rows as $row) {
					$lastId = (int)$row['id'];
					if ($row['correlation_id'] !== null) {
						continue;
					}
					$update->setParameter('correlationId', Uuid::v7()->toRfc4122())
						->setParameter('id', $lastId, IQueryBuilder::PARAM_INT)
						->executeStatement();
				}
			}, $this->db);
		} while (count($rows) === self::CHUNK_SIZE);
	}
}
