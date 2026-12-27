<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Integration\DB;

use OCA\Forms\Constants;
use OCA\Forms\Db\AnswerMapper;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\Submission;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Tests\Integration\IntegrationBase;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;

/**
 * @group DB
 */
class SubmissionMapperTest extends IntegrationBase {
	private SubmissionMapper $submissionMapper;

	protected array $users = [
		'test' => 'Test user',
		'user1' => 'User One',
		'user2' => 'User Two',
	];

	private function setTestForms() {
		$this->testForms = [
			[
				'hash' => 'test_form_1',
				'title' => 'Test Form 1',
				'description' => 'Form for submission testing',
				'owner_id' => 'test',
				'access_enum' => 0,
				'created' => 12345,
				'expires' => 0,
				'state' => 0,
				'is_anonymous' => false,
				'submit_multiple' => true,
				'show_expiration' => false,
				'last_updated' => 123456789,
				'submission_message' => '',
				'file_id' => null,
				'file_format' => null,
				'allow_comments' => false,
				'questions' => [
					[
						'type' => 'short',
						'text' => 'First Question?',
						'isRequired' => true,
						'name' => '',
						'order' => 1,
						'options' => [],
						'accept' => [],
						'description' => 'Please answer this.',
						'extraSettings' => []
					],
					[
						'type' => 'short',
						'text' => 'Deleted Question?',
						'isRequired' => false,
						'name' => '',
						'order' => 0,
						'options' => [],
						'accept' => [],
						'description' => '',
						'extraSettings' => []
					]
				],
				'shares' => [],
				'submissions' => [
					[
						'userId' => 'user1',
						'timestamp' => 100000,
						'answers' => [
							[
								'questionIndex' => 0,
								'text' => 'Answer 1'
							]
						]
					],
					[
						'userId' => 'user1',
						'timestamp' => 100001,
						'answers' => [
							[
								'questionIndex' => 0,
								'text' => 'Answer 2'
							],
							[
								'questionIndex' => 1,
								'text' => 'Deleted term'
							]
						]
					],
					[
						'userId' => 'user2',
						'timestamp' => 100002,
						'answers' => [
							[
								'questionIndex' => 0,
								'text' => 'Search term'
							]
						]
					]
				]
			],
			[
				'hash' => 'test_form_2',
				'title' => 'Test Form 2',
				'description' => 'Empty form',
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
				'questions' => [],
				'shares' => [],
				'submissions' => []
			]
		];
	}

	public function setUp(): void {
		$this->setTestForms();
		parent::setUp();

		$db = \OCP\Server::get(IDBConnection::class);
		$answerMapper = \OCP\Server::get(\OCA\Forms\Db\AnswerMapper::class);
		$questionMapper = \OCP\Server::get(\OCA\Forms\Db\QuestionMapper::class);
		$filePathHelper = \OCP\Server::get(\OCA\Forms\Helper\FilePathHelper::class);
		$logger = \OCP\Server::get(\Psr\Log\LoggerInterface::class);
		$this->submissionMapper = new SubmissionMapper($db, $answerMapper, $questionMapper, $filePathHelper, $logger);
	}

	public function testFindByFormBasic(): void {
		$submissions = $this->submissionMapper->findByForm($this->testForms[0]['id']);

		$this->assertCount(3, $submissions);
		$this->assertEquals('user2', $submissions[0]->getUserId());
		$this->assertEquals(100002, $submissions[0]->getTimestamp());
	}

	public function testFindByFormWithUser(): void {
		$submissions = $this->submissionMapper->findByForm($this->testForms[0]['id'], 'user1');

		$this->assertCount(2, $submissions);
		foreach ($submissions as $submission) {
			$this->assertEquals('user1', $submission->getUserId());
		}
	}

	public function testFindByFormWithUserIdZero(): void {
		$formId = $this->testForms[0]['id'];

		$this->assertSame([], $this->submissionMapper->findByForm($formId, '0'));
		$this->assertSame(0, $this->submissionMapper->countSubmissions($formId, '0'));
	}

	public function testAnonymizeByUser(): void {
		$this->submissionMapper->anonymizeByUser('user1');

		$this->assertSame([], $this->submissionMapper->findByForm($this->testForms[0]['id'], 'user1'));

		$userIds = array_map(static fn ($submission) => $submission->getUserId(), $this->submissionMapper->findByForm($this->testForms[0]['id']));
		$this->assertCount(3, $userIds);
		$this->assertContains('user2', $userIds);
		$anonIds = array_values(array_filter($userIds, static fn (string $userId): bool => str_starts_with($userId, 'anon-user-')));
		$this->assertCount(2, $anonIds);
		$this->assertNotSame($anonIds[0], $anonIds[1]);
	}

