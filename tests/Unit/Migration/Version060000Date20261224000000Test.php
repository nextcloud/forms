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
use OCA\Forms\Migration\Version060000Date20261224000000;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Server;
use Test\TestCase;

/**
 * @group DB
 */
class Version060000Date20261224000000Test extends TestCase {
	public function testLeavesAnExistingColumnAlone(): void {
		$schema = new SchemaWrapper(Server::get(Connection::class));
		$this->assertTrue($schema->getTable('forms_v2_options')->hasColumn('name'));

		$result = (new Version060000Date20261224000000())
			->changeSchema($this->createMock(IOutput::class), fn () => $schema, []);

		$this->assertNull($result);
	}

	public function testAddsANullableNameColumn(): void {
		$schema = new SchemaWrapper(Server::get(Connection::class));
		$schema->getTable('forms_v2_options')->dropColumn('name');

		$result = (new Version060000Date20261224000000())
			->changeSchema($this->createMock(IOutput::class), fn () => $schema, []);

		$this->assertSame($schema, $result);
		$column = $result->getTable('forms_v2_options')->getColumn('name');
		$type = $column->getType();
		$this->assertSame(Types::STRING, $type instanceof BackedEnum ? $type->value : Type::getTypeRegistry()->lookupName($type));
		$this->assertSame(200, $column->getLength());
		$this->assertFalse($column->getNotnull());
	}
}
