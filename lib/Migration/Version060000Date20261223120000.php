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

#[AddColumn(table: 'forms_v2_shares', name: 'read_only_answers_json', type: ColumnType::TEXT, description: 'Read-only answers of a share link')]
class Version060000Date20261223120000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('forms_v2_shares');

		if ($table->hasColumn('read_only_answers_json')) {
			return null;
		}

		$table->addColumn('read_only_answers_json', Types::TEXT, [
			'notnull' => false,
			'comment' => 'Read-only answers of a share link by question id, null for none',
		]);

		return $schema;
	}
}
