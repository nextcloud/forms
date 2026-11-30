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

#[AddColumn(table: 'forms_v2_forms', name: 'result_webhook_url', type: ColumnType::STRING, description: 'URL called synchronously after a submission to get a result message')]
#[AddColumn(table: 'forms_v2_forms', name: 'result_webhook_secret', type: ColumnType::STRING, description: 'Encrypted secret used to sign result webhook requests')]
#[AddColumn(table: 'forms_v2_submissions', name: 'result_token', type: ColumnType::STRING, description: 'Hash of the one-time token to fetch the result webhook message of a submission')]
class Version060000Date20261126000000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('forms_v2_forms');
		$changed = false;

		if (!$table->hasColumn('result_webhook_url')) {
			$table->addColumn('result_webhook_url', Types::STRING, [
				'notnull' => false,
				'default' => null,
				'length' => 2048,
			]);
			$changed = true;
		}

		if (!$table->hasColumn('result_webhook_secret')) {
			// Holds the ICrypto ciphertext, which is longer than the plain secret
			$table->addColumn('result_webhook_secret', Types::STRING, [
				'notnull' => false,
				'default' => null,
				'length' => 4000,
			]);
			$changed = true;
		}

		$submissions = $schema->getTable('forms_v2_submissions');
		if (!$submissions->hasColumn('result_token')) {
			// SHA-256 hex of the token, cleared once the result was fetched
			$submissions->addColumn('result_token', Types::STRING, [
				'notnull' => false,
				'default' => null,
				'length' => 64,
			]);
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
