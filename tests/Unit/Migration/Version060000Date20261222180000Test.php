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
use OCA\Forms\Migration\Version060000Date20261222180000;
use OCA\Forms\Service\FormColorService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

/**
 * @group DB
 */
class Version060000Date20261222180000Test extends TestCase {
	private IDBConnection $db;
	private FormColorService&MockObject $formColorService;
	/** @var list<int> */
	private array $formIds = [];

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->formColorService = $this->createMock(FormColorService::class);
	}

	protected function tearDown(): void {
		$delete = $this->db->getQueryBuilder();
		$delete->delete('forms_v2_forms')
			->where($delete->expr()->in('id', $delete->createNamedParameter($this->formIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();
		parent::tearDown();
	}

	private function insertForm(string $title, ?string $headerImage, ?string $color): int {
		$insert = $this->db->getQueryBuilder();
		$insert->insert('forms_v2_forms')
			->values([
				'hash' => $insert->createNamedParameter(bin2hex(random_bytes(8))),
				'title' => $insert->createNamedParameter($title),
				'owner_id' => $insert->createNamedParameter('user'),
				'access_enum' => $insert->createNamedParameter(0, IQueryBuilder::PARAM_INT),
				'created' => $insert->createNamedParameter(0, IQueryBuilder::PARAM_INT),
				'header_image_json' => $insert->createNamedParameter($headerImage),
				'color' => $insert->createNamedParameter($color),
			])
			->executeStatement();
		return $this->formIds[] = $insert->getLastInsertId();
	}

	private function getColor(int $id): ?string {
		$select = $this->db->getQueryBuilder();
		$select->select('color')
			->from('forms_v2_forms')
			->where($select->expr()->eq('id', $select->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $select->executeQuery()->fetchOne() ?: null;
	}

	public function testLeavesAnExistingColumnAlone(): void {
		$schema = new SchemaWrapper(Server::get(Connection::class));
		$this->assertTrue($schema->getTable('forms_v2_forms')->hasColumn('color'));

		$result = (new Version060000Date20261222180000($this->db, $this->formColorService))
			->changeSchema($this->createMock(IOutput::class), fn () => $schema, []);

		$this->assertNull($result);
	}

	public function testAddsANullableColourColumn(): void {
		$schema = new SchemaWrapper(Server::get(Connection::class));
		$schema->getTable('forms_v2_forms')->dropColumn('color');

		$result = (new Version060000Date20261222180000($this->db, $this->formColorService))
			->changeSchema($this->createMock(IOutput::class), fn () => $schema, []);

		$this->assertSame($schema, $result);
		$column = $result->getTable('forms_v2_forms')->getColumn('color');
		$type = $column->getType();
		$this->assertSame(Types::STRING, $type instanceof BackedEnum ? $type->value : Type::getTypeRegistry()->lookupName($type));
		$this->assertSame(7, $column->getLength());
		$this->assertFalse($column->getNotnull());
	}

	public function testSetsTheColourOfFormsWithoutOne(): void {
		$withTitle = $this->insertForm('Survey', null, null);
		$withImage = $this->insertForm('Party', '{"url":"https://cloud.example.com/s/Ab12Cd34","alt":""}', null);
		$withColor = $this->insertForm('Kept', null, '#123456');
		$this->formColorService->method('getColor')->willReturnCallback(fn (?string $title, ?array $headerImage): string => match ([$title, $headerImage]) {
			['Survey', null] => '#aaaaaa',
			['Party', ['url' => 'https://cloud.example.com/s/Ab12Cd34', 'alt' => '']] => '#bbbbbb',
			default => '#000000',
		});

		(new Version060000Date20261222180000($this->db, $this->formColorService))
			->postSchemaChange($this->createMock(IOutput::class), fn () => null, []);

		$this->assertSame('#aaaaaa', $this->getColor($withTitle));
		$this->assertSame('#bbbbbb', $this->getColor($withImage));
		$this->assertSame('#123456', $this->getColor($withColor));
	}
}