	public function testFindByFormWithSearchQuery(): void {
		$submissions = $this->submissionMapper->findByForm($this->testForms[0]['id'], null, 'Search term');

		$this->assertCount(1, $submissions);
		$this->assertEquals('user2', $submissions[0]->getUserId());
	}

	public function testFindByFormSearchSkipsAnswersToDeletedQuestions(): void {
		$this->assertCount(0, $this->submissionMapper->findByForm($this->testForms[0]['id'], null, 'Deleted term'));
	}

	public function testFindByFormWithLimit(): void {
		$submissions = $this->submissionMapper->findByForm($this->testForms[0]['id'], null, null, 2);

		$this->assertCount(2, $submissions);
	}

	public function testFindByFormWithOffset(): void {
		$submissions = $this->submissionMapper->findByForm($this->testForms[0]['id'], null, null, null, 1);

		$this->assertCount(2, $submissions);
	}

	public function testFindByFormPagesSubmissionsOfTheSameSecondOnce(): void {
		$formId = $this->testForms[1]['id'];
		$submissionIds = [];
		for ($i = 0; $i < 45; $i++) {
			$submission = new Submission();
			$submission->setFormId($formId);
			$submission->setUserId('user' . $i);
			$submission->setTimestamp(200000);
			$submissionIds[] = $this->submissionMapper->insert($submission)->getId();
		}

		$pagedIds = [];
		foreach ([0, 20, 40] as $offset) {
			foreach ($this->submissionMapper->findByForm($formId, null, null, 20, $offset) as $submission) {
				$pagedIds[] = $submission->getId();
			}
		}

		rsort($submissionIds);
		$this->assertSame($submissionIds, $pagedIds);
	}

	public function testCountSubmissionsUpTo(): void {
		$formId = $this->testForms[0]['id'];
		$submissionIds = array_map(fn ($submission) => $submission->getId(), $this->submissionMapper->findByForm($formId));
		sort($submissionIds);

		$this->assertSame(1, $this->submissionMapper->countSubmissionsUpTo($formId, $submissionIds[0]));
		$this->assertSame(2, $this->submissionMapper->countSubmissionsUpTo($formId, $submissionIds[1]));
		$this->assertSame(3, $this->submissionMapper->countSubmissionsUpTo($formId, $submissionIds[2] + 1000));
		$this->assertSame(0, $this->submissionMapper->countSubmissionsUpTo($this->testForms[1]['id'], $submissionIds[2]));
	}

	public static function dataTimestampFilters(): array {
		return [
			'before excludes its own timestamp' => [100001, null, [100000]],
			'after includes its own timestamp' => [null, 100001, [100002, 100001]],
			'range' => [100002, 100001, [100001]],
			'empty range' => [100001, 100001, []],
		];
	}

	/**
	 * @dataProvider dataTimestampFilters
	 */
	public function testFindAndCountByFormWithTimestampFilters(?int $before, ?int $after, array $expectedTimestamps): void {
		$formId = $this->testForms[0]['id'];
		$submissions = $this->submissionMapper->findByForm($formId, before: $before, after: $after);

		$this->assertSame($expectedTimestamps, array_map(fn ($submission) => $submission->getTimestamp(), $submissions));
		$this->assertSame(count($expectedTimestamps), $this->submissionMapper->countSubmissions($formId, before: $before, after: $after));
	}

	public function testFindAndCountByFormWithTimestampAndUserFilters(): void {
		$formId = $this->testForms[0]['id'];

		$this->assertCount(1, $this->submissionMapper->findByForm($formId, 'user1', after: 100001));
		$this->assertSame(1, $this->submissionMapper->countSubmissions($formId, 'user1', after: 100001));
		$this->assertSame(0, $this->submissionMapper->countSubmissions($formId, 'user2', before: 100002));
	}

	public function testCountSubmissionsBasic(): void {
		$count = $this->submissionMapper->countSubmissions($this->testForms[0]['id']);

		$this->assertEquals(3, $count);
	}

	public function testCountSubmissionsWithUser(): void {
		$count = $this->submissionMapper->countSubmissions($this->testForms[0]['id'], 'user1');

		$this->assertEquals(2, $count);
	}

	public function testCountSubmissionsWithSearch(): void {
		$count = $this->submissionMapper->countSubmissions($this->testForms[0]['id'], null, 'Search term');

		$this->assertEquals(1, $count);
	}

