<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Share\IShare;

/**
 * @extends QBMapper<Share>
 */
class ShareMapper extends QBMapper {
	/**
	 * ShareMapper constructor.
	 * @param IDBConnection $db
	 */
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'forms_v2_shares', Share::class);
	}

	/**
	 * Find a Share
	 * @param int $id
	 * @return Share
	 * @throws MultipleObjectsReturnedException if more than one result
	 * @throws DoesNotExistException if not found
	 */
	public function findById(int $id): Share {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
			);

		return $this->findEntity($qb);
	}

	/**
	 * Find Shares corresponding to a form.
	 * @param int $formId
	 * @return Share[]
	 */
	public function findByForm(int $formId): array {
		return $this->findByForms([$formId])[$formId] ?? [];
	}

	/**
	 * @param list<int> $formIds
	 * @return array<int, list<Share>> the shares of each form that has any, by form id
	 */
	public function findByForms(array $formIds): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('form_id', $qb->createParameter('formIds')))
			->orderBy('share_type', 'ASC');

		$shares = [];
		foreach (array_chunk(array_unique($formIds), 1000) as $chunk) {
			$qb->setParameter('formIds', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			foreach ($this->findEntities($qb) as $share) {
				$shares[$share->getFormId()][] = $share;
			}
		}
		return $shares;
	}

	/**
	 * @param list<int> $formIds
	 * @return array<int, array{internal: int, public: int}>
	 */
	public function countSharesByForms(array $formIds): array {
		$counts = [];
		foreach (array_chunk(array_unique($formIds), 1000) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('form_id', 'share_type', $qb->func()->count('id', 'share_count'))
				->from($this->getTableName())
				->where($qb->expr()->in('form_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->groupBy('form_id')
				->addGroupBy('share_type');
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$formId = (int)$row['form_id'];
				$counts[$formId] ??= ['internal' => 0, 'public' => 0];
				$type = (int)$row['share_type'] === IShare::TYPE_LINK ? 'public' : 'internal';
				$counts[$formId][$type] += (int)$row['share_count'];
			}
			$result->closeCursor();
		}
		return $counts;
	}

	/**
	 * @param list<int> $formIds
	 * @return array<int, list<int>> the different share types of each form that has a share, by form id
	 */
	public function findShareTypesByForms(array $formIds): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct(['form_id', 'share_type'])
			->from($this->getTableName())
			->where($qb->expr()->in('form_id', $qb->createParameter('formIds')))
			->orderBy('share_type', 'ASC');

		$shareTypes = [];
		foreach (array_chunk(array_unique($formIds), 1000) as $chunk) {
			$qb->setParameter('formIds', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$result = $qb->executeQuery();
			while (($row = $result->fetch()) !== false) {
				$shareTypes[(int)$row['form_id']][] = (int)$row['share_type'];
			}
			$result->closeCursor();
		}
		return $shareTypes;
	}

	/**
	 * Find Public Share by Hash
	 * @param string $hash
	 * @return Share
	 * @throws MultipleObjectsReturnedException if more than one result
	 * @throws DoesNotExistException if not found
	 */
	public function findPublicShareByHash(string $hash): Share {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('share_type', $qb->createNamedParameter(IShare::TYPE_LINK, IQueryBuilder::PARAM_INT))
			)
			->andWhere(
				$qb->expr()->eq('share_with', $qb->createNamedParameter($hash, IQueryBuilder::PARAM_STR))
			);

		return $this->findEntity($qb);
	}

	/**
	 * Fetch all share rows with their form title, owner and timestamps for ShareReview.
	 *
	 * @return list<array<string, mixed>>
	 * @throws Exception
	 */
	public function findAllForShareReview(): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('s.id', 's.form_id', 's.share_type', 's.share_with', 's.permissions_json', 's.created_by')
			->selectAlias('f.title', 'form_title')
			->selectAlias('f.owner_id', 'form_owner')
			->selectAlias('f.created', 'form_created')
			->selectAlias('f.last_updated', 'form_last_updated')
			->selectAlias('f.expires', 'form_expires')
			->from($this->getTableName(), 's')
			->leftJoin('s', 'forms_v2_forms', 'f', $qb->expr()->eq('s.form_id', 'f.id'))
			->orderBy('s.id', 'ASC');

		$result = $qb->executeQuery();
		/** @var list<array<string, mixed>> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		return $rows;
	}

	/**
	 * Delete all Shares of a form.
	 * @param int $formId
	 */
	public function deleteByForm(int $formId): void {
		$qb = $this->db->getQueryBuilder();

		$qb->delete($this->getTableName())
			->where(
				$qb->expr()->eq('form_id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT))
			);
		$qb->executeStatement();
	}

	/**
	 * @param int $shareType IShare::TYPE_USER, IShare::TYPE_GROUP or IShare::TYPE_CIRCLE
	 * @param string $shareWith ID of the user, group or team
	 * @return list<int> ids of the forms shared with the user, group or team
	 */
	public function findFormIdsByShareWith(int $shareType, string $shareWith): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('form_id')
			->from($this->getTableName())
			->where($qb->expr()->eq('share_type', $qb->createNamedParameter($shareType, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('share_with', $qb->createNamedParameter($shareWith, IQueryBuilder::PARAM_STR)));

		$result = $qb->executeQuery();
		$formIds = array_map(intval(...), $result->fetchFirstColumn());
		$result->closeCursor();
		return $formIds;
	}

	/**
	 * @param int $shareType IShare::TYPE_USER, IShare::TYPE_GROUP or IShare::TYPE_CIRCLE
	 * @param string $shareWith ID of the user, group or team
	 * @return list<Share> the shares with the user, group or team on every form
	 */
	public function findByShareWith(int $shareType, string $shareWith): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('share_type', $qb->createNamedParameter($shareType, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('share_with', $qb->createNamedParameter($shareWith, IQueryBuilder::PARAM_STR)));

		return $this->findEntities($qb);
	}

	/**
	 * @return list<Share> the shares a user created on forms of teams
	 */
	public function findByCreator(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('created_by', $qb->createNamedParameter($userId)));

		return $this->findEntities($qb);
	}

	/**
	 * Delete all Shares to one user, group or team, on every form.
	 * @param int $shareType IShare::TYPE_USER, IShare::TYPE_GROUP or IShare::TYPE_CIRCLE
	 * @param string $shareWith ID of the user, group or team
	 */
	public function deleteByShareWith(int $shareType, string $shareWith): void {
		$qb = $this->db->getQueryBuilder();

		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('share_type', $qb->createNamedParameter($shareType, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('share_with', $qb->createNamedParameter($shareWith, IQueryBuilder::PARAM_STR)));
		$qb->executeStatement();
	}
}
