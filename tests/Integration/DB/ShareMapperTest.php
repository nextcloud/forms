<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Integration\Db;

use OCA\Forms\Constants;
use OCA\Forms\Db\Share;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Tests\Integration\IntegrationBase;
use OCP\Share\IShare;

/**
 * @group DB
 */
class ShareMapperTest extends IntegrationBase {
	private ShareMapper $shareMapper;

	public function setUp(): void {
		$this->users = ['test' => 'Test user', 'user1' => 'User no. 1', 'user2' => 'User no. 2'];

		$form = [
			'description' => '',
			'owner_id' => 'test',
			'access_enum' => Constants::FORM_ACCESS_NOPUBLICSHARE,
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
		];
		$this->testForms = [
			$form + [
				'hash' => 'share_mapper_1',
				'title' => 'First form',
				'shares' => [
					['shareType' => IShare::TYPE_USER, 'shareWith' => 'user1', 'permissions' => ['submit']],
					['shareType' => IShare::TYPE_GROUP, 'shareWith' => 'user1', 'permissions' => ['submit']],
					['shareType' => IShare::TYPE_USER, 'shareWith' => 'user2', 'permissions' => ['submit']],
				],
			],
			$form + [
				'hash' => 'share_mapper_2',
				'title' => 'Second form',
				'shares' => [
					['shareType' => IShare::TYPE_USER, 'shareWith' => 'user1', 'permissions' => ['submit', 'results']],
				],
			],
		];

		parent::setUp();

		$this->shareMapper = \OCP\Server::get(ShareMapper::class);
	}

	/**
	 * @return list<array{int, string}>
	 */
	private function remainingShares(int $formIndex): array {
		return array_map(
			static fn (Share $share): array => [$share->getShareType(), $share->getShareWith()],
			$this->shareMapper->findByForm($this->testForms[$formIndex]['id']),
		);
	}

	public function testDeleteByShareWithRemovesUserSharesOnAllForms(): void {
		$this->shareMapper->deleteByShareWith(IShare::TYPE_USER, 'user1');

		$this->assertEqualsCanonicalizing(
			[[IShare::TYPE_GROUP, 'user1'], [IShare::TYPE_USER, 'user2']],
			$this->remainingShares(0),
		);
		$this->assertSame([], $this->remainingShares(1));
	}

	public function testDeleteByShareWithRemovesOnlyTheGivenShareType(): void {
		$this->shareMapper->deleteByShareWith(IShare::TYPE_GROUP, 'user1');

		$this->assertEqualsCanonicalizing(
			[[IShare::TYPE_USER, 'user1'], [IShare::TYPE_USER, 'user2']],
			$this->remainingShares(0),
		);
		$this->assertSame([[IShare::TYPE_USER, 'user1']], $this->remainingShares(1));
	}
}