	public function testCountSubmissionsWithSearchCountsEachSubmissionOnce(): void {
		$this->assertSame(2, $this->submissionMapper->countSubmissions($this->testForms[0]['id'], null, 'user1'));
	}

	public function testCountSubmissionsSearchSkipsAnswersToDeletedQuestions(): void {
		$this->assertEquals(0, $this->submissionMapper->countSubmissions($this->testForms[0]['id'], null, 'Deleted term'));
	}

	public function testCountSubmissionsEmptyForm(): void {
		$count = $this->submissionMapper->countSubmissions($this->testForms[1]['id']);

		$this->assertEquals(0, $count);
	}

	public function testCountSubmissionsByForms(): void {
		$counts = $this->submissionMapper->countSubmissionsByForms([
			$this->testForms[0]['id'],
			$this->testForms[1]['id'],
		]);

		$this->assertEquals([$this->testForms[0]['id'] => 3], $counts);
	}

	public function testCountSubmissionsByFormsWithUser(): void {
		$counts = $this->submissionMapper->countSubmissionsByForms([
			$this->testForms[0]['id'],
			$this->testForms[1]['id'],
		], 'user1');

		$this->assertEquals([$this->testForms[0]['id'] => 2], $counts);
	}

	public function testHasFormSubmissionsByUser(): void {
		$form = Form::fromParams(['id' => $this->testForms[0]['id']]);

		$this->assertTrue($this->submissionMapper->hasFormSubmissionsByUser($form, 'user2'));
		$this->assertFalse($this->submissionMapper->hasFormSubmissionsByUser($form, 'user3'));
	}

	public function testHasMultipleFormSubmissionsByUser(): void {
		$form = Form::fromParams(['id' => $this->testForms[0]['id']]);

		$this->assertTrue($this->submissionMapper->hasMultipleFormSubmissionsByUser($form, 'user1'));
		$this->assertFalse($this->submissionMapper->hasMultipleFormSubmissionsByUser($form, 'user2'));
	}

	public function testHasAnswersWithFiles(): void {
		$formId = $this->testForms[0]['id'];
		$this->assertFalse($this->submissionMapper->hasAnswersWithFiles($formId));

		$answerMapper = \OCP\Server::get(\OCA\Forms\Db\AnswerMapper::class);
		$answer = $answerMapper->findBySubmission($this->testForms[0]['submissions'][0]['id'])[0];
		$answer->setFileId(5);
		$answerMapper->update($answer);

		$this->assertTrue($this->submissionMapper->hasAnswersWithFiles($formId));
		$this->assertFalse($this->submissionMapper->hasAnswersWithFiles($this->testForms[1]['id']));
	}

	public function testCountSubmissionsByFormsEmptyList(): void {
		$this->assertEquals([], $this->submissionMapper->countSubmissionsByForms([]));
	}

	public function testDeleteById(): void {
		// Get the first submission from the form
		$submissions = $this->submissionMapper->findByForm($this->testForms[0]['id']);
		$this->assertCount(3, $submissions);

		$submissionToDelete = $submissions[0];
		$submissionId = $submissionToDelete->getId();

		// Get the form
		$form = \OCA\Forms\Db\Form::fromParams([
			'id' => $this->testForms[0]['id'],
			'ownerId' => 'test',
		]);

		// Delete the submission
		$this->submissionMapper->deleteById($form, $submissionId);

		// Verify the submission is deleted
		$remainingSubmissions = $this->submissionMapper->findByForm($this->testForms[0]['id']);
		$this->assertCount(2, $remainingSubmissions);

		// Verify the deleted submission is not in the remaining list
		$remainingIds = array_map(fn ($s) => $s->getId(), $remainingSubmissions);
		$this->assertNotContains($submissionId, $remainingIds);
	}

