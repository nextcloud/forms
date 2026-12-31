<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCA\Forms\Helper\FilePathHelper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Folder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * @extends QBMapper<Submission>
 */
class SubmissionMapper extends QBMapper {
	use TTransactional;

	private const CHUNK_SIZE = 1000;
	private const UNION_SIZE = 100;

	/**
	 * SubmissionMapper constructor.
	 * @param IDBConnection $db
	 * @param AnswerMapper $answerMapper
	 * @param QuestionMapper $questionMapper
	 * @param FilePathHelper $filePathHelper
	 * @param LoggerInterface $logger
	 */
	public function __construct(
		IDBConnection $db,
		private readonly AnswerMapper $answerMapper,
		private readonly QuestionMapper $questionMapper,
		private readonly FilePathHelper $filePathHelper,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($db, 'forms_v2_submissions', Submission::class);
	}

	/**
	 * Retrieves a list of submissions for a specific form.
	 *
	 * @param int $formId The ID of the form whose submissions are being retrieved.
	 * @param string|null $userId An optional user ID to filter the submissions.
	 * @param string|null $searchString An optional search query to filter the submissions.
	 * @param int|null $limit The maximum number of submissions to retrieve, default: all submissions
	 * @param int $offset The number of submissions to skip before starting to retrieve, default: 0
	 * @param int|null $before Only submissions with a timestamp before this Unix timestamp
	 * @param int|null $after Only submissions with a timestamp at or after this Unix timestamp
	 *
	 * @return Submission[] An array of Submission objects.
	 * @throws DoesNotExistException If no submissions are found for the given form ID.
	 *
	 */
	public function findByForm(int $formId, ?string $userId = null, ?string $searchString = null, ?int $limit = null, int $offset = 0, ?int $before = null, ?int $after = null): array {
		$qb = $this->db->getQueryBuilder();

		$filters = [
			$qb->expr()->eq('submissions.form_id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT)),
		];
		if ($userId !== null) {
			$filters[] = $qb->expr()->eq('submissions.user_id', $qb->createNamedParameter($userId));
		}

		// Select all columns from the submissions table
		$qb->selectDistinct('submissions.*')
			->from($this->getTableName(), 'submissions')
			->where(...$filters)
			// Newest submissions first
			->orderBy('submissions.timestamp', 'DESC')
			->addOrderBy('submissions.id', 'DESC')
			->setFirstResult($offset)
			->setMaxResults($limit);

		if (!is_null($searchString) && $searchString !== '') {
			$this->filterBySearch($qb, $searchString);
		}
		$this->filterByTimestamp($qb, $before, $after);

		return $this->findEntities($qb);
	}

	/**
	 * Get the newest submissions of several forms together, newest first. Reads at most `$limit` submissions of each form.
	 *
	 * @param list<int> $formIds The IDs of the forms
	 * @param int $limit The maximum number of submissions of all forms together
	 * @return list<Submission>
	 */
	public function findNewestByForms(array $formIds, int $limit): array {
		$rows = [];
		foreach (array_chunk($formIds, self::UNION_SIZE) as $formIdsChunk) {
			$queries = [];
			foreach ($formIdsChunk as $formId) {
				$qb = $this->db->getQueryBuilder();
				$qb->select('*')
					->from($this->getTableName())
					->where($qb->expr()->eq('form_id', $qb->expr()->literal($formId, IQueryBuilder::PARAM_INT)))
					->orderBy('timestamp', 'DESC')
					->addOrderBy('id', 'DESC')
					->setMaxResults($limit);
				$queries[] = 'SELECT * FROM (' . $qb->getSQL() . ') form' . $formId;
			}
			$newest = $this->db->getQueryBuilder();
			$newest->select('*')
				->from($newest->createFunction('(' . implode(' UNION ALL ', $queries) . ')'), 'newest')
				->orderBy('timestamp', 'DESC')
				->addOrderBy('id', 'DESC')
				->setMaxResults($limit);
			$result = $newest->executeQuery();
			$rows = [...$rows, ...$result->fetchAll()];
			$result->closeCursor();
			usort($rows, fn (array $a, array $b): int => [(int)$b['timestamp'], (int)$b['id']] <=> [(int)$a['timestamp'], (int)$a['id']]);
			$rows = array_slice($rows, 0, $limit);
		}

		return array_map($this->mapRowToEntity(...), $rows);
	}

	/**
	 * Restricts the submissions to those with a timestamp in `[after, before)`
	 *
	 * @param IQueryBuilder $qb query on the submissions table with the alias `submissions`
	 * @param int|null $before Unix timestamp the submissions must be older than
	 * @param int|null $after Unix timestamp the submissions must not be older than
	 */
	private function filterByTimestamp(IQueryBuilder $qb, ?int $before, ?int $after): void {
		if ($before !== null) {
			$qb->andWhere($qb->expr()->lt('submissions.timestamp', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)));
		}
		if ($after !== null) {
			$qb->andWhere($qb->expr()->gte('submissions.timestamp', $qb->createNamedParameter($after, IQueryBuilder::PARAM_INT)));
		}
	}

