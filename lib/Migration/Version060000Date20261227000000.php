<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\ModifyColumn;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Makes room for the cloud ids that an account import stores for submissions, which are longer than user ids
 */
#[ModifyColumn(table: 'forms_v2_submissions', name: 'user_id', type: ColumnType::STRING, description: 'Holds cloud ids of up to 255 characters')]
class Version060000Date20261227000000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$column = $schema->getTable('forms_v2_submissions')->getColumn('user_id');

		if ($column->getLength() >= 255) {
			return null;
		}

		$column->setLength(255);

		return $schema;
	}
}
