<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\DropIndex;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Adds the index to find the newest submissions of a form without reading all of them, which replaces the one on the form
 * alone
 */
#[AddIndex(table: 'forms_v2_submissions', type: IndexType::INDEX, description: 'Newest submissions of a form')]
#[DropIndex(table: 'forms_v2_submissions', type: IndexType::INDEX, description: 'Covered by the indexes that start with the form')]
class Version060000Date20261231000000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('forms_v2_submissions');

		if (!$table->hasIndex('forms_submissions_form_time')) {
			$table->addIndex(['form_id', 'timestamp'], 'forms_submissions_form_time');
		}
		if ($table->hasIndex('forms_submissions_form')) {
			$table->dropIndex('forms_submissions_form');
		}

		return $schema;
	}
}
