<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Migration;

use OCA\Forms\Migration\Version060000Date20261223000000;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use Test\TestCase;

/**
 * @group DB
 */
class Version060000Date20261223000000Test extends TestCase {
	private IDBConnection $db;
	/** @var list<int> */
	private array $questionIds = [];

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
	}

	protected function tearDown(): void {
		$delete = $this->db->getQueryBuilder();
		$delete->delete('forms_v2_questions')
			->where($delete->expr()->in('id', $delete->createNamedParameter($this->questionIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();
		parent::tearDown();
	}

	private function question(int $formId, int $order, string $name): int {
		$insert = $this->db->getQueryBuilder();
		$insert->insert('forms_v2_questions')
			->values([
				'form_id' => $insert->createNamedParameter($formId, IQueryBuilder::PARAM_INT),
				'order' => $insert->createNamedParameter($order, IQueryBuilder::PARAM_INT),
				'type' => $insert->createNamedParameter('short'),
				'text' => $insert->createNamedParameter('Question'),
				'description' => $insert->createNamedParameter(''),
				'name' => $insert->createNamedParameter($name),
				'extra_settings_json' => $insert->createNamedParameter('{}'),
			])
			->executeStatement();
		return $this->questionIds[] = $insert->getLastInsertId();
	}

	private function getName(int $id): string {
		$select = $this->db->getQueryBuilder();
		$select->select('name')
			->from('forms_v2_questions')
			->where($select->expr()->eq('id', $select->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return (string)$select->executeQuery()->fetchOne();
	}

	public function testGivesDuplicateNamesTheFirstFreeSuffix(): void {
		$oldest = $this->question(999901, 2, 'email');
		$second = $this->question(999901, 1, 'email');
		$deleted = $this->question(999901, 0, 'email_2');
		$third = $this->question(999901, 3, 'email');
		$deletedTwin = $this->question(999901, 0, 'email');
		$unnamed = $this->question(999901, 4, '');
		$unnamedToo = $this->question(999901, 5, '');
		$broken = $this->question(999901, 6, 'Not Valid');
		$brokenTwin = $this->question(999901, 7, 'Not Valid');
		$otherForm = $this->question(999902, 1, 'email');

		(new Version060000Date20261223000000($this->db))
			->postSchemaChange($this->createMock(IOutput::class), fn () => null, []);

		$this->assertSame('email', $this->getName($oldest));
		$this->assertSame('email_3', $this->getName($second));
		$this->assertSame('email_2', $this->getName($deleted));
		$this->assertSame('email_4', $this->getName($third));
		$this->assertSame('email', $this->getName($deletedTwin));
		$this->assertSame('', $this->getName($unnamed));
		$this->assertSame('', $this->getName($unnamedToo));
		$this->assertSame('Not Valid', $this->getName($broken));
		$this->assertSame('Not Valid_2', $this->getName($brokenTwin));
		$this->assertSame('email', $this->getName($otherForm));
	}
}
