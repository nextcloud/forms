<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Integration\DB;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Tests\Integration\IntegrationBase;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Share\IShare;

/**
 * @group DB
 */
class FormMapperTrashTest extends IntegrationBase {
	private FormMapper $formMapper;

	protected array $users = [
		'trash_alice' => 'Alice',
		'trash_bob' => 'Bob',
	];

	public function setUp(): void {
		$this->testForms = [
			self::form('trash_kept_form', 1000),
			self::form('trash_old_form', 1000),
			self::form('trash_new_form', 5000),
		];
		parent::setUp();

		$this->formMapper = \OCP\Server::get(FormMapper::class);
		$this->trash($this->testForms[1]['id'], 1000);
		$this->trash($this->testForms[2]['id'], 5000);
	}

	private static function form(string $hash, int $lastUpdated): array {
		return [
			'hash' => $hash,
			'title' => $hash,
			'description' => '',
			'owner_id' => 'trash_alice',
			'access_enum' => 0,
			'created' => 12345,
			'expires' => 0,
			'state' => 0,
			'is_anonymous' => false,
			'submit_multiple' => false,
			'show_expiration' => false,
			'last_updated' => $lastUpdated,
			'submission_message' => '',
			'file_id' => null,
			'file_format' => null,
			'allow_comments' => false,
			'questions' => [],
			'shares' => [
				['shareType' => IShare::TYPE_USER, 'shareWith' => 'trash_bob', 'permissions' => ['submit']],
			],
			'submissions' => [],
		];
	}

	private function trash(int $formId, int $deletedAt): void {
		$form = $this->formMapper->findById($formId);
		$form->setDeletedAt($deletedAt);
		$this->formMapper->update($form);
	}

	private function ids(array $forms): array {
		return array_values(array_map(fn (Form $form): int => $form->getId(), $forms));
	}

	public function testFindByIdLeavesOutTrashedForms(): void {
		$this->assertSame($this->testForms[0]['id'], $this->formMapper->findById($this->testForms[0]['id'])->getId());

		$this->expectException(DoesNotExistException::class);
		$this->formMapper->findById($this->testForms[1]['id']);
	}

	public function testFindByIdIncludesTrashedFormsOnRequest(): void {
		$form = $this->formMapper->findById($this->testForms[1]['id'], true);

		$this->assertSame(1000, $form->getDeletedAt());
	}

	public function testFindByHashLeavesOutTrashedForms(): void {
		$this->assertSame($this->testForms[1]['id'], $this->formMapper->findByHash('trash_old_form', true)->getId());

		$this->expectException(DoesNotExistException::class);
		$this->formMapper->findByHash('trash_old_form');
	}

	public function testFindAllByOwnerId(): void {
		$this->assertSame([$this->testForms[0]['id']], $this->ids($this->formMapper->findAllByOwnerId('trash_alice')));
		$this->assertEqualsCanonicalizing(
			array_column($this->testForms, 'id'),
			$this->ids($this->formMapper->findAllByOwnerId('trash_alice', null, true)),
		);
	}

	public function testFindActiveByOwnerId(): void {
		[$kept, $old, $new] = array_column($this->testForms, 'id');
		$this->assertSame([$kept], $this->ids($this->formMapper->findActiveByOwnerId('trash_alice')));

		$this->setColumns($old, ['deleted_at' => null, 'last_updated' => 3000]);
		$this->setColumns($new, ['deleted_at' => null, 'last_updated' => 2000]);
		$this->assertSame([$old, $new, $kept], $this->ids($this->formMapper->findActiveByOwnerId('trash_alice')));

		$this->setColumns($old, ['state' => Constants::FORM_STATE_ARCHIVED]);
		$this->assertSame([$new, $kept], $this->ids($this->formMapper->findActiveByOwnerId('trash_alice')));
		$this->assertSame([$new], $this->ids($this->formMapper->findActiveByOwnerId('trash_alice', 1)));
	}

