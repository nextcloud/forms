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
use OCA\Forms\Migration\Version060000Date20261224120000;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use Test\TestCase;

/**
 * @group DB
 */
class Version060000Date20261224120000Test extends TestCase {
	private IDBConnection $db;
	/** @var array<string, list<int>> */
	private array $ids = ['forms_v2_questions' => [], 'forms_v2_options' => [], 'forms_v2_answers' => []];

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
	}

	protected function tearDown(): void {
		foreach ($this->ids as $table => $ids) {
			$delete = $this->db->getQueryBuilder();
			$delete->delete($table)
				->where($delete->expr()->in('id', $delete->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
		parent::tearDown();
	}

	private function insert(string $table, array $values): int {
		$insert = $this->db->getQueryBuilder();
		$insert->insert($table)
			->values(array_map(static fn (mixed $value) => $insert->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR), $values))
			->executeStatement();
		return $this->ids[$table][] = $insert->getLastInsertId();
	}

	private function question(string $type): int {
		return $this->insert('forms_v2_questions', ['form_id' => 999999, 'order' => 1, 'type' => $type, 'text' => 'Question', 'description' => '', 'name' => '', 'extra_settings_json' => '{}']);
	}

	private function option(int $questionId, string $text, int $order): int {
		return $this->insert('forms_v2_options', ['question_id' => $questionId, 'text' => $text, 'order' => $order]);
	}

	private function answer(int $questionId, string $text): int {
		return $this->insert('forms_v2_answers', ['submission_id' => 999999, 'question_id' => $questionId, 'text' => $text]);
	}

	private function getOptionId(int $answerId): ?int {
		$select = $this->db->getQueryBuilder();
		$select->select('option_id')
			->from('forms_v2_answers')
			->where($select->expr()->eq('id', $select->createNamedParameter($answerId, IQueryBuilder::PARAM_INT)));
		$optionId = $select->executeQuery()->fetchOne();
		return $optionId === null || $optionId === false ? null : (int)$optionId;
	}

	public function testLeavesAnExistingColumnAlone(): void {
		$schema = new SchemaWrapper(Server::get(Connection::class));
		$this->assertTrue($schema->getTable('forms_v2_answers')->hasColumn('option_id'));

		$result = (new Version060000Date20261224120000($this->db))
			->changeSchema($this->createMock(IOutput::class), fn () => $schema, []);

		$this->assertNull($result);
	}

	public function testAddsANullableOptionColumn(): void {
		$schema = new SchemaWrapper(Server::get(Connection::class));
		$schema->getTable('forms_v2_answers')->dropColumn('option_id');

		$result = (new Version060000Date20261224120000($this->db))
			->changeSchema($this->createMock(IOutput::class), fn () => $schema, []);

		$this->assertSame($schema, $result);
		$column = $result->getTable('forms_v2_answers')->getColumn('option_id');
		$type = $column->getType();
		$this->assertSame(Types::BIGINT, $type instanceof BackedEnum ? $type->value : Type::getTypeRegistry()->lookupName($type));
		$this->assertFalse($column->getNotnull());
	}

	public function testSetsTheOptionOfAnswersMatchingAnOptionText(): void {
		$radio = $this->question('multiple_unique');
		$red = $this->option($radio, 'Red', 1);
		$this->option($radio, 'Red', 2);
		$this->option($radio, 'Blue', 3);
		$dropdown = $this->question('dropdown');
		$small = $this->option($dropdown, 'Small', 1);
		$short = $this->question('short');
		$this->option($short, 'Red', 1);

		$matched = $this->answer($radio, 'Red');
		$renamed = $this->answer($radio, 'Crimson');
		$other = $this->answer($radio, 'my own colour');
		$fromDropdown = $this->answer($dropdown, 'Small');
		$notChoice = $this->answer($short, 'Red');

		(new Version060000Date20261224120000($this->db))
			->postSchemaChange($this->createMock(IOutput::class), fn () => null, []);

		$this->assertSame($red, $this->getOptionId($matched));
		$this->assertNull($this->getOptionId($renamed));
		$this->assertNull($this->getOptionId($other));
		$this->assertSame($small, $this->getOptionId($fromDropdown));
		$this->assertNull($this->getOptionId($notChoice));
	}
}
