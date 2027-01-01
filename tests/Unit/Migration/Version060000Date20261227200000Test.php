<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Migration;

use OC\DB\Connection;
use OC\DB\SchemaWrapper;
use OCA\Forms\Migration\Version060000Date20261227200000;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

/**
 * @group DB
 */
class Version060000Date20261227200000Test extends TestCase {
	public function testLeavesExistingColumnsAlone(): void {
		$schema = new SchemaWrapper(Server::get(Connection::class));
		$this->assertTrue($schema->getTable('forms_v2_forms')->hasIndex('forms_team_id'));

		$this->assertNull((new Version060000Date20261227200000())
			->changeSchema($this->createMock(IOutput::class), fn () => $schema, []));
	}

	public static function dataAddsAMissingColumn(): array {
		return [
			['forms_v2_forms', 'team_id'],
			['forms_v2_forms', 'created_by'],
			['forms_v2_shares', 'created_by'],
		];
	}

	#[DataProvider('dataAddsAMissingColumn')]
	public function testAddsAMissingColumn(string $tableName, string $columnName): void {
		$schema = new SchemaWrapper(Server::get(Connection::class));
		$table = $schema->getTable($tableName);
		if ($columnName === 'team_id') {
			$table->dropIndex('forms_team_id');
		}
		$table->dropColumn($columnName);

		$result = (new Version060000Date20261227200000())
			->changeSchema($this->createMock(IOutput::class), fn () => $schema, []);

		$this->assertSame($schema, $result);
		$column = $result->getTable($tableName)->getColumn($columnName);
		$this->assertFalse($column->getNotnull());
		$this->assertNull($column->getDefault());
		$this->assertSame(64, $column->getLength());
		$this->assertTrue($result->getTable('forms_v2_forms')->hasIndex('forms_team_id'));
	}
}