	/**
	 * Restricts the submissions to those whose user id or an answer to a question that is not deleted contains the search string
	 *
	 * @param IQueryBuilder $qb query on the submissions table with the alias `submissions`
	 * @param string $searchString the search string
	 */
	private function filterBySearch(IQueryBuilder $qb, string $searchString): void {
		$pattern = $qb->createNamedParameter('%' . $searchString . '%');
		$qb->join(
			'submissions',
			$this->answerMapper->getTableName(),
			'answers',
			$qb->expr()->eq('submissions.id', 'answers.submission_id')
		)
			->join(
				'answers',
				$this->questionMapper->getTableName(),
				'questions',
				$qb->expr()->eq('answers.question_id', 'questions.id')
			)
			->andWhere(
				$qb->expr()->orX(
					$qb->expr()->iLike('submissions.user_id', $pattern),
					$qb->expr()->andX(
						$qb->expr()->iLike('answers.text', $pattern),
						$qb->expr()->neq('questions.order', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
					),
				),
			);
	}

	/**
	 * @param int $id
	 * @return Submission
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException if more than one result
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if not found
	 */
	public function findById(int $id): Submission {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
			);

		return $this->findEntity($qb);
	}

	/**
	 * Сhecks if there are multiple form submissions by user
	 * @param Form $form of the form to count submissions
	 * @param string $userId ID of the user to count submissions
	 */
	public function hasMultipleFormSubmissionsByUser(Form $form, string $userId): bool {
		return $this->countSubmissionsWithFilters($form->getId(), $userId, 2) >= 2;
	}

	/**
	 * Сhecks if there are form submissions by user
	 * @param Form $form of the form to count submissions
	 * @param string $userId ID of the user to count submissions
	 */
	public function hasFormSubmissionsByUser(Form $form, string $userId): bool {
		return (bool)$this->countSubmissionsWithFilters($form->getId(), $userId, 1);
	}

