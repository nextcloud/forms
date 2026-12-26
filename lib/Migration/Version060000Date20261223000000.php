<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Migration;

use Closure;
use OCA\Forms\Helper\TechnicalNameHelper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\Attributes\DataCleansing;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[DataCleansing(table: 'forms_v2_questions', description: 'Technical names of questions are unique within their form')]
class Version060000Date20261223000000 extends SimpleMigrationStep {
	private const BATCH_SIZE = 1000;

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * Give every question that shares its technical name with an older question of its form the first free suffix,
	 * leaving questions in the trash of the form and their names untouched
	 */
	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$select = $this->db->getQueryBuilder();
		$select->select('form_id')
			->from('forms_v2_questions')
			->where($select->expr()->neq('order', $select->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($select->expr()->nonEmptyString('name'))
			->andWhere($select->expr()->gt('form_id', $select->createParameter('after')))
			->groupBy('form_id', 'name')
			->having($select->expr()->gt($select->func()->count(), $select->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->orderBy('form_id')
			->setMaxResults(self::BATCH_SIZE);

		$after = 0;
		do {
			$select->setParameter('after', $after, IQueryBuilder::PARAM_INT);
			$result = $select->executeQuery();
			$formIds = array_map(intval(...), $result->fetchFirstColumn());
			$result->closeCursor();
			foreach (array_unique($formIds) as $formId) {
				$this->repairForm($formId);
			}
			$after = $formIds === [] ? $after : end($formIds);
		} while (count($formIds) === self::BATCH_SIZE);
	}

	private function repairForm(int $formId): void {
		$select = $this->db->getQueryBuilder();
		$select->select('id', 'name', 'order')
			->from('forms_v2_questions')
			->where($select->expr()->eq('form_id', $select->createNamedParameter($formId, IQueryBuilder::PARAM_INT)))
			->orderBy('id');
		$result = $select->executeQuery();
		$questions = $result->fetchAll();
		$result->closeCursor();

		$update = $this->db->getQueryBuilder();
		$update->update('forms_v2_questions')
			->set('name', $update->createParameter('name'))
			->where($update->expr()->eq('id', $update->createParameter('id')));

		$taken = array_values(array_filter(array_map(static fn (array $question): string => (string)$question['name'], $questions), static fn (string $name): bool => $name !== ''));
		$kept = [];
		foreach ($questions as $question) {
			$name = (string)$question['name'];
			if ((int)$question['order'] === 0 || $name === '') {
				continue;
			}
			if (!isset($kept[$name])) {
				$kept[$name] = true;
				continue;
			}
			$taken[] = $freeName = TechnicalNameHelper::freeName($name, $taken);
			$update->setParameter('name', $freeName)
				->setParameter('id', (int)$question['id'], IQueryBuilder::PARAM_INT)
				->executeStatement();
		}
	}
}
