<?php

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCA\Forms\Constants;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\UploadedFilesShareService;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\QBMapper;
use OCP\Comments\ICommentsManager;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

/**
 * @extends QBMapper<Form>
 */
class FormMapper extends QBMapper {
	/**
	 * FormMapper constructor.
	 *
	 * @param IDBConnection $db
	 */
	public function __construct(
		IDBConnection $db,
		private readonly QuestionMapper $questionMapper,
		private readonly ShareMapper $shareMapper,
		private readonly SubmissionMapper $submissionMapper,
		private readonly ConfigService $configService,
		private readonly ICommentsManager $commentsManager,
		private readonly FilePathHelper $filePathHelper,
		private readonly UploadedFileMapper $uploadedFileMapper,
		private readonly UploadedFilesShareService $uploadedFilesShareService,
		private readonly LoggerInterface $logger,
		private readonly FavoriteMapper $favoriteMapper,
		private readonly FormLabelMapper $formLabelMapper,
	) {
		parent::__construct($db, 'forms_v2_forms', Form::class);
	}

	/**
	 * @param Entity $entity
	 * @psalm-param Form $entity
	 * @return Form
	 * @throws \OCP\DB\Exception
	 */
	#[\Override]
	public function insert(Entity $entity): Form {
		$entity->setCreated(time());
		$entity->setLastUpdated(time());
		return parent::insert($entity);
	}

	/**
	 * @param Entity $entity
	 * @psalm-param Form $entity
	 * @return Form
	 * @throws \OCP\DB\Exception
	 */
	#[\Override]
	public function update(Entity $entity): Form {
		$entity->setLastUpdated(time());
		return parent::update($entity);
	}

