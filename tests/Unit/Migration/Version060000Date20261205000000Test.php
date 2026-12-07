<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Migration;

use OC\DB\Connection;
use OC\DB\SchemaWrapper;
use OCA\Forms\Migration\Version060000Date20261205000000;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use Test\TestCase;

/**
 * @group DB
 */
class Version060000Date20261205000000Test extends TestCase {
	private function changeSchema(ISchemaWrapper $schema): ?ISchemaWrapper {
		return (new Version060000Date20261205000000())
			->changeSchema($this->createMock(IOutput::class), fn () => $schema, []);
	}

	public function testCreatesLabelTables(): void {
		$schema = new SchemaWrapper(\OCP\Server::get(Connection::class));
		$schema->dropTable('forms_v2_labels');
		$schema->dropTable('forms_v2_form_labels');

		$this->assertSame($schema, $this->changeSchema($schema));

		$labels = $schema->getTable('forms_v2_labels');
		foreach (['id', 'user_id', 'name', 'sort_order'] as $column) {
			$this->assertTrue($labels->hasColumn($column), $column);
		}
		$this->assertTrue($labels->getColumn('id')->getAutoincrement());
		$this->assertSame(64, $labels->getColumn('name')->getLength());
		$this->assertSame(['id'], $labels->getPrimaryKey()?->getColumns());
		$this->assertTrue($labels->getIndex('forms_label_user_name')->isUnique());
		$this->assertSame(['user_id', 'name'], $labels->getIndex('forms_label_user_name')->getColumns());

		$formLabels = $schema->getTable('forms_v2_form_labels');
		foreach (['id', 'label_id', 'form_id', 'user_id'] as $column) {
			$this->assertTrue($formLabels->hasColumn($column), $column);
		}
		$this->assertSame(['id'], $formLabels->getPrimaryKey()?->getColumns());
		$this->assertTrue($formLabels->getIndex('forms_flab_label_form')->isUnique());
		$this->assertSame(['label_id', 'form_id'], $formLabels->getIndex('forms_flab_label_form')->getColumns());
		$this->assertSame(['form_id'], $formLabels->getIndex('forms_flab_form')->getColumns());
		$this->assertSame(['user_id', 'form_id'], $formLabels->getIndex('forms_flab_user_form')->getColumns());
	}

	public function testKeepsExistingLabelTables(): void {
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturn(true);
		$schema->expects($this->never())->method('createTable');

		$this->assertNull($this->changeSchema($schema));
	}
}
