<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Helper;

use OCA\Forms\Constants;
use OCA\Forms\Db\Question;
use OCA\Forms\Helper\JumpHelper;
use OCA\Forms\Tests\Unit\CorrelationIdsTrait;
use Test\TestCase;

class JumpHelperTest extends TestCase {
	use CorrelationIdsTrait;

	/**
	 * @param list<array{0: int, 1: string, 2: array, 3?: int}> $rows id, type, extra settings and order of each question
	 * @return list<Question>
	 */
	private static function questions(array $rows): array {
		return array_map(static function (array $row): Question {
			$question = new Question();
			$question->setId($row[0]);
			$question->setCorrelationId(self::q($row[0]));
			$question->setType($row[1]);
			$question->setExtraSettings($row[2]);
			$question->setOrder($row[3] ?? $row[0]);
			return $question;
		}, $rows);
	}

	public static function dataIsJumpTarget(): array {
		return [
			'correlation ID' => [self::q(1), true],
			'end of the form' => ['submit', true],
			'database id' => [1, false],
			'database id as string' => ['1', false],
			'uppercase UUID' => ['0193AB7E-0000-7000-8000-00000000000A', false],
			'UUID without dashes' => [str_replace('-', '', self::q(1)), false],
			'UUID with a trailing newline' => [self::q(1) . "\n", false],
			'null' => [null, false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataIsJumpTarget')]
	public function testIsJumpTarget(mixed $target, bool $expected): void {
		$this->assertSame($expected, JumpHelper::isJumpTarget($target));
	}

	public function testIsGoToValidRejectsTheOptionIdKey(): void {
		$this->assertTrue(JumpHelper::isGoToValid([['option' => self::o(11), 'target' => self::q(2)]], Constants::ANSWER_TYPE_MULTIPLEUNIQUE));
		$this->assertFalse(JumpHelper::isGoToValid([['optionId' => 11, 'target' => self::q(2)]], Constants::ANSWER_TYPE_MULTIPLEUNIQUE));
		$this->assertFalse(JumpHelper::isGoToValid([['option' => 11, 'target' => self::q(2)]], Constants::ANSWER_TYPE_MULTIPLEUNIQUE));
		$this->assertFalse(JumpHelper::isGoToValid([['option' => self::o(11), 'target' => 2]], Constants::ANSWER_TYPE_MULTIPLEUNIQUE));
	}

	public function testMapJumpsMapsOptionsAndKeepsTargets(): void {
		$extraSettings = [
			'allowOtherAnswer' => true,
			'next' => self::q(3),
			'goTo' => [
				['option' => self::o(11), 'target' => self::q(2)],
				['option' => self::o(12), 'target' => 'submit'],
				['option' => self::o(13), 'target' => self::q(2)],
				['other' => true, 'target' => self::q(3)],
			],
		];

		$this->assertSame([
			'allowOtherAnswer' => true,
			'next' => self::q(3),
			'goTo' => [
				['option' => self::o(110), 'target' => self::q(2)],
				['option' => self::o(120), 'target' => 'submit'],
				['other' => true, 'target' => self::q(3)],
			],
		], JumpHelper::mapJumps($extraSettings, [self::o(11) => self::o(110), self::o(12) => self::o(120)]));
	}

	public function testMapJumpsKeepsScaleValues(): void {
		$extraSettings = ['optionsHighest' => 7, 'goTo' => [['value' => 7, 'target' => self::q(2)], ['value' => 1, 'target' => 'submit']]];

		$this->assertSame($extraSettings, JumpHelper::mapJumps($extraSettings, []));
	}

	public function testMapJumpsRemovesNonArrayJumpsAndJumpsOfOtherOptions(): void {
		$this->assertSame(
			['goTo' => [['target' => [1]]]],
			JumpHelper::mapJumps(['goTo' => [5, ['option' => 11, 'target' => self::q(2)], ['target' => [1]]]], [self::o(11) => self::o(110)]),
		);
	}

	public function testRemoveDisallowedJumps(): void {
		$questions = self::questions([
			[1, Constants::ANSWER_TYPE_MULTIPLEUNIQUE, ['next' => self::q(3), 'goTo' => [['option' => self::o(11), 'target' => self::q(1)], ['option' => self::o(12), 'target' => 'submit']]]],
			[2, Constants::ANSWER_TYPE_MULTIPLEUNIQUE, ['shuffleOptions' => true, 'goTo' => [['option' => self::o(21), 'target' => self::q(1)], ['option' => self::o(22), 'target' => self::q(99)]]]],
			[3, Constants::ANSWER_TYPE_SHORT, ['next' => self::q(2)]],
			[4, Constants::ANSWER_TYPE_MULTIPLEUNIQUE, ['goTo' => []]],
		]);

		$changed = JumpHelper::removeDisallowedJumps($questions);

		$this->assertSame([$questions[0], $questions[1], $questions[2]], $changed);
		$this->assertSame(['next' => self::q(3), 'goTo' => [['option' => self::o(12), 'target' => 'submit']]], $questions[0]->getExtraSettings());
		$this->assertSame(['shuffleOptions' => true, 'goTo' => [['option' => self::o(22), 'target' => self::q(99)]]], $questions[1]->getExtraSettings());
		$this->assertSame([], $questions[2]->getExtraSettings());
		$this->assertSame(['goTo' => []], $questions[3]->getExtraSettings());
	}

	public function testRemoveDisallowedJumpsIntoTheMiddleOfAnotherSection(): void {
		$questions = self::questions([
			[1, Constants::ANSWER_TYPE_MULTIPLEUNIQUE, ['goTo' => [
				['option' => self::o(11), 'target' => self::q(2)],
				['option' => self::o(12), 'target' => self::q(3)],
				['option' => self::o(13), 'target' => self::q(4)],
				['option' => self::o(14), 'target' => self::q(6)],
				['option' => self::o(15), 'target' => self::q(5)],
				['option' => self::o(16), 'target' => 'submit'],
			]]],
			[2, Constants::ANSWER_TYPE_SHORT, ['next' => self::q(5)]],
			[3, Constants::ANSWER_TYPE_SECTION, []],
			[4, Constants::ANSWER_TYPE_SHORT, ['next' => self::q(6)]],
			[5, Constants::ANSWER_TYPE_SECTION, []],
			[6, Constants::ANSWER_TYPE_SHORT, []],
		]);

		$changed = JumpHelper::removeDisallowedJumps($questions);

		$this->assertSame([$questions[0], $questions[3]], $changed);
		$this->assertSame(['goTo' => [
			['option' => self::o(11), 'target' => self::q(2)],
			['option' => self::o(12), 'target' => self::q(3)],
			['option' => self::o(15), 'target' => self::q(5)],
			['option' => self::o(16), 'target' => 'submit'],
		]], $questions[0]->getExtraSettings());
		$this->assertSame(['next' => self::q(5)], $questions[1]->getExtraSettings());
		$this->assertSame([], $questions[3]->getExtraSettings());
	}

	public function testRemoveDisallowedJumpsOfASectionToAQuestion(): void {
		$questions = self::questions([
			[1, Constants::ANSWER_TYPE_SECTION, ['next' => self::q(2)]],
			[2, Constants::ANSWER_TYPE_SHORT, []],
			[3, Constants::ANSWER_TYPE_SECTION, ['next' => self::q(5)]],
			[4, Constants::ANSWER_TYPE_SHORT, []],
			[5, Constants::ANSWER_TYPE_SECTION, ['next' => 'submit']],
			[6, Constants::ANSWER_TYPE_SHORT, []],
		]);

		$changed = JumpHelper::removeDisallowedJumps($questions);

		$this->assertSame([$questions[0]], $changed);
		$this->assertSame([], $questions[0]->getExtraSettings());
		$this->assertSame(['next' => self::q(5)], $questions[2]->getExtraSettings());
		$this->assertSame(['next' => 'submit'], $questions[4]->getExtraSettings());
	}

	public function testRemoveInvalidJumpsOfCopies(): void {
		$questions = self::questions([
			[30, Constants::ANSWER_TYPE_SHORT, ['next' => self::q(10)], 3],
			[10, Constants::ANSWER_TYPE_MULTIPLEUNIQUE, ['goTo' => [
				['option' => self::o(7), 'target' => self::q(30)],
				['option' => self::o(8), 'target' => self::q(20)],
				['option' => self::o(9), 'target' => self::q(99)],
				['other' => true, 'target' => self::q(20)],
			], 'next' => self::q(30)], 1],
			[20, Constants::ANSWER_TYPE_MULTIPLEUNIQUE, ['shuffleOptions' => true], 2],
		]);

		$changed = JumpHelper::removeInvalidJumpsOfCopies($questions, [[], [self::o(7), self::o(9)], []]);

		$this->assertSame([$questions[0], $questions[1]], $changed);
		$this->assertSame([], $questions[0]->getExtraSettings());
		$this->assertSame(['goTo' => [['option' => self::o(7), 'target' => self::q(30)], ['other' => true, 'target' => self::q(20)]]], $questions[1]->getExtraSettings());
		$this->assertSame(['shuffleOptions' => true], $questions[2]->getExtraSettings());
	}

	public function testRemoveInvalidJumpsOfCopiesRemovesJumpsOutsideTheScale(): void {
		$questions = self::questions([
			[10, Constants::ANSWER_TYPE_LINEARSCALE, ['optionsLowest' => 1, 'optionsHighest' => 3, 'goTo' => [['value' => 0, 'target' => 'submit'], ['value' => 3, 'target' => 'submit'], ['value' => 4, 'target' => 'submit']]]],
		]);

		JumpHelper::removeInvalidJumpsOfCopies($questions, []);

		$this->assertSame(['optionsLowest' => 1, 'optionsHighest' => 3, 'goTo' => [['value' => 3, 'target' => 'submit']]], $questions[0]->getExtraSettings());
	}

	public function testRemoveInvalidJumpsOfCopiesReturnsOnlyChangedQuestions(): void {
		$questions = self::questions([
			[10, Constants::ANSWER_TYPE_MULTIPLEUNIQUE, ['goTo' => [['option' => self::o(7), 'target' => self::q(20)]]]],
			[20, Constants::ANSWER_TYPE_SHORT, ['next' => 'submit']],
		]);

		$this->assertSame([], JumpHelper::removeInvalidJumpsOfCopies($questions, [[self::o(7)], []]));
		$this->assertSame(['goTo' => [['option' => self::o(7), 'target' => self::q(20)]]], $questions[0]->getExtraSettings());
	}

	public function testRemoveInvalidJumpsOfCopiesWithoutJumpsLeavesTheQuestionsAlone(): void {
		$questions = self::questions([[10, Constants::ANSWER_TYPE_MULTIPLEUNIQUE, ['shuffleOptions' => true]]]);

		$this->assertSame([], JumpHelper::removeInvalidJumpsOfCopies($questions, []));
		$this->assertSame(['shuffleOptions' => true], $questions[0]->getExtraSettings());
	}

	public function testRemoveInvalidJumpsOfCopiesDropsJumpsPerAnswerWithAnInvalidStructure(): void {
		$questions = self::questions([
			[10, Constants::ANSWER_TYPE_MULTIPLEUNIQUE, ['goTo' => [
				['option' => self::o(7), 'target' => self::q(20), 'label' => 'x'],
				['target' => self::q(20)],
				['option' => self::o(7), 'target' => 'submit'],
				['option' => self::o(7), 'target' => self::q(20)],
				['optionId' => 7, 'target' => self::q(20)],
				['other' => true, 'target' => 20],
				['other' => true, 'target' => self::q(20)],
			]]],
			[20, Constants::ANSWER_TYPE_SHORT, ['goTo' => [['option' => self::o(7), 'target' => 'submit']], 'next' => 'submit']],
		]);

		$this->assertSame($questions, JumpHelper::removeInvalidJumpsOfCopies($questions, [[self::o(7)], []]));
		$this->assertSame(['goTo' => [['option' => self::o(7), 'target' => 'submit'], ['other' => true, 'target' => self::q(20)]]], $questions[0]->getExtraSettings());
		$this->assertSame(['next' => 'submit'], $questions[1]->getExtraSettings());
	}
}