	/**
	 * Counts the submissions of a form whose id is at most the given submission id.
	 *
	 * @param int $formId The ID of the form whose submissions are counted.
	 * @param int $submissionId The highest submission id to count.
	 * @return int The number of submissions of the form up to and including the given id.
	 */
	public function countSubmissionsUpTo(int $formId, int $submissionId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from($this->getTableName())
			->where($qb->expr()->eq('form_id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('id', $qb->createNamedParameter($submissionId, IQueryBuilder::PARAM_INT)));

		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * Counts the number of submissions associated with a specific form.
	 *
	 * @param int $formId The ID of the form for which submissions are to be counted.
	 * @param ?string $searchString An optional search string to filter submissions by their answers.
	 * @param ?int $before Only count submissions with a timestamp before this Unix timestamp
	 * @param ?int $after Only count submissions with a timestamp at or after this Unix timestamp
	 * @return int The total number of submissions for the specified form.
	 * @throws \Exception If an error occurs during the count operation.
	 */
	public function countSubmissions(int $formId, ?string $userId = null, ?string $searchString = null, ?int $before = null, ?int $after = null): int {
		return $this->countSubmissionsWithFilters($formId, $userId, -1, $searchString, $before, $after);
	}

	/**
	 * Counts submissions for multiple forms in a single query.
	 *
	 * @param list<int> $formIds The IDs of the forms to count submissions for.
	 * @param string|null $userId Optionally limit the counted submissions to the given user.
	 * @return array<int, int> Map of form ID to submission count. Forms without submissions are not included.
	 * @throws \Exception If an error occurs during the count operation.
	 */
	public function countSubmissionsByForms(array $formIds, ?string $userId = null): array {
		$counts = [];

		foreach (array_chunk(array_unique($formIds), self::CHUNK_SIZE) as $formIdsChunk) {
			$qb = $this->db->getQueryBuilder();

			$qb->select('submissions.form_id', $qb->func()->count('submissions.id', 'submission_count'))
				->from($this->getTableName(), 'submissions')
				->where($qb->expr()->in('submissions.form_id', $qb->createNamedParameter($formIdsChunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->groupBy('submissions.form_id');

			if ($userId !== null) {
				$qb->andWhere($qb->expr()->eq('submissions.user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)));
			}

			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$counts[(int)$row['form_id']] = (int)$row['submission_count'];
			}
			$result->closeCursor();
		}

		return $counts;
	}

	/**
	 * Count submissions by form with optional filters.
	 *
	 * @param int $formId The ID of the form for which submissions are to be counted.
	 * @param string|null $userId Optionally limit submissions to those made by the specified user.
	 * @param int $limit The maximum number of submissions to count. If -1, no limit is applied.
	 * @param string|null $searchString An optional search string to filter submissions by their answers.
	 * @param int|null $before Only count submissions with a timestamp before this Unix timestamp
	 * @param int|null $after Only count submissions with a timestamp at or after this Unix timestamp
	 *
	 * @return int The total number of submissions matching the specified filters.
	 *
	 * @throws \Exception If an error occurs during the count operation.
	 */
	protected function countSubmissionsWithFilters(int $formId, ?string $userId = null, int $limit = -1, ?string $searchString = null, ?int $before = null, ?int $after = null): int {
		$qb = $this->db->getQueryBuilder();

		$qb->from($this->getTableName(), 'submissions')
			->where($qb->expr()->eq('submissions.form_id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT)));

		if (!is_null($userId)) {
			$qb->andWhere($qb->expr()->eq('submissions.user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)));
		}

		if (!is_null($searchString) && $searchString !== '') {
			$this->filterBySearch($qb, $searchString);
		}
		$this->filterByTimestamp($qb, $before, $after);

		if ($limit === -1) {
			$qb->select($qb->createFunction('COUNT(DISTINCT ' . $qb->getColumnName('submissions.id') . ')'));
			$result = $qb->executeQuery();
			$count = (int)$result->fetchOne();
			$result->closeCursor();

			return $count;
		}

		$qb->select('submissions.id')
			->groupBy('submissions.id')
			->setMaxResults($limit);

		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		return count($rows);
	}

	/**
	 * Replace the user ID on all Submissions of a user with a new anonymous ID per Submission.
	 * @param string $userId ID of the user whose Submissions are anonymized
	 */
	public function anonymizeByUser(string $userId): void {
		$select = $this->db->getQueryBuilder();
		$select->select('id')
			->from($this->getTableName())
			->where($select->expr()->eq('user_id', $select->createNamedParameter($userId, IQueryBuilder::PARAM_STR)));
		$result = $select->executeQuery();
		$ids = array_column($result->fetchAll(), 'id');
		$result->closeCursor();

		$update = $this->db->getQueryBuilder();
		$update->update($this->getTableName())
			->set('user_id', $update->createParameter('anon_id'))
			->where($update->expr()->eq('id', $update->createParameter('id')));
		foreach ($ids as $id) {
			$update->setParameter('anon_id', Submission::ANONYMOUS_USER_PREFIX . bin2hex(random_bytes(16)), IQueryBuilder::PARAM_STR);
			$update->setParameter('id', (int)$id, IQueryBuilder::PARAM_INT);
			$update->executeStatement();
		}
	}

	/**
	 * Delete the Submission, including answers.
	 * @param Form $form Form the submission belongs to.
	 * @param int $id of the submission to delete
	 */
	public function deleteById(Form $form, int $id): void {
		$submissionEntity = $this->findById($id);

		$this->deleteSubmissionFolder($form, $submissionEntity->getId());

		$this->answerMapper->deleteBySubmission($submissionEntity->getId());

		$this->delete($submissionEntity);
	}

	/**
	 * Delete the submissions of a form, or only those older than `$before`, including answers and uploaded files.
	 * Submissions and answers are deleted in one transaction, the upload folders afterwards.
	 * Submissions created after their ids were read are kept.
	 * @param Form $form Form the submissions belong to.
	 * @param int|null $before Only delete the submissions found with a timestamp before this Unix timestamp
	 * @return int The number of deleted submissions
	 */
	public function deleteByForm(Form $form, ?int $before = null): int {
		$submissionIds = $this->findIdsByForm($form->getId(), $before);

		if ($submissionIds === []) {
			return 0;
		}

		$deleted = $this->atomic(function () use ($form, $submissionIds, $before): int {
			$this->answerMapper->deleteBySubmissions($submissionIds);

			if ($before === null) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($this->getTableName())
					->where($qb->expr()->eq('form_id', $qb->createNamedParameter($form->getId(), IQueryBuilder::PARAM_INT)))
					->andWhere($qb->expr()->lte('id', $qb->createNamedParameter(max($submissionIds), IQueryBuilder::PARAM_INT)));
				return $qb->executeStatement();
			}

			$deleted = 0;
			foreach (array_chunk($submissionIds, self::CHUNK_SIZE) as $submissionIdsChunk) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($this->getTableName())
					->where(
						$qb->expr()->eq('form_id', $qb->createNamedParameter($form->getId(), IQueryBuilder::PARAM_INT)),
						$qb->expr()->in('id', $qb->createNamedParameter($submissionIdsChunk, IQueryBuilder::PARAM_INT_ARRAY)),
					);
				$deleted += $qb->executeStatement();
			}
			return $deleted;
		}, $this->db);

		$this->deleteSubmissionFolders($form, $submissionIds);
		return $deleted;
	}

	/**
	 * @param int $formId The form id
	 * @param int|null $before Only the submissions with a timestamp before this Unix timestamp
	 * @return list<int> The ids of the submissions of the form
	 */
	private function findIdsByForm(int $formId, ?int $before = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('submissions.id')
			->from($this->getTableName(), 'submissions')
			->where($qb->expr()->eq('submissions.form_id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT)));
		$this->filterByTimestamp($qb, $before, null);

		$result = $qb->executeQuery();
		$submissionIds = array_map(intval(...), $result->fetchFirstColumn());
		$result->closeCursor();
		return $submissionIds;
	}

	/**
	 * Delete the upload folders of several submissions from the file system,
	 * listing each folder of the form once
	 * @param Form $form The form the submissions belong to
	 * @param list<int> $submissionIds The submission IDs
	 */
	private function deleteSubmissionFolders(Form $form, array $submissionIds): void {
		if ($submissionIds === []) {
			return;
		}

		$folderNames = array_flip(array_map(strval(...), $submissionIds));
		try {
			foreach ($this->filePathHelper->getAllFormFoldersById($form->getId(), $form->getOwnerId()) as $formFolder) {
				foreach ($formFolder->getDirectoryListing() as $node) {
					if ($node instanceof Folder && isset($folderNames[$node->getName()])) {
						$node->delete();
					}
				}
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to delete submission folders: {error}', [
				'error' => $e->getMessage(),
				'formId' => $form->getId(),
			]);
		}
	}

	/**
	 * Delete the submission folder from the file system
	 * @param Form $form The form instance
	 * @param int $submissionId The submission ID
	 */
	private function deleteSubmissionFolder(Form $form, int $submissionId): void {
		try {
			/** @var Folder $submissionFolder */
			$submissionFolder = $this->filePathHelper->getSubmissionFolder($form, $submissionId);
			if ($submissionFolder !== null) {
				$submissionFolder->delete();
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to delete submission folder: {error}', [
				'error' => $e->getMessage(),
				'submissionId' => $submissionId,
				'formId' => $form->getId(),
			]);
		}
	}
}
