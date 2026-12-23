<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Integration\BackgroundJob;

use OCA\Forms\BackgroundJob\PurgeTrashJob;
use OCA\Forms\Tests\Integration\IntegrationBase;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Share\IShare;

/**
 * @group DB
 */
class PurgeTrashJobTest extends IntegrationBase {
	protected array $users = [
		'purge_alice' => 'Alice',
		'purge_bob' => 'Bob',
	];

	public function setUp(): void {
		$this->testForms = [
			self::form('purge_live_form'),
			self::form('purge_expired_form'),
			self::form('purge_recent_form'),
		];
		parent::setUp();

		$this->trash($this->testForms[1]['id'], time() - 40 * 86400);
		$this->trash($this->testForms[2]['id'], time() - 86400);
	}

	private static function form(string $hash): array {
		return [
			'hash' => $hash,
			'title' => $hash,
			'description' => '',
			'owner_id' => 'purge_alice',
			'access_enum' => 0,
			'created' => 12345,
			'expires' => 0,
			'state' => 0,
			'is_anonymous' => false,
			'submit_multiple' => false,
			'show_expiration' => false,
			'last_updated' => 12345,
			'submission_message' => '',
			'file_id' => null,
			'file_format' => null,
			'allow_comments' => false,
			'questions' => [
				[
					'type' => 'multiple_unique',
					'text' => 'Pick one',
					'isRequired' => false,
					'name' => '',
					'order' => 1,
					'options' => [
						['text' => 'Yes', 'order' => 1],
						['text' => 'No', 'order' => 2],
					],
					'accept' => [],
					'description' => '',
					'extraSettings' => [],
				],
			],
			'shares' => [
				['shareType' => IShare::TYPE_USER, 'shareWith' => 'purge_bob', 'permissions' => ['submit']],
			],
			'submissions' => [
				[
					'userId' => 'purge_bob',
					'timestamp' => 12345,
					'answers' => [
						['questionIndex' => 0, 'text' => 'Yes'],
					],
				],
			],
		];
	}

	private function trash(int $formId, int $deletedAt): void {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('forms_v2_forms')
			->set('deleted_at', $qb->createNamedParameter($deletedAt, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	private function countRows(string $table, string $column, int $id): int {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))
			->from($table)
			->where($qb->expr()->eq($column, $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * @return array<string, int> rows left per table for the form at the given index
	 */
	private function rows(int $index): array {
		$form = $this->testForms[$index];
		$question = $form['questions'][0];
		return [
			'form' => $this->countRows('forms_v2_forms', 'id', $form['id']),
			'questions' => $this->countRows('forms_v2_questions', 'form_id', $form['id']),
			'options' => $this->countRows('forms_v2_options', 'question_id', $question['id']),
			'shares' => $this->countRows('forms_v2_shares', 'form_id', $form['id']),
			'submissions' => $this->countRows('forms_v2_submissions', 'form_id', $form['id']),
			'answers' => $this->countRows('forms_v2_answers', 'submission_id', $form['submissions'][0]['id']),
		];
	}

	public function testRunDeletesExpiredFormsWithAllTheirData(): void {
		$all = ['form' => 1, 'questions' => 1, 'options' => 2, 'shares' => 1, 'submissions' => 1, 'answers' => 1];
		$this->assertSame($all, $this->rows(1));

		$job = \OCP\Server::get(PurgeTrashJob::class);
		$job->setLastRun(0);
		$job->start(\OCP\Server::get(IJobList::class));

		$this->assertSame(array_map(fn (): int => 0, $all), $this->rows(1));
		$this->assertSame($all, $this->rows(0));
		$this->assertSame($all, $this->rows(2));
	}
}
