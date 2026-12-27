<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Integration\DB;

use OCA\Forms\Db\FormMapper;
use OCA\Forms\Tests\Integration\IntegrationBase;

/**
 * @group DB
 */
class FormMapperLockTest extends IntegrationBase {
	private FormMapper $formMapper;

	protected array $users = [
		'lock_alice' => 'Alice',
	];

	public function setUp(): void {
		$this->testForms = [[
			'hash' => 'form_mapper_lock_form',
			'title' => 'Form mapper lock form',
			'description' => '',
			'owner_id' => 'lock_alice',
			'access_enum' => 0,
			'created' => 12345,
			'expires' => 0,
			'state' => 0,
			'is_anonymous' => false,
			'submit_multiple' => false,
			'show_expiration' => false,
			'last_updated' => 123456789,
			'submission_message' => '',
			'file_id' => null,
			'file_format' => null,
			'allow_comments' => false,
			'questions' => [],
			'shares' => [],
			'submissions' => [],
		]];
		parent::setUp();

		$this->formMapper = \OCP\Server::get(FormMapper::class);
	}

	public function testWriteLockStoresTheLockOfTheForm(): void {
		$form = $this->formMapper->findById($this->testForms[0]['id']);
		$form->setLockedBy('lock_alice');
		$form->setLockedUntil(2000000000);

		$this->formMapper->writeLock($form);

		$stored = $this->formMapper->findById($this->testForms[0]['id']);
		$this->assertSame('lock_alice', $stored->getLockedBy());
		$this->assertSame(2000000000, $stored->getLockedUntil());
	}

	public function testWriteLockUnchangedRefusesAFormThatWasChanged(): void {
		$form = $this->formMapper->findById($this->testForms[0]['id']);
		$this->assertTrue($this->formMapper->writeLockUnchanged($form));
		$this->assertTrue($this->formMapper->writeLockUnchanged($form));

		$changes = [['setLockedUntil', 0], ['setTeamId', 'team1'], ['setOwnerId', 'someone']];
		foreach ($changes as [$setter, $value]) {
			$stored = $this->formMapper->findById($form->getId());
			$before = clone $stored;
			$stored->$setter($value);
			$this->formMapper->update($stored);

			$this->assertFalse($this->formMapper->writeLockUnchanged($before));
			$this->assertTrue($this->formMapper->writeLockUnchanged($stored));
		}
	}
}
