<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Integration\DB;

use OCA\Forms\Db\Option;
use OCA\Forms\Db\OptionMapper;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Migration\Version060000Date20261212000000;
use OCA\Forms\Migration\Version060000Date20261213000000;
use OCA\Forms\Tests\Integration\IntegrationBase;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;

/**
 * @group DB
 */
class QuestionMapperTest extends IntegrationBase {
	private QuestionMapper $questionMapper;

	protected array $users = [
		'test' => 'Test user',
	];

	public function setUp(): void {
		$this->testForms = [
			[
				'hash' => 'question_mapper_form',
				'title' => 'Question mapper form',
				'description' => '',
				'owner_id' => 'test',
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
				'questions' => [
					[
						'type' => 'short',
						'text' => 'Active question',
						'isRequired' => false,
						'name' => '',
						'order' => 1,
						'options' => [
							['correlationId' => null, 'text' => 'Option', 'order' => 1],
						],
						'accept' => [],
						'description' => '',
						'extraSettings' => [],
					],
					[
						'correlationId' => null,
						'type' => 'short',
						'text' => 'Deleted question',
						'isRequired' => false,
						'name' => '',
						'order' => 0,
						'options' => [],
						'accept' => [],
						'description' => '',
						'extraSettings' => [],
					],
				],
				'shares' => [],
				'submissions' => [],
			],
		];
		parent::setUp();

		$this->questionMapper = \OCP\Server::get(QuestionMapper::class);
	}

	public function testFindByIdFindsActiveQuestion(): void {
		$question = $this->questionMapper->findById($this->testForms[0]['questions'][0]['id']);

		$this->assertSame('Active question', $question->getText());
	}

	public function testFindFormIdsWithType(): void {
		$formId = $this->testForms[0]['id'];
		$type = $this->questionMapper->findById($this->testForms[0]['questions'][0]['id'])->getType();

		$this->assertSame([$formId], $this->questionMapper->findFormIdsWithType([$formId, 2147483647], $type));
		$this->assertSame([], $this->questionMapper->findFormIdsWithType([$formId], 'other'));
		$this->assertSame([], $this->questionMapper->findFormIdsWithType([], $type));
	}

	public function testFindByIdSkipsDeletedQuestion(): void {
		$this->expectException(DoesNotExistException::class);
		$this->questionMapper->findById($this->testForms[0]['questions'][1]['id']);
	}

	public function testFindByIdThrowsForUnknownQuestion(): void {
		$this->expectException(DoesNotExistException::class);
		$this->questionMapper->findById(2147483647);
	}

	public function testFindByIdsFindsActiveQuestionsOnly(): void {
		$questions = $this->questionMapper->findByIds([
			$this->testForms[0]['questions'][0]['id'],
			$this->testForms[0]['questions'][1]['id'],
			$this->testForms[0]['questions'][0]['id'],
			2147483647,
		]);

		$this->assertSame(['Active question'], array_map(static fn (Question $question): string => $question->getText(), $questions));
	}

	public function testInTransactionKeepsTheChangesOfTheCallback(): void {
		$question = $this->questionMapper->inTransaction(fn (): Question => $this->questionMapper->insert(Question::fromParams([
			'formId' => $this->testForms[0]['id'],
			'order' => 3,
			'type' => 'short',
			'text' => 'Kept question',
		])));
		$this->testForms[0]['questions'][] = ['id' => $question->getId(), 'options' => []];

		$this->assertSame('Kept question', $this->questionMapper->findById($question->getId())->getText());
	}

	public function testInTransactionRollsBackWhenTheCallbackThrows(): void {
		$inserted = null;
		try {
			$this->questionMapper->inTransaction(function () use (&$inserted): void {
				$inserted = $this->questionMapper->insert(Question::fromParams([
					'formId' => $this->testForms[0]['id'],
					'order' => 3,
					'type' => 'short',
					'text' => 'Rolled back question',
				]));
				throw new \RuntimeException('Copy failed');
			});
			$this->fail('The exception of the callback was not thrown');
		} catch (\RuntimeException $e) {
			$this->assertSame('Copy failed', $e->getMessage());
		}

		$this->assertNotNull($inserted);
		$this->expectException(DoesNotExistException::class);
		$this->questionMapper->findById($inserted->getId());
	}

	public function testInsertAssignsANewCorrelationId(): void {
		$question = $this->questionMapper->insert(Question::fromParams([
			'formId' => $this->testForms[0]['id'],
			'order' => 3,
			'type' => 'short',
			'text' => 'New question',
		]));
		$option = \OCP\Server::get(OptionMapper::class)->insert(Option::fromParams([
			'questionId' => $question->getId(),
			'text' => 'New option',
		]));
		$this->testForms[0]['questions'][] = ['id' => $question->getId(), 'options' => [['id' => $option->getId()]]];

		$this->assertMatchesRegularExpression(self::UUID_V7, (string)$question->getCorrelationId());
		$this->assertMatchesRegularExpression(self::UUID_V7, (string)$option->getCorrelationId());
		$this->assertNotSame($question->getCorrelationId(), $option->getCorrelationId());
		$this->assertSame($question->getCorrelationId(), $this->questionMapper->findById($question->getId())->getCorrelationId());
	}

