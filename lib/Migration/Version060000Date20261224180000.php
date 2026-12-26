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

#[AddColumn(table: 'forms_v2_forms', name: 'file_technical_keys', type: ColumnType::BOOLEAN, description: 'Whether the linked file uses technical keys as column headers')]
class Version060000Date20261224180000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('forms_v2_forms');

		if ($table->hasColumn('file_technical_keys')) {
			return null;
		}

		$table->addColumn('file_technical_keys', Types::BOOLEAN, [
			'notnull' => false,
			'default' => false,
			'comment' => 'Whether the linked file uses the technical keys of questions and options as column headers and values',
		]);

		return $schema;
	}
}