	public function testDeleteByFormDeletesAnswersAndUploadFolders(): void {
		$formId = $this->testForms[0]['id'];
		$form = Form::fromParams([
			'id' => $formId,
			'ownerId' => 'test',
		]);
		$submissionIds = array_map(fn ($submission) => $submission->getId(), $this->submissionMapper->findByForm($formId));
		$otherSubmissionId = max($submissionIds) + 1000;

		self::loginAsUser('test');
		$userFolder = \OCP\Server::get(IRootFolder::class)->getUserFolder('test');
		$formsFolder = $userFolder->newFolder(Constants::FILES_FOLDER);
		$formFolder = $formsFolder->newFolder($formId . ' - Test Form 1');
		$renamedFormFolder = $formsFolder->newFolder($formId . ' - Old title');
		$movedFolder = $userFolder->newFolder('Moved uploads ' . $formId);
		try {
			$formFolder->newFolder((string)$submissionIds[0])->newFolder('1 - Upload');
			$formFolder->newFolder((string)$submissionIds[1]);
			$renamedFormFolder->newFolder((string)$submissionIds[2]);
			$formFolder->newFolder((string)$otherSubmissionId);
			$movedFolder->newFolder((string)$submissionIds[0]);

			$this->submissionMapper->deleteByForm($form);

			$this->assertCount(0, $this->submissionMapper->findByForm($formId));
			$this->assertSame([], \OCP\Server::get(\OCA\Forms\Db\AnswerMapper::class)->findBySubmissions($submissionIds));
			foreach ($submissionIds as $submissionId) {
				$this->assertFalse($formFolder->nodeExists((string)$submissionId));
				$this->assertFalse($renamedFormFolder->nodeExists((string)$submissionId));
			}
			$this->assertTrue($formFolder->nodeExists((string)$otherSubmissionId));
			$this->assertTrue($movedFolder->nodeExists((string)$submissionIds[0]));
		} finally {
			$formFolder->delete();
			$renamedFormFolder->delete();
			$movedFolder->delete();
			self::logout();
		}
	}

