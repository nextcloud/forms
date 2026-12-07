<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Integration\DB;

use OCA\Forms\Db\FormLabelMapper;
use OCA\Forms\Db\Label;
use OCA\Forms\Db\LabelMapper;
use OCA\Forms\Tests\Integration\IntegrationBase;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception;
use OCP\IDBConnection;

/**
 * @group DB
 */
class LabelMapperTest extends IntegrationBase {

	private LabelMapper $labelMapper;
	private FormLabelMapper $formLabelMapper;

	protected array $users = [
		'label_alice' => 'Alice',
		'label_bob' => 'Bob',
	];

	public function setUp(): void {
		$this->testForms = [
			self::form('label_alice_form', 'label_alice'),
			self::form('label_bob_form', 'label_bob'),
		];
		parent::setUp();

		$this->labelMapper = \OCP\Server::get(LabelMapper::class);
		$this->formLabelMapper = \OCP\Server::get(FormLabelMapper::class);
	}

	public function tearDown(): void {
		foreach (array_keys($this->users) as $userId) {
			$this->formLabelMapper->deleteByUser($userId);
			$this->labelMapper->deleteByUser($userId);
		}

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

	private function createLabel(string $userId, string $name, int $sortOrder = 0): int {
		$label = new Label();
		$label->setUserId($userId);
		$label->setName($name);
		$label->setSortOrder($sortOrder);
		return $this->labelMapper->insert($label)->getId();
	}

	private function sorted(array $values): array {
		sort($values);
		return $values;
	}

	public function testFindByUserInOrder(): void {
		$events = $this->createLabel('label_alice', 'Events', 1);
		$team = $this->createLabel('label_alice', 'Team', 0);
		$this->createLabel('label_bob', 'Team');

		$this->assertSame(
			[[$team, 'Team'], [$events, 'Events']],
			array_map(fn (Label $label) => [$label->getId(), $label->getName()], $this->labelMapper->findByUser('label_alice')),
		);
	}

	public function testSaveOrderStoresEachPosition(): void {
		$this->createLabel('label_alice', 'Team', 0);
		$this->createLabel('label_alice', 'Events', 1);
		$this->createLabel('label_alice', 'Surveys', 2);
		$labels = array_reverse($this->labelMapper->findByUser('label_alice'));
		$this->labelMapper->saveOrder($labels);

		$stored = $this->labelMapper->findByUser('label_alice');
		$this->assertSame(array_map(fn ($label) => $label->getId(), $labels), array_map(fn ($label) => $label->getId(), $stored));
		$this->assertSame(range(0, count($stored) - 1), array_map(fn ($label) => $label->getSortOrder(), $stored));
	}

	public function testFindOrCreateByUserAddsBuiltInSectionsAroundLabels(): void {
		$this->createLabel('label_alice', 'Team', 0);
		$this->createLabel('label_alice', 'Events', 1);
		$this->createLabel('label_alice', 'owned', 2);

		$labels = $this->labelMapper->findOrCreateByUser('label_alice');
		$this->assertSame(
			[['favorites', 'favorites'], ['custom', 'Team'], ['custom', 'Events'], ['custom', 'owned'], ['owned', 'owned'], ['shared', 'shared']],
			array_map(fn (Label $label) => [$label->getType(), $label->getName()], $labels),
		);
		$this->assertSame(
			array_map(fn (Label $label) => $label->getId(), $labels),
			array_map(fn (Label $label) => $label->getId(), $this->labelMapper->findOrCreateByUser('label_alice')),
		);
		$this->assertSame([], $this->labelMapper->findByUser('label_bob'));
	}

	public function testFindOrCreateByUserKeepsBuiltInSectionsCreatedMeanwhile(): void {
		$this->labelMapper->findOrCreateByUser('label_alice');
		$mapper = new class(\OCP\Server::get(IDBConnection::class)) extends LabelMapper {
			private bool $created = false;

			#[\Override]
			public function findByUser(string $userId): array {
				if (!$this->created) {
					$this->created = true;
					return [];
				}
				return parent::findByUser($userId);
			}
		};

		$this->assertSame(
			['favorites', 'owned', 'shared'],
			array_map(fn (Label $label) => $label->getType(), $mapper->findOrCreateByUser('label_alice')),
		);
	}

	public function testInsertAt(): void {
		$team = $this->createLabel('label_alice', 'Team', 0);
		$events = $this->createLabel('label_alice', 'Events', 1);
		$bobsLabel = $this->createLabel('label_bob', 'Team', 1);
		$label = new Label();
		$label->setUserId('label_alice');
		$label->setName('Surveys');
		$label->setSortOrder(1);

		$surveys = $this->labelMapper->insertAt($label)->getId();

		$this->assertSame(0, $this->labelMapper->findByIdAndUser($team, 'label_alice')->getSortOrder());
		$this->assertSame(1, $this->labelMapper->findByIdAndUser($surveys, 'label_alice')->getSortOrder());
		$this->assertSame(2, $this->labelMapper->findByIdAndUser($events, 'label_alice')->getSortOrder());
		$this->assertSame(1, $this->labelMapper->findByIdAndUser($bobsLabel, 'label_bob')->getSortOrder());
	}

	public function testFindByIdAndUserRefusesOtherUsersLabel(): void {
		$labelId = $this->createLabel('label_bob', 'Team');

		$this->assertSame('Team', $this->labelMapper->findByIdAndUser($labelId, 'label_bob')->getName());
		$this->expectException(DoesNotExistException::class);
		$this->labelMapper->findByIdAndUser($labelId, 'label_alice');
	}

	public function testNameIsUniquePerUser(): void {
		$this->createLabel('label_alice', 'Team');
		$this->createLabel('label_bob', 'Team');

		try {
			$this->createLabel('label_alice', 'Team');
			$this->fail('A second label with the same name was stored');
		} catch (Exception $e) {
			$this->assertSame(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION, $e->getReason());
		}
	}

	public function testSetLabelsReplacesTheUsersLabelsOfTheForm(): void {
		[$aliceForm, $bobForm] = [$this->testForms[0]['id'], $this->testForms[1]['id']];
		$team = $this->createLabel('label_alice', 'Team');
		$events = $this->createLabel('label_alice', 'Events');
		$bobsLabel = $this->createLabel('label_bob', 'Team');
		$this->formLabelMapper->setLabels('label_bob', $bobForm, [$bobsLabel]);

		$this->formLabelMapper->setLabels('label_alice', $bobForm, [$team, $events, $team]);
		$this->formLabelMapper->setLabels('label_alice', $aliceForm, [$team]);
		$this->formLabelMapper->setLabels('label_alice', $bobForm, [$events]);

		$this->assertSame([$aliceForm => [$team], $bobForm => [$events]], $this->formLabelMapper->findLabelIdsByUser('label_alice'));
		$this->assertSame([$bobForm => [$bobsLabel]], $this->formLabelMapper->findLabelIdsByUser('label_bob'));
	}

	public function testFindLabelIdsByUserSkipsMissingAndForeignLabels(): void {
		$formId = $this->testForms[0]['id'];
		$team = $this->createLabel('label_alice', 'Team');
		$deleted = $this->createLabel('label_alice', 'Old');
		$bobsLabel = $this->createLabel('label_bob', 'Team');
		$this->formLabelMapper->setLabels('label_alice', $formId, [$team, $deleted, $bobsLabel]);
		$this->labelMapper->delete($this->labelMapper->findByIdAndUser($deleted, 'label_alice'));

		$this->assertSame([$formId => [$team]], $this->formLabelMapper->findLabelIdsByUser('label_alice'));
	}

	public function testDeleteByLabel(): void {
		$formId = $this->testForms[0]['id'];
		$team = $this->createLabel('label_alice', 'Team');
		$events = $this->createLabel('label_alice', 'Events');
		$this->formLabelMapper->setLabels('label_alice', $formId, [$team, $events]);

		$this->formLabelMapper->deleteByLabel($team);

		$this->assertSame([$formId => [$events]], $this->formLabelMapper->findLabelIdsByUser('label_alice'));
	}

	public function testFindUserIdsByFormListsEachUserOnce(): void {
		$formId = $this->testForms[1]['id'];
		$this->formLabelMapper->setLabels('label_alice', $formId, [
			$this->createLabel('label_alice', 'Team'),
			$this->createLabel('label_alice', 'Events'),
		]);
		$this->formLabelMapper->setLabels('label_bob', $formId, [$this->createLabel('label_bob', 'Team')]);

		$this->assertSame(['label_alice', 'label_bob'], $this->sorted($this->formLabelMapper->findUserIdsByForm($formId)));
	}
}
