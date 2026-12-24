<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Helper;

use OCA\Forms\Constants;
use OCA\Forms\Db\Answer;
use OCA\Forms\Db\Option;
use OCA\Forms\Db\Question;
use OCA\Forms\Helper\AnswerKeys;
use OCA\Forms\Tests\Unit\CorrelationIdsTrait;
use Test\TestCase;

class AnswerKeysTest extends TestCase {
	use CorrelationIdsTrait;

	private static function question(int $id, string $type, string $name = ''): Question {
		$question = new Question();
		$question->setId($id);
		$question->setCorrelationId(self::q($id));
		$question->setType($type);
		$question->setName($name);
		return $question;
	}

	private static function option(int $id, int $questionId, ?string $name = null): Option {
		$option = new Option();
		$option->setId($id);
		$option->setCorrelationId(self::o($id));
		$option->setQuestionId($questionId);
		$option->setName($name);
		return $option;
	}

	private static function answer(int $questionId, string $text, ?int $optionId = null): Answer {
		$answer = new Answer();
		$answer->setId(1);
		$answer->setSubmissionId(9);
		$answer->setQuestionId($questionId);
		$answer->setText($text);
		$answer->setOptionId($optionId);
		return $answer;
	}

	private static function keys(): AnswerKeys {
		return new AnswerKeys([
			self::question(1, Constants::ANSWER_TYPE_SHORT, 'email'),
			self::question(2, Constants::ANSWER_TYPE_MULTIPLE, 'colour'),
			self::question(3, Constants::ANSWER_TYPE_SHORT, 'twice'),
			self::question(4, Constants::ANSWER_TYPE_SHORT, 'twice'),
			self::question(5, Constants::ANSWER_TYPE_SHORT, 'Not Valid'),
			self::question(6, Constants::ANSWER_TYPE_GRID),
			self::question(7, Constants::ANSWER_TYPE_RANKING),
			self::question(8, Constants::ANSWER_TYPE_DATEPOLL),
		], [
			self::option(21, 2, 'red'),
			self::option(22, 2),
			self::option(61, 6, 'row'),
			self::option(62, 6, 'yes'),
			self::option(71, 7, 'first'),
			self::option(72, 7, 'first'),
			self::option(81, 8, 'slot'),
		]);
	}

	public function testUsesValidUniqueNamesElseTheCorrelationId(): void {
		$keys = self::keys();

		$this->assertSame('email', $keys->questionKey(1));
		$this->assertSame(self::q(3), $keys->questionKey(3));
		$this->assertSame(self::q(5), $keys->questionKey(5));
		$this->assertSame(self::q(6), $keys->questionKey(6));
		$this->assertNull($keys->questionKey(99));
		$this->assertSame('red', $keys->optionKey(21));
		$this->assertSame(self::o(22), $keys->optionKey(22));
		$this->assertSame(self::o(71), $keys->optionKey(71));
	}

	public function testAnnotatesAnswersWithCorrelationIds(): void {
		$keys = self::keys();

		$this->assertSame(self::q(2), $keys->annotate(self::answer(2, 'Red', 21))['questionCorrelationId']);
		$this->assertSame(self::o(21), $keys->annotate(self::answer(2, 'Red', 21))['optionCorrelationId']);
		$this->assertArrayNotHasKey('optionCorrelationId', $keys->annotate(self::answer(2, 'Teal')));
		$this->assertArrayNotHasKey('optionCorrelationId', $keys->annotate(self::answer(2, 'Removed', 99)));
	}

	public function testGroupsAnswersByKey(): void {
		$byKey = self::keys()->byKey([
			self::answer(1, 'jane@example.com'),
			self::answer(2, 'Red', 21),
			self::answer(2, 'Blue', 22),
			self::answer(2, 'Teal'),
			self::answer(2, 'Removed', 99),
			self::answer(6, '{"61":62,"68":62}'),
			self::answer(7, '[72,79,71]'),
			self::answer(8, '{"81":"yes","89":"no"}'),
			self::answer(8, '{"89":"maybe"}'),
			self::answer(7, '[79]'),
			self::answer(99, 'Unknown question'),
		]);

		$this->assertSame([
			'email' => ['jane@example.com'],
			'colour' => ['red', self::o(22), ['other' => 'Teal'], ['deleted' => 'Removed']],
			self::q(6) => [['row' => 'yes']],
			self::q(7) => [[self::o(72), self::o(71)]],
			self::q(8) => [['slot' => 'yes']],
		], $byKey);
	}

	public function testMapsOptionIdsOfGridRankingAndDatePollAnswers(): void {
		$map = static fn (int|string $id): int|string => is_int($id) ? 'o' . $id : $id;

		$this->assertSame(['o1', 'o2'], AnswerKeys::mapOptionIds([1, 2], $map));
		$this->assertSame(['o1' => ['o2', 'o3']], AnswerKeys::mapOptionIds([1 => [2, 3]], $map));
		$this->assertSame(['o1' => ['o2' => 5]], AnswerKeys::mapOptionIds([1 => [2 => 5]], $map));
		$this->assertSame(['o1' => 'yes'], AnswerKeys::mapOptionIds([1 => 'yes'], $map));

		$drop = static fn (int|string $id): int|string|null => $id === 9 ? null : $map($id);
		$this->assertSame(['o1', 'o2'], AnswerKeys::mapOptionIds([1, 9, 2], $drop));
		$this->assertSame(['o1' => ['o2']], AnswerKeys::mapOptionIds([1 => [9, 2], 9 => [2]], $drop));
		$this->assertSame(['o1' => ['o2' => 5]], AnswerKeys::mapOptionIds([1 => [2 => 5, 9 => 6]], $drop));
		$this->assertSame(['o1' => 'o2'], AnswerKeys::mapOptionIds([1 => 2, 3 => 9], $drop));
	}
}
