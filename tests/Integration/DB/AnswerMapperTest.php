<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Integration\DB;

use OCA\Forms\Db\Answer;
use OCA\Forms\Db\AnswerMapper;
use Test\TestCase;

/**
 * @group DB
 */
class AnswerMapperTest extends TestCase {
	private const SUBMISSION = 987654;

	private AnswerMapper $answerMapper;

	public function setUp(): void {
		parent::setUp();

		$this->answerMapper = \OCP\Server::get(AnswerMapper::class);
		foreach ([[self::SUBMISSION, 1], [self::SUBMISSION, 2], [self::SUBMISSION, 3], [self::SUBMISSION + 1, 1]] as [$submissionId, $questionId]) {
			$answer = new Answer();
			$answer->setSubmissionId($submissionId);
			$answer->setQuestionId($questionId);
			$answer->setText('Answer');
			$this->answerMapper->insert($answer);
		}
	}

	public function tearDown(): void {
		$this->answerMapper->deleteBySubmissions([self::SUBMISSION, self::SUBMISSION + 1]);
		parent::tearDown();
	}

	public static function dataDeleteBySubmission(): array {
		return [
			'all answers' => [null, []],
			'answers to some questions' => [[1, 3], [2]],
			'more questions than fit into one query' => [range(2, 1500), [1]],
			'no question' => [[], [1, 2, 3]],
		];
	}

	/**
	 * @dataProvider dataDeleteBySubmission
	 */
	public function testDeleteBySubmission(?array $questionIds, array $expected): void {
		$this->answerMapper->deleteBySubmission(self::SUBMISSION, $questionIds);

		$kept = array_map(static fn (Answer $answer): int => $answer->getQuestionId(), $this->answerMapper->findBySubmission(self::SUBMISSION));
		sort($kept);
		$this->assertSame($expected, $kept);
		$this->assertCount(1, $this->answerMapper->findBySubmission(self::SUBMISSION + 1));
	}
}
