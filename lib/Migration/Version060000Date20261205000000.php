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
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[CreateTable(table: 'forms_v2_labels', columns: ['id', 'user_id', 'name', 'sort_order'], description: 'Labels a user created to group forms')]
#[CreateTable(table: 'forms_v2_form_labels', columns: ['id', 'label_id', 'form_id', 'user_id'], description: 'Labels a user gave to forms')]
class Version060000Date20261205000000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		if (!$schema->hasTable('forms_v2_labels')) {
			$table = $schema->createTable('forms_v2_labels');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('user_id', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('name', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('sort_order', Types::INTEGER, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['user_id', 'name'], 'forms_label_user_name');
			$changed = true;
		}

		if (!$schema->hasTable('forms_v2_form_labels')) {
			$table = $schema->createTable('forms_v2_form_labels');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('label_id', Types::BIGINT, [
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('form_id', Types::INTEGER, [
				'notnull' => true,
			]);
			$table->addColumn('user_id', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['label_id', 'form_id'], 'forms_flab_label_form');
			$table->addIndex(['form_id'], 'forms_flab_form');
			$table->addIndex(['user_id', 'form_id'], 'forms_flab_user_form');
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
