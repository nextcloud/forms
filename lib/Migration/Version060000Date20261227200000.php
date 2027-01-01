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
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[AddColumn(table: 'forms_v2_forms', name: 'team_id', type: ColumnType::STRING, description: 'Single ID of the team that owns the form')]
#[AddColumn(table: 'forms_v2_forms', name: 'created_by', type: ColumnType::STRING, description: 'User who brought the form into its team')]
#[AddColumn(table: 'forms_v2_shares', name: 'created_by', type: ColumnType::STRING, description: 'User who created the share')]
#[AddIndex(table: 'forms_v2_forms', type: IndexType::INDEX, description: 'Find the forms of a team')]
class Version060000Date20261227200000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$forms = $schema->getTable('forms_v2_forms');
		$shares = $schema->getTable('forms_v2_shares');
		$changed = false;

		if (!$forms->hasColumn('team_id')) {
			$forms->addColumn('team_id', Types::STRING, [
				'notnull' => false,
				'length' => 64,
				'comment' => 'Single ID of the team that owns the form, null for a personal form',
			]);
			$forms->addIndex(['team_id'], 'forms_team_id');
			$changed = true;
		}

		if (!$forms->hasColumn('created_by')) {
			$forms->addColumn('created_by', Types::STRING, [
				'notnull' => false,
				'length' => 64,
				'comment' => 'User who created the form in its team or moved it there, null for a personal form',
			]);
			$changed = true;
		}

		if (!$shares->hasColumn('created_by')) {
			$shares->addColumn('created_by', Types::STRING, [
				'notnull' => false,
				'length' => 64,
				'comment' => 'User who created the share, null for the owner of the form',
			]);
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
