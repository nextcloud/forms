<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Helper;

use OCA\Forms\Constants;
use OCA\Forms\Db\Answer;
use OCA\Forms\Db\Option;
use OCA\Forms\Db\Question;
use OCA\Forms\ResponseDefinitions;

/**
 * Stable keys of the questions and options of a form: the technical name where it is set, follows the rule and is
 * unique, else the correlation ID
 *
 * @psalm-import-type FormsAnswer from ResponseDefinitions
 */
final class AnswerKeys {
	/** @var array<int, string> */
	private array $questionKeys = [];
	/** @var array<int, string> */
	private array $questionCorrelationIds = [];
	/** @var array<int, string> */
	private array $questionTypes = [];
	/** @var array<int, string> */
	private array $optionKeys = [];
	/** @var array<int, string> */
	private array $optionCorrelationIds = [];

	/**
	 * @param list<Question> $questions the questions of the form
	 * @param list<Option> $options the options of these questions
	 */
	public function __construct(array $questions, array $options) {
		$questionNames = array_count_values(array_map(static fn (Question $question): string => (string)$question->getName(), $questions));
		foreach ($questions as $question) {
			$correlationId = (string)$question->getCorrelationId();
			$this->questionCorrelationIds[$question->getId()] = $correlationId;
			$this->questionTypes[$question->getId()] = $question->getType();
			$this->questionKeys[$question->getId()] = self::key((string)$question->getName(), $questionNames, $correlationId);
		}

		$optionNames = [];
		foreach ($options as $option) {
			$name = (string)$option->getName();
			$optionNames[(int)$option->getQuestionId()][$name] = ($optionNames[(int)$option->getQuestionId()][$name] ?? 0) + 1;
		}
		foreach ($options as $option) {
			$correlationId = (string)$option->getCorrelationId();
			$this->optionCorrelationIds[$option->getId()] = $correlationId;
			$this->optionKeys[$option->getId()] = self::key((string)$option->getName(), $optionNames[(int)$option->getQuestionId()], $correlationId);
		}
	}

	/**
	 * @param array<string, int> $nameCounts how often each name is used among its siblings
	 */
	private static function key(string $name, array $nameCounts, string $correlationId): string {
		return $name !== '' && ($nameCounts[$name] ?? 0) === 1 && TechnicalNameHelper::isValid($name) ? $name : $correlationId;
	}

	/**
	 * The key of a question, or null if it is no question of the form
	 */
	public function questionKey(int $questionId): ?string {
		return $this->questionKeys[$questionId] ?? null;
	}

	/**
	 * The key of an option, or null if it is no option of the form
	 */
	public function optionKey(int $optionId): ?string {
		return $this->optionKeys[$optionId] ?? null;
	}

	/**
	 * The answer with the correlation IDs of its question and, for choice, checkbox and dropdown answers, of its option
	 *
	 * @return FormsAnswer
	 */
	public function annotate(Answer $answer): array {
		$annotated = $answer->read();
		$annotated['questionCorrelationId'] = $this->questionCorrelationIds[$answer->getQuestionId()] ?? '';
		$optionId = $answer->getOptionId();
		if ($optionId !== null && isset($this->optionCorrelationIds[$optionId])) {
			$annotated['optionCorrelationId'] = $this->optionCorrelationIds[$optionId];
		}
		return $annotated;
	}

	/**
	 * The answers of one submission by the key of their question, one value per answer: the option key of a choice,
	 * checkbox or dropdown answer, `{deleted: text}` for an answer whose option was deleted, or `{other: text}` for an
	 * answer without option; the answer of a grid, ranking or
	 * date poll question with its option ids replaced by option keys, leaving out options deleted since and answers
	 * left without any option; the text of every other answer
	 *
	 * @param list<Answer> $answers the answers of one submission
	 * @return array<string, list<mixed>>
	 */
	public function byKey(array $answers): array {
		$byKey = [];
		foreach ($answers as $answer) {
			$questionId = $answer->getQuestionId();
			if (!isset($this->questionKeys[$questionId])) {
				continue;
			}
			$type = $this->questionTypes[$questionId];
			$text = (string)$answer->getText();
			if (in_array($type, Constants::ANSWER_TYPES_OPTION_ID, true)) {
				$optionId = $answer->getOptionId();
				$value = $optionId === null ? ['other' => $text] : ($this->optionKey($optionId) ?? ['deleted' => $text]);
			} elseif (in_array($type, [Constants::ANSWER_TYPE_GRID, Constants::ANSWER_TYPE_RANKING, Constants::ANSWER_TYPE_DATEPOLL], true)) {
				$decoded = json_decode($text, true);
				$value = is_array($decoded)
					? self::mapOptionIds($decoded, fn (int|string $id): int|string|null => is_int($id) || ctype_digit($id) ? ($this->optionKeys[(int)$id] ?? null) : $id)
					: $text;
				if ($value === []) {
					continue;
				}
			} else {
				$value = $text;
			}
			$byKey[$this->questionKeys[$questionId]][] = $value;
		}
		return $byKey;
	}

	/**
	 * Replace the option ids in a decoded grid, ranking or date poll answer
	 *
	 * Ranking answers are a list of option ids. Grid answers map row ids to a column id, a list of column ids, or column
	 * ids with values. Date poll answers map slot ids to yes, no, or maybe.
	 *
	 * @param array<array-key, mixed> $value the decoded answer
	 * @param callable(int|string): (int|string|null) $map replaces one option id, or returns null to leave it out
	 * @return array<array-key, mixed>
	 */
	public static function mapOptionIds(array $value, callable $map): array {
		$mapId = static fn (mixed $id): mixed => (is_int($id) || is_string($id)) ? $map($id) : $id;
		$mapList = static fn (array $ids): array => array_values(array_filter(array_map($mapId, $ids), static fn (mixed $id): bool => $id !== null));
		if (array_is_list($value)) {
			return $mapList($value);
		}

		$mapped = [];
		foreach ($value as $rowId => $cell) {
			$rowKey = $mapId($rowId);
			if (is_array($cell) && array_is_list($cell)) {
				$cell = $mapList($cell);
			} elseif (is_array($cell)) {
				$mappedCell = [];
				foreach ($cell as $columnId => $columnValue) {
					$columnKey = $mapId($columnId);
					if ($columnKey !== null) {
						$mappedCell[$columnKey] = $columnValue;
					}
				}
				$cell = $mappedCell;
			} else {
				$cell = $mapId($cell);
			}
			if ($rowKey !== null && $cell !== null) {
				$mapped[$rowKey] = $cell;
			}
		}
		return $mapped;
	}
}