	/**
	 * Take a form out of the trash, only if it is still in the trash since the given time and not due for
	 * permanent deletion yet
	 *
	 * @param int $id the form id
	 * @param int $deletedAt the time the form must still be in the trash since
	 * @param int $notBefore the earliest time of deletion of a form that is not due for permanent deletion
	 * @return bool whether the form was taken out of the trash
	 * @throws \OCP\DB\Exception
	 */
	public function restoreFromTrash(int $id, int $deletedAt, int $notBefore): bool {
		$qb = $this->db->getQueryBuilder();

		$qb->update($this->getTableName())
			->set('deleted_at', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('last_updated', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('deleted_at', $qb->createNamedParameter($deletedAt, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('deleted_at', $qb->createNamedParameter($notBefore, IQueryBuilder::PARAM_INT)));

		return $qb->executeStatement() === 1;
	}

	/**
	 * @param int $id
	 * @param bool $includeTrashed whether a form in the trash is found too
	 * @return Form
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException if more than one result
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if not found, or in the trash and $includeTrashed is false
	 */
	public function findById(int $id, bool $includeTrashed = false): Form {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
			);
		if (!$includeTrashed) {
			$qb->andWhere($qb->expr()->isNull('deleted_at'));
		}

		return $this->findEntity($qb);
	}

	/**
	 * @param string $hash
	 * @param bool $includeTrashed whether a form in the trash is found too
	 * @return Form
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException if more than one result
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if not found, or in the trash and $includeTrashed is false
	 */
	public function findByHash(string $hash, bool $includeTrashed = false): Form {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('hash', $qb->createNamedParameter($hash, IQueryBuilder::PARAM_STR))
			);
		if (!$includeTrashed) {
			$qb->andWhere($qb->expr()->isNull('deleted_at'));
		}

		return $this->findEntity($qb);
	}

	/**
	 * @param string|null $ownerId
	 * @param string|null $title
	 * @param bool $includeTrashed
	 * @param int $afterId Return forms with an ID greater than this value
	 * @param int $limit Maximum number of forms to return
	 * @param list<int>|null $states
	 * @return Form[]
	 */
	public function findForListing(?string $ownerId, ?string $title, bool $includeTrashed, int $afterId, int $limit, ?array $states = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'title', 'owner_id', 'team_id', 'state', 'opens', 'expires', 'max_submissions', 'access_enum', 'last_updated', 'deleted_at')
			->from($this->getTableName())
			->where($qb->expr()->gt('id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);

		if ($ownerId !== null) {
			$qb->andWhere($qb->expr()->eq('owner_id', $qb->createNamedParameter($ownerId, IQueryBuilder::PARAM_STR)));
		}
		if ($title !== null) {
			$pattern = '%' . $this->db->escapeLikeParameter($title) . '%';
			$qb->andWhere($qb->expr()->iLike('title', $qb->createNamedParameter($pattern, IQueryBuilder::PARAM_STR)));
		}
		if (!$includeTrashed) {
			$qb->andWhere($qb->expr()->isNull('deleted_at'));
		}
		if ($states !== null) {
			$qb->andWhere($qb->expr()->in('state', $qb->createNamedParameter($states, IQueryBuilder::PARAM_INT_ARRAY)));
		}

		return $this->findEntities($qb);
	}

	/**
	 * Get forms shared with the user, without the forms in the trash. Forms of teams are included whatever the role of the user in the team.
	 * @param string $userId The user ID
	 * @param string[] $groups IDs of groups the user is memeber of
	 * @param string[] $teams IDs of teams the user is memeber of
	 * @param bool $filterShown Set to false to also include forms shared but not visible on sidebar
	 * @param string $queryTerm optional: The search query for universal search
	 * @return Form[]
	 */
	public function findSharedForms(string $userId, array $groups = [], array $teams = [], bool $filterShown = true, ?string $queryTerm = null): array {
		$qbShares = $this->db->getQueryBuilder();
		$qbForms = $this->db->getQueryBuilder();

		$memberships = $qbShares->expr()->orX();
		// share type user and share with current user
		$memberships->add(
			$qbShares->expr()->andX(
				$qbShares->expr()->eq('shares.share_type', $qbShares->createNamedParameter(IShare::TYPE_USER, IQueryBuilder::PARAM_STR, ':share_type_user')),
				$qbShares->expr()->eq('shares.share_with', $qbShares->createNamedParameter($userId, IQueryBuilder::PARAM_STR, ':share_with_user')),
			),
		);
		// share type group and one of the user groups
		if (!empty($groups)) {
			$memberships->add(
				$qbShares->expr()->andX(
					$qbShares->expr()->eq('shares.share_type', $qbShares->createNamedParameter(IShare::TYPE_GROUP, IQueryBuilder::PARAM_STR, ':share_type_group')),
					$qbShares->expr()->in('shares.share_with', $qbShares->createNamedParameter($groups, IQueryBuilder::PARAM_STR_ARRAY, ':share_with_groups')),
				),
			);
		}
		// share type team and one of the user teams
		if (!empty($teams)) {
			$memberships->add(
				$qbShares->expr()->andX(
					$qbShares->expr()->eq('shares.share_type', $qbShares->createNamedParameter(IShare::TYPE_CIRCLE, IQueryBuilder::PARAM_STR, ':share_type_team')),
					$qbShares->expr()->in('shares.share_with', $qbShares->createNamedParameter($teams, IQueryBuilder::PARAM_STR_ARRAY, ':share_with_teams')),
				),
			);
		}

		// build expression for publicly shared forms (default only directly shown)
		if ($this->configService->getAllowPermitAll()) {
			if ($filterShown && $this->configService->getAllowShowToAll()) {
				// Only shown forms
				$access = $qbShares->expr()->in('access_enum', $qbShares->createNamedParameter(Constants::FORM_ACCESS_ARRAY_SHOWN, IQueryBuilder::PARAM_INT_ARRAY, ':access_shown'));
			} elseif ($filterShown === false) {
				// All
				$access = $qbShares->expr()->neq('access_enum', $qbShares->createNamedParameter(Constants::FORM_ACCESS_NOPUBLICSHARE, IQueryBuilder::PARAM_INT, ':access_nopublicshare'));
			}
		}

		// Build the where clause for membership or public access
		$memberOrPublic = isset($access) ? $qbShares->expr()->orX($memberships, $access) : $memberships;

		// Select all DISTINCT IDs of shared forms
		$qbShares->selectDistinct('forms.id')
			->from($this->getTableName(), 'forms')
			->leftJoin('forms', $this->shareMapper->getTableName(), 'shares', $qbShares->expr()->eq('forms.id', 'shares.form_id'))
			->where($memberOrPublic)
			->andWhere($qbShares->expr()->orX(
				$qbShares->expr()->neq('forms.owner_id', $qbShares->createNamedParameter($userId, IQueryBuilder::PARAM_STR, ':owner_id')),
				$qbShares->expr()->isNotNull('forms.team_id'),
			));

		// Select the whole forms for the DISTINCT shared forms IDs
		$qbForms->select('*')
			->from($this->getTableName())
			->where(
				$qbForms->expr()->in('id', $qbForms->createFunction($qbShares->getSQL())),
			)
			->andWhere($qbForms->expr()->isNull('deleted_at'))
			->addOrderBy('last_updated', 'DESC')
			->addOrderBy('created', 'DESC');

		if ($queryTerm) {
			$likeParameter = '%' . $this->db->escapeLikeParameter($queryTerm) . '%';
			$qbForms->andWhere(
				$qbForms->expr()->orX(
					$qbForms->expr()->iLike('title', $qbForms->createNamedParameter($likeParameter, IQueryBuilder::PARAM_STR, ':query_term_title')),
					$qbForms->expr()->iLike('description', $qbForms->createNamedParameter($likeParameter, IQueryBuilder::PARAM_STR, ':query_term_description'))
				)
			);
		}

		// Merge parameters and parameter types from $qbShares and $qbForms
		$qbFormsParams = array_merge($qbShares->getParameters(), $qbForms->getParameters());
		$qbFormsParamTypes = array_merge($qbShares->getParameterTypes(), $qbForms->getParameterTypes());

		$qbForms->setParameters($qbFormsParams, $qbFormsParamTypes);

		return $this->findEntities($qbForms);
	}

	/**
	 * @param string $queryTerm optional: The search query for universal search
	 * @param bool $includeTrashed whether the forms in the trash are returned too
	 * @param list<string> $teamIds teams whose forms are returned too
	 * @return Form[]
	 */
	public function findAllByOwnerId(string $ownerId, ?string $queryTerm = null, bool $includeTrashed = false, array $teamIds = []): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where($this->ownedBy($qb, $ownerId, $teamIds))
			//Last updated forms first, then newest forms first
			->addOrderBy('last_updated', 'DESC')
			->addOrderBy('created', 'DESC');

		if (!$includeTrashed) {
			$qb->andWhere($qb->expr()->isNull('deleted_at'));
		}

		if ($queryTerm) {
			$likeParameter = '%' . $this->db->escapeLikeParameter($queryTerm) . '%';
			$qb->andWhere(
				$qb->expr()->orX(
					$qb->expr()->iLike('title', $qb->createNamedParameter($likeParameter, IQueryBuilder::PARAM_STR, ':query_term_title')),
					$qb->expr()->iLike('description', $qb->createNamedParameter($likeParameter, IQueryBuilder::PARAM_STR, ':query_term_description'))
				)
			);
		}

		return $this->findEntities($qb);
	}

	/**
	 * Get the forms of an owner that are in the trash, most recently trashed first
	 *
	 * @param int $notBefore Unix timestamp; forms moved to the trash earlier are due for permanent deletion and left out
	 * @param list<string> $teamIds teams whose forms are returned too
	 * @return Form[]
	 */
	public function findTrashedByOwnerId(string $ownerId, int $notBefore, array $teamIds = []): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where($this->ownedBy($qb, $ownerId, $teamIds))
			->andWhere($qb->expr()->gte('deleted_at', $qb->createNamedParameter($notBefore, IQueryBuilder::PARAM_INT)))
			->addOrderBy('deleted_at', 'DESC')
			->addOrderBy('id', 'DESC');

		return $this->findEntities($qb);
	}

