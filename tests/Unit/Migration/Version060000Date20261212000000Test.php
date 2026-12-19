<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Migration;

use Doctrine\DBAL\Schema\Table;
use OCA\Forms\Migration\Version060000Date20261212000000;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ITable;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class Version060000Date20261212000000Test extends TestCase {
	public function testChangeSchemaAddsMissingColumns(): void {
		$questions = $this->createTableMock();
		$questions->method('hasColumn')->with('correlation_id')->willReturn(false);
		$questions->expects($this->once())
			->method('addColumn')
			->with('correlation_id', Types::STRING, $this->callback(
				static fn (array $options): bool => $options['notnull'] === false && $options['length'] === 36,
			));
		$options = $this->createTableMock();
		$options->method('hasColumn')->with('correlation_id')->willReturn(true);
		$options->expects($this->never())->method('addColumn');

		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('getTable')->willReturnMap([
			['forms_v2_questions', $questions],
			['forms_v2_options', $options],
		]);

		$this->assertSame($schema, $this->changeSchema($schema));
	}

	public function testChangeSchemaKeepsExistingColumns(): void {
		$table = $this->createTableMock();
		$table->method('hasColumn')->with('correlation_id')->willReturn(true);
		$table->expects($this->never())->method('addColumn');

		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('getTable')->willReturn($table);

		$this->assertNull($this->changeSchema($schema));
	}

	/**
	 * Mocks the table type that ISchemaWrapper::getTable() returns on the server under test
	 */
	private function createTableMock(): MockObject {
		return $this->createMock(interface_exists(ITable::class) ? ITable::class : Table::class);
	}

	private function changeSchema(ISchemaWrapper $schema): ?ISchemaWrapper {
		$migration = new Version060000Date20261212000000($this->createMock(IDBConnection::class));
		return $migration->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []);
	}
}