	/** @return array<string, array{string, int}> the method of the helper that fails, the number of submissions left */
	public static function dataUnavailableFiles(): array {
		return [
			'one submission' => ['getSubmissionFolder', 2],
			'all submissions' => ['getAllFormFolders', 0],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataUnavailableFiles')]
	public function testDeletesFilesLaterThatAreNotAvailable(string $method, int $left): void {
		$form = Form::fromParams(['id' => $this->testForms[0]['id'], 'ownerId' => 'test']);
		$filePathHelper = $this->createMock(FilePathHelper::class);
		$filePathHelper->method($method)->willThrowException(new TeamFolderNotAvailableException());
		$filePathHelper->expects($this->once())->method('deleteFilesLater')->with($form);
		$mapper = new SubmissionMapper(
			\OCP\Server::get(IDBConnection::class),
			\OCP\Server::get(AnswerMapper::class),
			\OCP\Server::get(\OCA\Forms\Db\QuestionMapper::class),
			$filePathHelper,
			$this->createMock(\Psr\Log\LoggerInterface::class),
		);

		if ($left === 0) {
			$mapper->deleteByForm($form);
		} else {
			$mapper->deleteById($form, $mapper->findByForm($form->getId())[0]->getId());
		}

		$this->assertCount($left, $mapper->findByForm($form->getId()));
	}

	public function testDeleteByFormWithoutSubmissionsKeepsOtherForms(): void {
		$this->assertSame(0, $this->submissionMapper->deleteByForm(Form::fromParams([
			'id' => $this->testForms[1]['id'],
			'ownerId' => 'test',
		])));

		$this->assertCount(0, $this->submissionMapper->findByForm($this->testForms[1]['id']));
		$this->assertCount(3, $this->submissionMapper->findByForm($this->testForms[0]['id']));
	}

	public function testDeleteBySubmissionsKeepsAnswersOfOtherSubmissions(): void {
		$answerMapper = \OCP\Server::get(\OCA\Forms\Db\AnswerMapper::class);
		$submissionIds = array_map(fn ($submission) => $submission->getId(), $this->submissionMapper->findByForm($this->testForms[0]['id']));

		$answerMapper->deleteBySubmissions([$submissionIds[1], $submissionIds[2], $submissionIds[1]]);

		$this->assertSame([], $answerMapper->findBySubmissions([$submissionIds[1], $submissionIds[2]]));
		$this->assertCount(1, $answerMapper->findBySubmissions([$submissionIds[0]]));
	}

	/**
	 * @param callable(list<int>): void $deleteAnswers runs in place of AnswerMapper::deleteBySubmissions()
	 */
	private function createSubmissionMapperWithAnswerDelete(callable $deleteAnswers): SubmissionMapper {
		$answerMapper = $this->createMock(AnswerMapper::class);
		$answerMapper->method('deleteBySubmissions')->willReturnCallback($deleteAnswers);
		return new SubmissionMapper(
			\OCP\Server::get(IDBConnection::class),
			$answerMapper,
			\OCP\Server::get(\OCA\Forms\Db\QuestionMapper::class),
			\OCP\Server::get(\OCA\Forms\Helper\FilePathHelper::class),
			\OCP\Server::get(\Psr\Log\LoggerInterface::class),
		);
	}

	public function testDeleteByFormRollsBackDeletedAnswersOnFailure(): void {
		$formId = $this->testForms[0]['id'];
		$answerMapper = \OCP\Server::get(AnswerMapper::class);
		$submissionIds = array_map(fn ($submission) => $submission->getId(), $this->submissionMapper->findByForm($formId));
		$mapper = $this->createSubmissionMapperWithAnswerDelete(function (array $ids) use ($answerMapper): void {
			$answerMapper->deleteBySubmissions($ids);
			throw new \RuntimeException('Simulated database failure');
		});

		try {
			$mapper->deleteByForm(Form::fromParams(['id' => $formId, 'ownerId' => 'test']));
			$this->fail('The simulated failure was not passed on');
		} catch (\RuntimeException $e) {
			$this->assertSame('Simulated database failure', $e->getMessage());
		}

		$this->assertCount(3, $this->submissionMapper->findByForm($formId));
		$this->assertCount(4, $answerMapper->findBySubmissions($submissionIds));
	}

	public function testDeleteByFormBeforeRollsBackDeletedAnswersOnFailure(): void {
		$formId = $this->testForms[0]['id'];
		$answerMapper = \OCP\Server::get(AnswerMapper::class);
		$submissionIds = array_map(fn ($submission) => $submission->getId(), $this->submissionMapper->findByForm($formId));
		$mapper = $this->createSubmissionMapperWithAnswerDelete(function (array $ids) use ($answerMapper): void {
			$answerMapper->deleteBySubmissions($ids);
			throw new \RuntimeException('Simulated database failure');
		});

		try {
			$mapper->deleteByForm(Form::fromParams(['id' => $formId, 'ownerId' => 'test']), 100002);
			$this->fail('The simulated failure was not passed on');
		} catch (\RuntimeException $e) {
			$this->assertSame('Simulated database failure', $e->getMessage());
		}

		$this->assertCount(3, $this->submissionMapper->findByForm($formId));
		$this->assertCount(4, $answerMapper->findBySubmissions($submissionIds));
	}

	public function testDeleteByFormKeepsSubmissionsCreatedWhileDeleting(): void {
		$formId = $this->testForms[0]['id'];
		$answerMapper = \OCP\Server::get(AnswerMapper::class);
		$newSubmission = null;
		$mapper = $this->createSubmissionMapperWithAnswerDelete(function (array $ids) use ($answerMapper, $formId, &$newSubmission): void {
			$submission = new Submission();
			$submission->setFormId($formId);
			$submission->setUserId('user2');
			$submission->setTimestamp(100003);
			$newSubmission = $this->submissionMapper->insert($submission);
			$answerMapper->deleteBySubmissions($ids);
		});

		$mapper->deleteByForm(Form::fromParams(['id' => $formId, 'ownerId' => 'test']));

		$remaining = $this->submissionMapper->findByForm($formId);
		$this->assertCount(1, $remaining);
		$this->assertSame($newSubmission->getId(), $remaining[0]->getId());
	}

	public function testDeleteByFormBeforeKeepsNewerSubmissions(): void {
		$formId = $this->testForms[0]['id'];
		$submissions = $this->submissionMapper->findByForm($formId);
		$keptId = $submissions[0]->getId();
		$deletedIds = [$submissions[1]->getId(), $submissions[2]->getId()];

		self::loginAsUser('test');
		$formFolder = \OCP\Server::get(IRootFolder::class)->getUserFolder('test')
			->newFolder(Constants::FILES_FOLDER)
			->newFolder($formId . ' - Test Form 1');
		try {
			$formFolder->newFolder((string)$keptId);
			$formFolder->newFolder((string)$deletedIds[0]);

			$this->assertSame(2, $this->submissionMapper->deleteByForm(Form::fromParams([
				'id' => $formId,
				'ownerId' => 'test',
			]), 100002));

			$remaining = $this->submissionMapper->findByForm($formId);
			$this->assertCount(1, $remaining);
			$this->assertSame($keptId, $remaining[0]->getId());
			$answerMapper = \OCP\Server::get(\OCA\Forms\Db\AnswerMapper::class);
			$this->assertSame([], $answerMapper->findBySubmissions($deletedIds));
			$this->assertCount(1, $answerMapper->findBySubmissions([$keptId]));
			$this->assertTrue($formFolder->nodeExists((string)$keptId));
			$this->assertFalse($formFolder->nodeExists((string)$deletedIds[0]));
		} finally {
			$formFolder->delete();
			self::logout();
		}
	}
}
