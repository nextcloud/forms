<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Migration;

use BackedEnum;
use Doctrine\DBAL\Types\Type;
use OC\DB\Connection;
use OC\DB\SchemaWrapper;
use OCA\Forms\Migration\Version060000Date20261223120000;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Server;
use Test\TestCase;

/**
 * @group DB
 */
class Version060000Date20261223120000Test extends TestCase {
	private Version060000Date20261223120000 $migration;
	private SchemaWrapper $schema;

	protected function setUp(): void {
		parent::setUp();
		$this->migration = new Version060000Date20261223120000();
		$this->schema = new SchemaWrapper(Server::get(Connection::class));
	}

	public function testLeavesAnExistingColumnAlone(): void {
		$this->assertTrue($this->schema->getTable('forms_v2_shares')->hasColumn('read_only_answers_json'));

		$result = $this->migration->changeSchema($this->createMock(IOutput::class), fn () => $this->schema, []);

		$this->assertNull($result);
	}

	public function testAddsANullableTextColumn(): void {
		$this->schema->getTable('forms_v2_shares')->dropColumn('read_only_answers_json');

		$result = $this->migration->changeSchema($this->createMock(IOutput::class), fn () => $this->schema, []);

		$this->assertSame($this->schema, $result);
		$column = $result->getTable('forms_v2_shares')->getColumn('read_only_answers_json');
		$type = $column->getType();
		$this->assertSame(Types::TEXT, $type instanceof BackedEnum ? $type->value : Type::getTypeRegistry()->lookupName($type));
		$this->assertFalse($column->getNotnull());
	}
}