	public function testInsertKeepsAGivenCorrelationId(): void {
		$question = $this->questionMapper->insert(Question::fromParams([
			'correlationId' => $this->testForms[0]['questions'][0]['correlationId'],
			'formId' => $this->testForms[0]['id'],
			'order' => 3,
			'type' => 'short',
			'text' => 'Copied question',
		]));
		$this->testForms[0]['questions'][] = ['id' => $question->getId(), 'options' => []];

		$this->assertSame($this->testForms[0]['questions'][0]['correlationId'], $this->questionMapper->findById($question->getId())->getCorrelationId());
	}

	public function testMigrationAssignsMissingCorrelationIds(): void {
		$migration = new Version060000Date20261212000000(\OCP\Server::get(IDBConnection::class));
		$migration->postSchemaChange($this->createMock(IOutput::class), static fn () => null, []);

		$deletedQuestionId = $this->readCorrelationId('forms_v2_questions', $this->testForms[0]['questions'][1]['id']);
		$optionId = $this->readCorrelationId('forms_v2_options', $this->testForms[0]['questions'][0]['options'][0]['id']);
		$this->assertMatchesRegularExpression(self::UUID_V7, (string)$deletedQuestionId);
		$this->assertMatchesRegularExpression(self::UUID_V7, (string)$optionId);
		$this->assertSame($this->testForms[0]['questions'][0]['correlationId'], $this->readCorrelationId('forms_v2_questions', $this->testForms[0]['questions'][0]['id']));
	}

	public function testMigrationAssignsCorrelationIdsAcrossChunks(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		$questionId = $this->testForms[0]['questions'][0]['id'];
		$insert = $db->getQueryBuilder();
		$insert->insert('forms_v2_options')
			->values([
				'question_id' => $insert->createNamedParameter($questionId, IQueryBuilder::PARAM_INT),
				'text' => $insert->createParameter('text'),
			]);
		$db->beginTransaction();
		for ($i = 0; $i < 1001; $i++) {
			$insert->setParameter('text', 'Option ' . $i)->executeStatement();
			$this->testForms[0]['questions'][0]['options'][] = ['id' => $insert->getLastInsertId()];
		}
		$db->commit();

		$migration = new Version060000Date20261212000000($db);
		$migration->postSchemaChange($this->createMock(IOutput::class), static fn () => null, []);

		$select = $db->getQueryBuilder();
		$result = $select->select('correlation_id')
			->from('forms_v2_options')
			->where($select->expr()->eq('question_id', $select->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)))
			->executeQuery();
		$correlationIds = $result->fetchFirstColumn();
		$result->closeCursor();

		$this->assertCount(1002, $correlationIds);
		foreach ($correlationIds as $correlationId) {
			$this->assertMatchesRegularExpression(self::UUID_V7, (string)$correlationId);
		}
		$this->assertCount(1002, array_unique($correlationIds));
	}

	public function testMigrationConvertsJumpsToCorrelationIds(): void {
		$questions = $this->testForms[0]['questions'];
		$db = \OCP\Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update('forms_v2_questions')
			->set('extra_settings_json', $qb->createNamedParameter(json_encode([
				'goTo' => [['optionId' => (int)$questions[0]['options'][0]['id'], 'target' => (int)$questions[1]['id']]],
				'next' => 2147483647,
			])))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$questions[0]['id'], IQueryBuilder::PARAM_INT)))
			->executeStatement();

		(new Version060000Date20261212000000($db))->postSchemaChange($this->createMock(IOutput::class), static fn () => null, []);
		(new Version060000Date20261213000000($db))->postSchemaChange($this->createMock(IOutput::class), static fn () => null, []);

		$this->assertSame(
			['goTo' => [[
				'option' => $this->readCorrelationId('forms_v2_options', $questions[0]['options'][0]['id']),
				'target' => $this->readCorrelationId('forms_v2_questions', $questions[1]['id']),
			]]],
			$this->questionMapper->findById((int)$questions[0]['id'])->getExtraSettings(),
		);
	}

	private function readCorrelationId(string $table, int|string $id): ?string {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$result = $qb->select('correlation_id')
			->from($table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$id)))
			->executeQuery();
		$correlationId = $result->fetchOne();
		$result->closeCursor();
		return $correlationId === false ? null : $correlationId;
	}
}
