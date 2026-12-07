<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCP\AppFramework\Db\TTransactional;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Labels users gave to forms, one row per label and form
 */
class FormLabelMapper extends UserFormMapper {
	use TTransactional;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'forms_v2_form_labels');
	}

	/**
	 * @return array<int, list<int>> the ids of the user's existing labels on each labelled form, by form id
	 */
	public function findLabelIdsByUser(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('form_labels.form_id', 'form_labels.label_id')
			->from($this->table, 'form_labels')
			->innerJoin('form_labels', 'forms_v2_labels', 'labels', $qb->expr()->andX(
				$qb->expr()->eq('labels.id', 'form_labels.label_id'),
				$qb->expr()->eq('labels.user_id', 'form_labels.user_id'),
			))
			->where($qb->expr()->eq('form_labels.user_id', $qb->createNamedParameter($userId)))
			->orderBy('form_labels.label_id');

		$result = $qb->executeQuery();
		$labelIds = [];
		while ($row = $result->fetchAssociative()) {
			$labelIds[(int)$row['form_id']][] = (int)$row['label_id'];
		}
		$result->closeCursor();
		return $labelIds;
	}

	/**
	 * Replace the labels a user gave to a form
	 *
	 * @param list<int> $labelIds ids of labels owned by the user
	 */
	public function setLabels(string $userId, int $formId, array $labelIds): void {
		$this->atomic(function () use ($userId, $formId, $labelIds): void {
			$this->deleteByUserAndForms($userId, [$formId]);
			foreach ($labelIds as $labelId) {
				$this->db->insertIgnoreConflict($this->table, [
					'label_id' => $labelId,
					'form_id' => $formId,
					'user_id' => $userId,
				]);
			}
		}, $this->db);
	}

	public function deleteByLabel(int $labelId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->table)
			->where($qb->expr()->eq('label_id', $qb->createNamedParameter($labelId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
