<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Integration\DB;

use OCA\Forms\Db\FavoriteMapper;
use OCA\Forms\Tests\Integration\IntegrationBase;

/**
 * @group DB
 */
class FavoriteMapperTest extends IntegrationBase {
	private FavoriteMapper $favoriteMapper;

	protected array $users = [
		'favorite_alice' => 'Alice',
		'favorite_bob' => 'Bob',
	];

	public function setUp(): void {
		$this->testForms = [
			self::form('favorite_alice_form', 'favorite_alice'),
			self::form('favorite_bob_form', 'favorite_bob'),
		];
		parent::setUp();

		$this->favoriteMapper = \OCP\Server::get(FavoriteMapper::class);
	}

	public function tearDown(): void {
		$this->favoriteMapper->deleteByUser('favorite_alice');
		$this->favoriteMapper->deleteByUser('favorite_bob');

		parent::tearDown();
	}

	private static function form(string $hash, string $ownerId): array {
		return [
			'hash' => $hash,
			'title' => $hash,
			'description' => '',
			'owner_id' => $ownerId,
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
		];
	}

	private function sorted(array $values): array {
		sort($values);
		return $values;
	}

	public function testFilterFormIds(): void {
		[$first, $second] = [$this->testForms[0]['id'], $this->testForms[1]['id']];
		$this->favoriteMapper->add('favorite_alice', $first);
		$this->favoriteMapper->add('favorite_bob', $first);

		$this->assertSame([$first], $this->favoriteMapper->filterFormIds([$first, $second]));
		$this->assertSame([], $this->favoriteMapper->filterFormIds([]));
	}

	public function testAddTwiceKeepsOneFavorite(): void {
		$formId = $this->testForms[0]['id'];
		$this->favoriteMapper->add('favorite_alice', $formId);
		$this->favoriteMapper->add('favorite_alice', $formId);

		$this->assertSame([$formId], $this->favoriteMapper->findFormIdsByUser('favorite_alice'));
		$this->assertSame([], $this->favoriteMapper->findFormIdsByUser('favorite_bob'));
	}

	public function testFindUserIdsByForm(): void {
		$formId = $this->testForms[1]['id'];
		$this->favoriteMapper->add('favorite_alice', $formId);
		$this->favoriteMapper->add('favorite_bob', $formId);

		$this->assertSame(
			['favorite_alice', 'favorite_bob'],
			$this->sorted($this->favoriteMapper->findUserIdsByForm($formId)),
		);
	}

	public function testDeleteByUserAndFormsKeepsOtherFavorites(): void {
		[$firstFormId, $secondFormId] = [$this->testForms[0]['id'], $this->testForms[1]['id']];
		$this->favoriteMapper->add('favorite_alice', $firstFormId);
		$this->favoriteMapper->add('favorite_alice', $secondFormId);
		$this->favoriteMapper->add('favorite_bob', $firstFormId);

		$this->favoriteMapper->deleteByUserAndForms('favorite_alice', [$firstFormId]);

		$this->assertSame([$secondFormId], $this->favoriteMapper->findFormIdsByUser('favorite_alice'));
		$this->assertSame([$firstFormId], $this->favoriteMapper->findFormIdsByUser('favorite_bob'));
	}

	public function testDeleteByFormAndUsersKeepsOtherFavorites(): void {
		[$firstFormId, $secondFormId] = [$this->testForms[0]['id'], $this->testForms[1]['id']];
		$this->favoriteMapper->add('favorite_alice', $firstFormId);
		$this->favoriteMapper->add('favorite_alice', $secondFormId);
		$this->favoriteMapper->add('favorite_bob', $firstFormId);

		$this->favoriteMapper->deleteByFormAndUsers($firstFormId, ['favorite_alice', 'favorite_carol']);

		$this->assertSame([$secondFormId], $this->favoriteMapper->findFormIdsByUser('favorite_alice'));
		$this->assertSame([$firstFormId], $this->favoriteMapper->findFormIdsByUser('favorite_bob'));
	}

	public function testDeleteByForm(): void {
		[$firstFormId, $secondFormId] = [$this->testForms[0]['id'], $this->testForms[1]['id']];
		$this->favoriteMapper->add('favorite_alice', $firstFormId);
		$this->favoriteMapper->add('favorite_alice', $secondFormId);
		$this->favoriteMapper->add('favorite_bob', $firstFormId);

		$this->favoriteMapper->deleteByForm($firstFormId);

		$this->assertSame([], $this->favoriteMapper->findUserIdsByForm($firstFormId));
		$this->assertSame([$secondFormId], $this->favoriteMapper->findFormIdsByUser('favorite_alice'));
	}

	public function testDeleteByUser(): void {
		$formId = $this->testForms[0]['id'];
		$this->favoriteMapper->add('favorite_alice', $formId);
		$this->favoriteMapper->add('favorite_bob', $formId);

		$this->favoriteMapper->deleteByUser('favorite_alice');

		$this->assertSame(['favorite_bob'], $this->favoriteMapper->findUserIdsByForm($formId));
	}
}
