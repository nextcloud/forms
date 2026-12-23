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

#[AddColumn(table: 'forms_v2_forms', name: 'deleted_at', type: ColumnType::BIGINT, description: 'Timestamp at which the form was moved to the trash')]
class Version060000Date20261222120000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('forms_v2_forms');

		if ($table->hasColumn('deleted_at')) {
			return null;
		}

		$table->addColumn('deleted_at', Types::BIGINT, [
			'notnull' => false,
			'default' => null,
			'comment' => 'Timestamp at which the form was moved to the trash, null if it is not in the trash',
		]);

		return $schema;
	}
}
