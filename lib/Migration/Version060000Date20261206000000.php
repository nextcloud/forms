<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\DropIndex;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[AddColumn(table: 'forms_v2_labels', name: 'type', type: ColumnType::STRING, description: 'Whether the row is a label or the position of a built-in section')]
#[AddColumn(table: 'forms_v2_labels', name: 'collapsed', type: ColumnType::BOOLEAN, description: 'Whether the user collapsed the section')]
#[DropIndex(table: 'forms_v2_labels', type: IndexType::UNIQUE, description: 'Names are unique per type instead')]
#[AddIndex(table: 'forms_v2_labels', type: IndexType::UNIQUE, description: 'One name per user and type')]
class Version060000Date20261206000000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('forms_v2_labels');
		if ($table->hasColumn('type')) {
			return null;
		}

		$table->addColumn('type', Types::STRING, [
			'notnull' => true,
			'length' => 16,
			'default' => 'custom',
		]);
		$table->addColumn('collapsed', Types::BOOLEAN, [
			'notnull' => false,
			'default' => false,
		]);
		if ($table->hasIndex('forms_label_user_name')) {
			$table->dropIndex('forms_label_user_name');
		}
		$table->addUniqueIndex(['user_id', 'type', 'name'], 'forms_label_user_type_name');

		return $schema;
	}
}