	/**
	 * @param array<string, ?int> $columns
	 */
	private function setColumns(int $formId, array $columns): void {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('forms_v2_forms')->where($qb->expr()->eq('id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT)));
		foreach ($columns as $column => $value) {
			$qb->set($column, $qb->createNamedParameter($value, $value === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT));
		}
		$qb->executeStatement();
	}

	public function testFindForListingFiltersOwnerTitleAndTrash(): void {
		$active = $this->formMapper->findById($this->testForms[0]['id']);
		$active->setTitle('Trash Mapper Literal 100% Match');
		$active->setDescription('description-only-term');
		$this->formMapper->update($active);
		$trashed = $this->formMapper->findById($this->testForms[1]['id'], true);
		$trashed->setTitle('Trash Mapper Literal 100% Trashed');
		$this->formMapper->update($trashed);

		$this->assertSame([$active->getId()], $this->ids($this->formMapper->findForListing('trash_alice', '100% mATch', false, 0, 500)));
		$this->assertSame([], $this->formMapper->findForListing('trash_alice', 'description-only-term', true, 0, 500));
		$this->assertSame([], $this->formMapper->findForListing('trash_bob', 'Literal', true, 0, 500));
		$this->assertSame([$active->getId()], $this->ids($this->formMapper->findForListing(null, 'Trash Mapper Literal 100%', false, 0, 500)));
		$this->assertSame([$active->getId(), $trashed->getId()], $this->ids($this->formMapper->findForListing(null, 'Trash Mapper Literal 100%', true, 0, 500)));
		$this->assertSame([], $this->formMapper->findForListing('trash_alice', '100_', true, 0, 500));
		$this->assertSame([$active->getId()], $this->ids($this->formMapper->findForListing('trash_alice', 'Literal', true, 0, 1)));
		$this->assertSame([$trashed->getId()], $this->ids($this->formMapper->findForListing('trash_alice', 'Literal', true, $active->getId(), 1)));
		$this->assertSame([], $this->formMapper->findForListing('trash_alice', 'Literal', true, $trashed->getId(), 1));
	}

	public function testFindSharedFormsLeavesOutTrashedForms(): void {
		$sharedIds = $this->ids($this->formMapper->findSharedForms('trash_bob'));

		$this->assertSame([$this->testForms[0]['id']], array_values(array_intersect($sharedIds, array_column($this->testForms, 'id'))));
	}

	public function testFindForListingFiltersStoredStates(): void {
		$closed = $this->formMapper->findById($this->testForms[1]['id'], true);
		$closed->setState(Constants::FORM_STATE_CLOSED);
		$this->formMapper->update($closed);
		$archived = $this->formMapper->findById($this->testForms[2]['id'], true);
		$archived->setState(Constants::FORM_STATE_ARCHIVED);
		$this->formMapper->update($archived);

		$this->assertSame([$closed->getId()], $this->ids($this->formMapper->findForListing('trash_alice', null, true, 0, 500, [Constants::FORM_STATE_CLOSED])));
		$this->assertSame([$this->testForms[0]['id'], $closed->getId()], $this->ids($this->formMapper->findForListing('trash_alice', null, true, 0, 500, [Constants::FORM_STATE_ACTIVE, Constants::FORM_STATE_CLOSED])));
		$this->assertSame([$archived->getId()], $this->ids($this->formMapper->findForListing('trash_alice', null, true, 0, 500, [Constants::FORM_STATE_ARCHIVED])));
	}

	public function testFindTrashedByOwnerId(): void {
		$this->assertSame(
			[$this->testForms[2]['id'], $this->testForms[1]['id']],
			$this->ids($this->formMapper->findTrashedByOwnerId('trash_alice', 0)),
		);
		$this->assertSame([], $this->formMapper->findTrashedByOwnerId('trash_bob', 0));
	}

	public function testFindTrashedByOwnerIdLeavesOutFormsDueForDeletion(): void {
		$this->assertSame(
			[$this->testForms[2]['id']],
			$this->ids($this->formMapper->findTrashedByOwnerId('trash_alice', 1001)),
		);
	}

	public function testFindTrashedBefore(): void {
		$this->assertSame([$this->testForms[1]['id']], $this->ids($this->formMapper->findTrashedBefore(5000, 10)));
		$this->assertSame(
			[$this->testForms[1]['id'], $this->testForms[2]['id']],
			$this->ids($this->formMapper->findTrashedBefore(5001, 10)),
		);
		$this->assertSame([$this->testForms[1]['id']], $this->ids($this->formMapper->findTrashedBefore(5001, 1)));
	}

	public function testRestoreFromTrashOnlyWhenUnchangedAndNotDue(): void {
		$id = $this->testForms[1]['id'];

		$this->assertFalse($this->formMapper->restoreFromTrash($id, 999, 0));
		$this->assertFalse($this->formMapper->restoreFromTrash($id, 1000, 1001));
		$this->assertSame(1000, $this->formMapper->findById($id, true)->getDeletedAt());

		$this->assertTrue($this->formMapper->restoreFromTrash($id, 1000, 1000));
		$this->assertNull($this->formMapper->findById($id)->getDeletedAt());
		$this->assertFalse($this->formMapper->restoreFromTrash($id, 1000, 0));
	}
}
