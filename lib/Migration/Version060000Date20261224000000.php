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
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[AddColumn(table: 'forms_v2_options', name: 'name', type: ColumnType::STRING, description: 'Optional technical name of an option')]
class Version060000Date20261224000000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('forms_v2_options');

		if ($table->hasColumn('name')) {
			return null;
		}

		$table->addColumn('name', Types::STRING, [
			'notnull' => false,
			'default' => null,
			'length' => 200,
			'comment' => 'Optional technical name of the option, unique among the options of its question',
		]);

		return $schema;
	}
}
