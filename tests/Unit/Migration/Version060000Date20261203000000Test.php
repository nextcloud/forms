<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Migration;

use OC\DB\Connection;
use OC\DB\SchemaWrapper;
use OCA\Forms\Migration\Version060000Date20261203000000;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use Test\TestCase;

/**
 * @group DB
 */
class Version060000Date20261203000000Test extends TestCase {
	private function changeSchema(ISchemaWrapper $schema): ?ISchemaWrapper {
		return (new Version060000Date20261203000000())
			->changeSchema($this->createMock(IOutput::class), fn () => $schema, []);
	}

	public function testCreatesFavoritesTable(): void {
		$schema = new SchemaWrapper(\OCP\Server::get(Connection::class));
		$schema->dropTable('forms_v2_favorites');

		$this->assertSame($schema, $this->changeSchema($schema));

		$table = $schema->getTable('forms_v2_favorites');
		foreach (['id', 'user_id', 'form_id'] as $column) {
			$this->assertTrue($table->hasColumn($column), $column);
		}
		$this->assertTrue($table->getColumn('id')->getAutoincrement());
		$this->assertSame(64, $table->getColumn('user_id')->getLength());
		$this->assertSame(['id'], $table->getPrimaryKey()?->getColumns());
		$this->assertTrue($table->getIndex('forms_fav_user_form')->isUnique());
		$this->assertSame(['user_id', 'form_id'], $table->getIndex('forms_fav_user_form')->getColumns());
		$this->assertSame(['form_id'], $table->getIndex('forms_fav_form')->getColumns());
	}

	public function testKeepsExistingFavoritesTable(): void {
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with('forms_v2_favorites')->willReturn(true);
		$schema->expects($this->never())->method('createTable');

		$this->assertNull($this->changeSchema($schema));
	}
}
