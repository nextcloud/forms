<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Helper;

use OCA\Forms\Constants;
use OCA\Forms\Db\Question;
use OCA\Forms\Service\FormsService;

/**
 * The rules of jumps between questions: validating, copying and removing them
 */
final class JumpHelper {
	/**
	 * Whether the value is a correlation ID: a UUID in canonical lowercase form
	 *
	 * @param mixed $value the value
	 */
	public static function isCorrelationId(mixed $value): bool {
		return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $value) === 1;
	}

	/**
	 * Whether the value is a jump target: the correlation ID of a question or the end of the form
	 *
	 * @param mixed $target the value
	 */
	public static function isJumpTarget(mixed $target): bool {
		return $target === Constants::JUMP_TARGET_SUBMIT || self::isCorrelationId($target);
	}

	/**
	 * Whether the value is a list of jumps per answer, at most one per answer
	 *
	 * @param mixed $goTo the value of `goTo`
	 * @param string $questionType the question type
	 */
	public static function isGoToValid(mixed $goTo, string $questionType): bool {
		if (!is_array($goTo) || !array_is_list($goTo)) {
			return false;
		}

		$answers = [];
		foreach ($goTo as $jump) {
			$answer = self::getJumpAnswer($jump, $questionType);
			if ($answer === null || isset($answers[$answer])) {
				return false;
			}
			$answers[$answer] = true;
		}

		return true;
	}

	/**
	 * The answer of a jump per answer with one answer key and a target: `value:<value>` for a value from 0 to 10 of a linear scale, `option:<correlation ID>` for an option, `other` for the answer "Other" of a radio question
	 *
	 * @param mixed $jump the jump
	 * @param string $questionType the question type
	 * @return ?string the answer, `null` for a jump with an invalid structure or for an answer the question type has no jumps for
	 */
	private static function getJumpAnswer(mixed $jump, string $questionType): ?string {
		if (!is_array($jump) || count($jump) !== 2 || !self::isJumpTarget($jump['target'] ?? null)) {
			return null;
		}
		if ($questionType === Constants::ANSWER_TYPE_LINEARSCALE) {
			return is_int($jump['value'] ?? null) && $jump['value'] >= 0 && $jump['value'] <= 10 ? 'value:' . $jump['value'] : null;
		}
		if (self::isCorrelationId($jump['option'] ?? null)) {
			return 'option:' . $jump['option'];
		}
		if (($jump['other'] ?? null) === true && $questionType === Constants::ANSWER_TYPE_MULTIPLEUNIQUE) {
			return 'other';
		}
		return null;
	}

	/**
	 * The extra settings of a copied question, with its jumps per option pointing at the copied options and its targets kept.
	 * Jumps whose option has no copy are removed.
	 *
	 * @param array $extraSettings the extra settings of the original question
	 * @param array<string, string> $optionMap the correlation IDs of the copied options by correlation ID of the original option
	 * @return array the extra settings of the copy
	 */
	public static function mapJumps(array $extraSettings, array $optionMap): array {
		if (!is_array($extraSettings['goTo'] ?? null)) {
			return $extraSettings;
		}

		$goTo = [];
		foreach ($extraSettings['goTo'] as $jump) {
			if (!is_array($jump)) {
				continue;
			}
			if (array_key_exists('option', $jump)) {
				$jump['option'] = is_string($jump['option']) ? ($optionMap[$jump['option']] ?? null) : null;
				if ($jump['option'] === null) {
					continue;
				}
			}
			$goTo[] = $jump;
		}
		$extraSettings['goTo'] = $goTo;

		return $extraSettings;
	}

	/**
	 * Remove from copied or imported questions the jumps to questions that are not in the form, for options that are not options of the question,
	 * jumps per answer with an invalid structure or for an answer with a jump already, `goTo` or `next` on question types without it,
	 * jumps outside the scale and the jumps that removeDisallowedJumps() removes
	 *
	 * @param list<Question> $questions the copied or imported questions of the form
	 * @param list<list<string>> $optionCorrelationIds the correlation IDs of the options of each question, in the order of `$questions`
	 * @return list<Question> the questions whose jumps were removed, with their new extra settings set
	 */
	public static function removeInvalidJumpsOfCopies(array $questions, array $optionCorrelationIds): array {
		$originalSettings = array_map(static fn (Question $question): array => $question->getExtraSettings(), $questions);
		$questionCorrelationIds = array_map(static fn (Question $question): ?string => $question->getCorrelationId(), $questions);
		$isTargetOfForm = static fn (mixed $target): bool => $target === Constants::JUMP_TARGET_SUBMIT
			|| (self::isCorrelationId($target) && in_array($target, $questionCorrelationIds, true));

		$questionsWithJumps = [];
		foreach ($questions as $index => $question) {
			$extraSettings = $question->getExtraSettings();
			if (!array_key_exists('goTo', $extraSettings) && !array_key_exists('next', $extraSettings)) {
				continue;
			}

			$allowed = FormsService::getAllowedExtraSettings($question->getType());
			if (!isset($allowed['next']) || !$isTargetOfForm($extraSettings['next'] ?? null)) {
				unset($extraSettings['next']);
			}
			if (isset($allowed['goTo']) && is_array($extraSettings['goTo'] ?? null)) {
				$options = $optionCorrelationIds[$index] ?? [];
				$goTo = [];
				foreach ($extraSettings['goTo'] as $jump) {
					$answer = self::getJumpAnswer($jump, $question->getType());
					if ($answer === null || isset($goTo[$answer]) || !$isTargetOfForm($jump['target'])
						|| (isset($jump['option']) && !in_array($jump['option'], $options, true))) {
						continue;
					}
					$goTo[$answer] = $jump;
				}
				$extraSettings['goTo'] = array_values($goTo);
			} else {
				unset($extraSettings['goTo']);
			}

			$question->setExtraSettings($extraSettings);
			self::removeJumpsOutsideScale($question);
			$questionsWithJumps[] = $question;
		}

		if ($questionsWithJumps === []) {
			return [];
		}

		$ordered = $questions;
		usort($ordered, static fn (Question $a, Question $b): int => $a->getOrder() <=> $b->getOrder());
		self::removeDisallowedJumps($ordered);

		return array_values(array_filter($questions, static fn (Question $question, int $index): bool => $question->getExtraSettings() !== $originalSettings[$index], ARRAY_FILTER_USE_BOTH));
	}

	/**
	 * Remove the jumps that go to the question itself, to an earlier question or into the middle of another section, and the jumps of a section to anything but a later section, keeping the jumps to the end of the form, to later questions of the same section, to later sections and to questions that are not in the list
	 *
	 * @param list<Question> $questions the questions of the form in their order
	 * @return list<Question> the questions whose jumps were removed, with their new extra settings set
	 */
	public static function removeDisallowedJumps(array $questions): array {
		$positions = array_flip(array_map(static fn (Question $question): string => (string)$question->getCorrelationId(), $questions));
		$sections = [];
		$section = 0;
		foreach ($questions as $position => $question) {
			if ($question->getType() === Constants::ANSWER_TYPE_SECTION) {
				$section++;
			}
			$sections[$position] = $section;
		}
		$changed = [];

		foreach ($questions as $position => $question) {
			$isDisallowed = static fn (mixed $target): bool => self::isCorrelationId($target) && isset($positions[$target])
				&& ($positions[$target] <= $position
					|| ($questions[$positions[$target]]->getType() !== Constants::ANSWER_TYPE_SECTION
						&& ($question->getType() === Constants::ANSWER_TYPE_SECTION || $sections[$positions[$target]] !== $sections[$position])));
			$extraSettings = $question->getExtraSettings();
			$newSettings = $extraSettings;

			if ($isDisallowed($extraSettings['next'] ?? null)) {
				unset($newSettings['next']);
			}
			if (is_array($extraSettings['goTo'] ?? null)) {
				$goTo = array_values(array_filter($extraSettings['goTo'], static fn (mixed $jump): bool => !$isDisallowed(is_array($jump) ? ($jump['target'] ?? null) : null)));
				if (count($goTo) !== count($extraSettings['goTo'])) {
					$newSettings['goTo'] = $goTo;
				}
			}

			if ($newSettings !== $extraSettings) {
				$question->setExtraSettings($newSettings);
				$changed[] = $question;
			}
		}

		return $changed;
	}

	/**
	 * Remove the jumps of a linear scale for values outside its bounds
	 *
	 * @param Question $question the question
	 * @return bool whether jumps were removed, with the new extra settings set
	 */
	public static function removeJumpsOutsideScale(Question $question): bool {
		$extraSettings = $question->getExtraSettings();
		if ($question->getType() !== Constants::ANSWER_TYPE_LINEARSCALE || !is_array($extraSettings['goTo'] ?? null)) {
			return false;
		}

		$lowest = $extraSettings['optionsLowest'] ?? 1;
		$highest = $extraSettings['optionsHighest'] ?? 5;
		$goTo = array_values(array_filter($extraSettings['goTo'], static fn (mixed $jump): bool => !is_int(is_array($jump) ? ($jump['value'] ?? null) : null) || ($jump['value'] >= $lowest && $jump['value'] <= $highest)));
		if (count($goTo) === count($extraSettings['goTo'])) {
			return false;
		}

		$extraSettings['goTo'] = $goTo;
		$question->setExtraSettings($extraSettings);
		return true;
	}
}
