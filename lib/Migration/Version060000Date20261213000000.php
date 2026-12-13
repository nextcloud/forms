<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Migration;

use Closure;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Converts the jumps of questions from database ids to correlation IDs: targets to the correlation ID of the question, `optionId` to `option` with the correlation ID of the option.
 * Jumps whose question or option does not exist are removed.
 */
class Version060000Date20261213000000 extends SimpleMigrationStep {
	private const CHUNK_SIZE = 1000;

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$select = $this->db->getQueryBuilder();
		$select->select('id', 'form_id', 'extra_settings_json')
			->from('forms_v2_questions')
			->where($select->expr()->gt('id', $select->createParameter('lastId')))
			->orderBy('id')
			->setMaxResults(self::CHUNK_SIZE);

		$update = $this->db->getQueryBuilder();
		$update->update('forms_v2_questions')
			->set('extra_settings_json', $update->createParameter('extraSettings'))
			->where($update->expr()->eq('id', $update->createParameter('id')));

		$lastId = 0;
		do {
			$select->setParameter('lastId', $lastId, IQueryBuilder::PARAM_INT);
			$result = $select->executeQuery();
			$questions = $result->fetchAllAssociative();
			$result->closeCursor();

			$targets = [];
			foreach ($questions as $question) {
				$lastId = (int)$question['id'];
				$json = $question['extra_settings_json'];
				$json = is_resource($json) ? (string)stream_get_contents($json) : (string)$json;
				if (!str_contains($json, '"next"') && !str_contains($json, '"goTo"')) {
					continue;
				}
				$extraSettings = json_decode($json, true);
				if (!is_array($extraSettings)) {
					continue;
				}
				$formId = (int)$question['form_id'];
				$targets[$formId] ??= $this->getCorrelationIds('forms_v2_questions', 'form_id', $formId);
				$optionCorrelationIds = str_contains($json, '"optionId"')
					? $this->getCorrelationIds('forms_v2_options', 'question_id', $lastId)
					: [];

				$converted = self::convertJumps($extraSettings, $targets[$formId], $optionCorrelationIds);
				if ($converted !== $extraSettings) {
					$update->setParameter('extraSettings', json_encode($converted, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT))
						->setParameter('id', $lastId, IQueryBuilder::PARAM_INT)
						->executeStatement();
				}
			}
		} while (count($questions) === self::CHUNK_SIZE);
	}

	/**
	 * The extra settings with jumps on correlation IDs; jumps already on correlation IDs are kept
	 *
	 * @param array $extraSettings the extra settings of the question
	 * @param array<int, string> $targets the correlation IDs of the questions of the form by id
	 * @param array<int, string> $options the correlation IDs of the options of the question by id
	 * @return array the converted extra settings
	 */
	public static function convertJumps(array $extraSettings, array $targets, array $options): array {
		$convertTarget = static fn (mixed $target): ?string => match (true) {
			is_int($target) => $targets[$target] ?? null,
			$target === 'submit', is_string($target) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $target) === 1 => $target,
			default => null,
		};

		if (array_key_exists('next', $extraSettings)) {
			$next = $convertTarget($extraSettings['next']);
			if ($next === null) {
				unset($extraSettings['next']);
			} else {
				$extraSettings['next'] = $next;
			}
		}

		if (array_key_exists('goTo', $extraSettings)) {
			$goTo = [];
			foreach (is_array($extraSettings['goTo']) ? $extraSettings['goTo'] : [] as $jump) {
				if (!is_array($jump)) {
					continue;
				}
				$jump['target'] = $convertTarget($jump['target'] ?? null);
				if (array_key_exists('optionId', $jump)) {
					$jump = ['option' => is_int($jump['optionId']) ? ($options[$jump['optionId']] ?? null) : null, 'target' => $jump['target']];
					if ($jump['option'] === null) {
						continue;
					}
				}
				if ($jump['target'] !== null) {
					$goTo[] = $jump;
				}
			}
			$extraSettings['goTo'] = $goTo;
		}

		return $extraSettings;
	}

	/**
	 * @return array<int, string> the correlation IDs by id of the rows whose column has the value
	 */
	private function getCorrelationIds(string $table, string $column, int $value): array {
		$select = $this->db->getQueryBuilder();
		$select->select('id', 'correlation_id')
			->from($table)
			->where($select->expr()->eq($column, $select->createNamedParameter($value, IQueryBuilder::PARAM_INT)))
			->andWhere($select->expr()->isNotNull('correlation_id'));
		$result = $select->executeQuery();
		$correlationIds = [];
		while ($row = $result->fetchAssociative()) {
			$correlationIds[(int)$row['id']] = (string)$row['correlation_id'];
		}
		$result->closeCursor();
		return $correlationIds;
	}
}
