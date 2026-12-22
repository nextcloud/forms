<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Migration;

use Closure;
use OCA\Forms\Service\FormColorService;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[AddColumn(table: 'forms_v2_forms', name: 'color', type: ColumnType::STRING, description: 'Colour of the form in the grid view of forms lists')]
class Version060000Date20261222180000 extends SimpleMigrationStep {
	public function __construct(
		private readonly IDBConnection $db,
		private readonly FormColorService $formColorService,
	) {
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('forms_v2_forms');

		if ($table->hasColumn('color')) {
			return null;
		}

		$table->addColumn('color', Types::STRING, [
			'notnull' => false,
			'default' => null,
			'length' => 7,
			'comment' => 'Colour of the form as #rrggbb: the dominant colour of its header image, or else derived from its title',
		]);

		return $schema;
	}

	/**
	 * Set the colour of every form without one
	 */
	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$select = $this->db->getQueryBuilder();
		$select->select('id', 'title', 'header_image_json')
			->from('forms_v2_forms')
			->where($select->expr()->isNull('color'))
			->orderBy('id')
			->setMaxResults(1000);
		$update = $this->db->getQueryBuilder();
		$update->update('forms_v2_forms')
			->set('color', $update->createParameter('color'))
			->where($update->expr()->eq('id', $update->createParameter('id')));

		do {
			$result = $select->executeQuery();
			$rows = $result->fetchAll();
			$result->closeCursor();
			foreach ($rows as $row) {
				$headerImage = $row['header_image_json'] ? json_decode($row['header_image_json'], true) : null;
				$update->setParameter('color', $this->formColorService->getColor($row['title'], is_array($headerImage) ? $headerImage : null))
					->setParameter('id', (int)$row['id'], IQueryBuilder::PARAM_INT)
					->executeStatement();
			}
		} while (count($rows) === 1000);
	}
}
