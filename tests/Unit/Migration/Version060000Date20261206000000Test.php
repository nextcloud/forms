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
use OCA\Forms\Migration\Version060000Date20261206000000;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use Test\TestCase;

/**
 * @group DB
 */
class Version060000Date20261206000000Test extends TestCase {
	private function changeSchema(ISchemaWrapper $schema): ?ISchemaWrapper {
		return (new Version060000Date20261206000000())
			->changeSchema($this->createMock(IOutput::class), fn () => $schema, []);
	}

	public function testAddsTypeAndCollapsedState(): void {
		$schema = new SchemaWrapper(\OCP\Server::get(Connection::class));
		$schema->dropTable('forms_v2_labels');
		$schema->dropTable('forms_v2_form_labels');
		(new Version060000Date20261205000000())
			->changeSchema($this->createMock(IOutput::class), fn () => $schema, []);

		$this->assertSame($schema, $this->changeSchema($schema));

		$labels = $schema->getTable('forms_v2_labels');
		$this->assertSame('custom', $labels->getColumn('type')->getDefault());
		$this->assertSame(16, $labels->getColumn('type')->getLength());
		$this->assertTrue($labels->hasColumn('collapsed'));
		$this->assertFalse($labels->hasIndex('forms_label_user_name'));
		$this->assertTrue($labels->getIndex('forms_label_user_type_name')->isUnique());
		$this->assertSame(['user_id', 'type', 'name'], $labels->getIndex('forms_label_user_type_name')->getColumns());

		$this->assertNull($this->changeSchema($schema));
	}
}