	/**
	 * @param list<string> $teamIds
	 */
	private function ownedBy(IQueryBuilder $qb, string $ownerId, array $teamIds): ICompositeExpression {
		$ownedBy = $qb->expr()->orX($qb->expr()->eq('owner_id', $qb->createNamedParameter($ownerId)));
		if ($teamIds !== []) {
			$ownedBy->add($qb->expr()->in('team_id', $qb->createNamedParameter($teamIds, IQueryBuilder::PARAM_STR_ARRAY)));
		}
		return $ownedBy;
	}

	/**
	 * Get forms that were moved to the trash before the given time
	 *
	 * @param int $before Unix timestamp
	 * @param int $limit Maximum number of forms to return
	 * @return Form[]
	 */
	public function findTrashedBefore(int $before, int $limit): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->isNotNull('deleted_at'))
			->andWhere($qb->expr()->lt('deleted_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)))
			->orderBy('deleted_at', 'ASC')
			->setMaxResults($limit);

		return $this->findEntities($qb);
	}

	/**
	 * @param list<int> $formIds
	 * @return array<int, string> the owning team by form id, without the forms that belong to no team
	 */
	public function findTeamIds(array $formIds): array {
		$teamIds = [];
		foreach (array_chunk($formIds, 1000) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'team_id')
				->from($this->getTableName())
				->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->isNotNull('team_id'));
			$result = $qb->executeQuery();
			while ($row = $result->fetchAssociative()) {
				$teamIds[(int)$row['id']] = (string)$row['team_id'];
			}
			$result->closeCursor();
		}
		return $teamIds;
	}

	/**
	 * @return list<string> the teams that own forms, also forms in the trash
	 */
	public function findOwningTeamIds(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('team_id')
			->from($this->getTableName())
			->where($qb->expr()->isNotNull('team_id'));
		$result = $qb->executeQuery();
		$teamIds = array_map(strval(...), $result->fetchFirstColumn());
		$result->closeCursor();
		return $teamIds;
	}

	/**
	 * Get the forms of a team, also those in the trash
	 *
	 * @param ?string $exceptOwnerId leave out the forms with this owner
	 * @return list<Form>
	 */
	public function findByTeam(string $teamId, ?string $exceptOwnerId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId)));
		if ($exceptOwnerId !== null) {
			$qb->andWhere($qb->expr()->neq('owner_id', $qb->createNamedParameter($exceptOwnerId)));
		}
		return $this->findEntities($qb);
	}

	/**
	 * Get the forms that are shared with a team, except archived forms and forms in the trash
	 *
	 * @return list<Form> sorted by their last update, the latest first
	 */
	public function findSharedWithTeam(string $teamId): array {
		$qb = $this->db->getQueryBuilder();
		$shares = $this->db->getQueryBuilder();
		$shares->select('form_id')
			->from('forms_v2_shares')
			->where($shares->expr()->eq('share_type', $qb->createNamedParameter(IShare::TYPE_CIRCLE, IQueryBuilder::PARAM_INT)))
			->andWhere($shares->expr()->eq('share_with', $qb->createNamedParameter($teamId)));
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('id', $qb->createFunction($shares->getSQL())))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->andWhere($qb->expr()->neq('state', $qb->createNamedParameter(Constants::FORM_STATE_ARCHIVED, IQueryBuilder::PARAM_INT)))
			->orderBy('last_updated', 'DESC')
			->addOrderBy('id', 'DESC');
		return $this->findEntities($qb);
	}

	/**
	 * Store who owns the forms of a team, without a change of their last update
	 */
	public function updateOwnerOfTeam(string $teamId, string $ownerId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('owner_id', $qb->createNamedParameter($ownerId))
			->where($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId)))
			->andWhere($qb->expr()->neq('owner_id', $qb->createNamedParameter($ownerId)))
			->executeStatement();
	}

	/**
	 * Forget that a user created the forms of a team
	 */
	public function clearCreator(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('created_by', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->eq('created_by', $qb->createNamedParameter($userId)))
			->executeStatement();
	}

	/**
	 * Delete a Form including connected Questions, Submissions and shares.
	 * @param Form $form The form instance to delete
	 */
	public function deleteForm(Form $form): void {
		// Delete Submissions(incl. Answers), Questions(incl. Options), Shares and Form.
		$formId = $form->getId();
		$this->uploadedFilesShareService->removeAllForForm($form);
		$this->submissionMapper->deleteByForm($form);
		$this->shareMapper->deleteByForm($formId);
		$this->favoriteMapper->deleteByForm($formId);
		$this->formLabelMapper->deleteByForm($formId);
		$this->questionMapper->deleteByForm($formId);
		$this->commentsManager->deleteCommentsAtObject('forms', (string)$formId);
		$this->deleteUploadedFiles($form);
		$this->deleteFormFolder($form);
		$this->delete($form);
	}

	/**
	 * Delete the form folder from the file system
	 * @param Form $form The form instance
	 */
	private function deleteFormFolder(Form $form): void {
		try {
			foreach ($this->filePathHelper->getAllFormFolders($form) as $formFolder) {
				$formFolder->delete();
			}
		} catch (\Throwable $e) {
			$this->filePathHelper->deleteFilesLater($form);
			$this->logger->warning('Failed to delete form folder: {error}', [
				'error' => $e->getMessage(),
				'formId' => $form->getId(),
			]);
		}
	}

	/**
	 * Delete uploaded files for a form from the file system and database
	 * @param Form $form The form instance
	 */
	private function deleteUploadedFiles(Form $form): void {
		$fileIds = [];
		try {
			$fileIds = array_map(static fn (UploadedFile $uploadedFile): int => $uploadedFile->getFileId(), $this->uploadedFileMapper->findByFormId($form->getId()));
			$this->uploadedFileMapper->deleteByFormId($form->getId());
			foreach ($fileIds as $fileId) {
				$this->filePathHelper->findUploadedFile($form, $fileId)?->delete();
			}
		} catch (\Throwable $e) {
			$this->filePathHelper->deleteFilesLater($form, $fileIds);
			$this->logger->warning('Failed to delete uploaded files for form: {error}', [
				'error' => $e->getMessage(),
				'formId' => $form->getId(),
			]);
		}
	}

	/**
	 * Write the lock of the form, also when it did not change, so that the form stays locked for other writers until the transaction ends
	 */
	public function writeLock(Form $form): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('locked_by', $qb->createNamedParameter($form->getLockedBy()))
			->set('locked_until', $qb->createNamedParameter($form->getLockedUntil(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($form->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * Lock the form for other writers until the transaction ends, if its owner, team and lock are still the stored ones
	 *
	 * @return bool whether they are
	 */
	public function writeLockUnchanged(Form $form): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('owner_id', $qb->createNamedParameter($form->getOwnerId()))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($form->getId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('owner_id', $qb->createNamedParameter($form->getOwnerId())))
			->andWhere($form->getTeamId() === null
				? $qb->expr()->isNull('team_id')
				: $qb->expr()->eq('team_id', $qb->createNamedParameter($form->getTeamId())))
			->andWhere($form->getLockedUntil() === null
				? $qb->expr()->isNull('locked_until')
				: $qb->expr()->eq('locked_until', $qb->createNamedParameter($form->getLockedUntil(), IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement() > 0;
	}
}
