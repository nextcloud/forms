<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\Activity\ActivityManager;
use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
use OCA\Forms\BackgroundJob\CleanUpFormAccessJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\FavoriteMapper;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormLabelMapper;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Option;
use OCA\Forms\Db\OptionMapper;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Db\Share;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Db\Submission;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Events\FormSubmittedEvent;
use OCA\Forms\Exception\NoSuchFormException;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Helper\JumpHelper;
use OCA\Forms\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\IMapperException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Search\ISearchQuery;
use OCP\Security\ISecureRandom;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

/**
 * Trait for getting forms information in a service
 * @psalm-import-type FormsAnswer from ResponseDefinitions
 * @psalm-import-type FormsQuestion from ResponseDefinitions
 * @psalm-import-type FormsOption from ResponseDefinitions
 * @psalm-import-type FormsForm from ResponseDefinitions
 * @psalm-import-type FormsPermission from ResponseDefinitions
 * @psalm-import-type FormsShare from ResponseDefinitions
 */
class FormsService {
	/** Longest JSON of a webhook payload, below the 32000 characters of a background job argument */
	private const WEBHOOK_PAYLOAD_MAX_LENGTH = 30000;
	/** Length texts of answers are cut to first when a webhook payload is too long */
	private const WEBHOOK_TEXT_MAX_LENGTH = 2048;
	/** Shortest length texts of answers are cut to in a webhook payload */
	private const WEBHOOK_TEXT_MIN_LENGTH = 128;

	private readonly ?IUser $currentUser;

	public function __construct(
		IUserSession $userSession,
		private readonly ActivityManager $activityManager,
		private readonly FormMapper $formMapper,
		private readonly OptionMapper $optionMapper,
		private readonly QuestionMapper $questionMapper,
		private readonly ShareMapper $shareMapper,
		private readonly SubmissionMapper $submissionMapper,
		private readonly ConfigService $configService,
		private readonly IGroupManager $groupManager,
		private readonly IUserManager $userManager,
		private readonly ISecureRandom $secureRandom,
		private readonly CirclesService $circlesService,
		private readonly FilePathHelper $filePathHelper,
		private readonly IRootFolder $rootFolder,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly ConfirmationEmailService $confirmationEmailService,
		private readonly IUserMountCache $userMountCache,
		private readonly IJobList $jobList,
		private readonly FavoriteMapper $favoriteMapper,
		private readonly FormLabelMapper $formLabelMapper,
		private readonly AuditLogger $auditLogger,
		private readonly MediaService $mediaService,
		private readonly UploadedFilesShareService $uploadedFilesShareService,
	) {
		$this->currentUser = $userSession->getUser();
	}

	/**
	 * Create a form without content and with the default settings, which is not stored yet
	 */
	public function createEmptyForm(string $ownerId): Form {
		$form = new Form();
		$form->setOwnerId($ownerId);
		$form->setHash($this->generateFormHash());
		$form->setTitle('');
		$form->setDescription('');
		$form->setAccess([
			'permitAllUsers' => false,
			'showToAllUsers' => false,
		]);
		$form->setSubmitMultiple(false);
		$form->setAllowEditSubmissions(false);
		$form->setShowExpiration(false);
		$form->setExpires(0);
		$form->setOpens(0);
		$form->setIsAnonymous(false);
		return $form;
	}

	/**
	 * Create a new Form Hash
	 */
	public function generateFormHash(): string {
		return $this->secureRandom->generate(
			16,
			ISecureRandom::CHAR_HUMAN_READABLE
		);
	}

	/**
	 * Load options corresponding to question
	 *
	 * @param integer $questionId
	 * @return list<FormsOption>
	 */
	private function getOptions(int $questionId): array {
		$optionList = [];
		try {
			$optionEntities = $this->optionMapper->findByQuestion($questionId);
			foreach ($optionEntities as $optionEntity) {
				$optionList[] = $optionEntity->read();
			}
		} catch (DoesNotExistException) {
			//handle silently
		}

		return $optionList;
	}

	/**
	 * The file types and extensions a file question takes, as for the `accept` attribute of a file input, empty for other questions
	 *
	 * @param string $type the question type
	 * @param array<string, mixed>|\stdClass|null $extraSettings the extra settings of the question
	 * @return list<string> the MIME types, with `/*` added to a bare type, and the extensions with a leading dot
	 */
	public static function getAccept(string $type, array|\stdClass|null $extraSettings): array {
		$extraSettings = (array)$extraSettings;
		if ($type !== Constants::ANSWER_TYPE_FILE) {
			return [];
		}
		$accept = array_values(array_map(static fn (string $fileType): string => str_contains($fileType, '/') ? $fileType : $fileType . '/*', $extraSettings['allowedFileTypes'] ?? []));
		foreach ($extraSettings['allowedFileExtensions'] ?? [] as $extension) {
			$accept[] = '.' . $extension;
		}
		return $accept;
	}

	/**
	 * Whether a question asks for a minimum number of options, which makes it required
	 *
	 * @param string $type the question type
	 * @param array<string, mixed>|\stdClass|null $extraSettings the extra settings of the question
	 */
	public static function requiresOptions(string $type, array|\stdClass|null $extraSettings): bool {
		return $type === Constants::ANSWER_TYPE_MULTIPLE && (((array)$extraSettings)['optionsLimitMin'] ?? 0) > 0;
	}

	/**
	 * Load questions corresponding to form
	 *
	 * @param integer $formId
	 * @return list<FormsQuestion>
	 */
	public function getQuestions(int $formId): array {
		$questionList = [];
		try {
			$questionEntities = $this->questionMapper->findByForm($formId);

			$questionIds = array_map(static fn (Question $question) => $question->getId(), $questionEntities);
			$optionsByQuestion = [];
			foreach ($this->optionMapper->findByQuestions($questionIds) as $optionEntity) {
				$optionsByQuestion[$optionEntity->getQuestionId()][] = $optionEntity;
			}

			foreach ($questionEntities as $questionEntity) {
				$question = $questionEntity->read();
				$question['options'] = array_map(
					static fn (Option $option) => $option->read(),
					$optionsByQuestion[$question['id']] ?? []
				);
				$question['accept'] = self::getAccept($question['type'], $question['extraSettings'] ?? null);
				if (self::requiresOptions($question['type'], $question['extraSettings'] ?? null)) {
					$question['isRequired'] = true;
				}
				$questionList[] = $question;
			}
		} catch (DoesNotExistException) {
			//handle silently
		}

		return $questionList;
	}

	/**
	 * Load specific question
	 *
	 * @param integer $questionId id of the question
	 * @return ?FormsQuestion
	 */
	public function getQuestion(int $questionId): ?array {
		try {
			$questionEntity = $this->questionMapper->findById($questionId);
			$question = $questionEntity->read();
			$question['options'] = $this->getOptions($question['id']);
			$question['accept'] = self::getAccept($question['type'], $question['extraSettings'] ?? null);
			if (self::requiresOptions($question['type'], $question['extraSettings'] ?? null)) {
				$question['isRequired'] = true;
			}
			return $question;
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Detect the type of the media of questions and their options again before they are shown, so media whose
	 * share was removed or is no longer public lose their type and are not loaded from their share
	 *
	 * @param list<FormsQuestion> $questions
	 * @return list<FormsQuestion>
	 */
	private function withCurrentMediaTypes(array $questions): array {
		return array_map(function (array $question): array {
			if (is_array($question['extraSettings'] ?? null) && is_array($question['extraSettings']['media'] ?? null)) {
				$question['extraSettings']['media'] = $this->mediaService->withCurrentType($question['extraSettings']['media']);
			}
			foreach ($question['options'] as $index => $option) {
				if (is_array($option['media'] ?? null)) {
					$question['options'][$index]['media'] = $this->mediaService->withCurrentType($option['media']);
				}
			}
			return $question;
		}, $questions);
	}

	/**
	 * Prepare the media of questions to be shown to the current user: detect their type again, see
	 * {@see withCurrentMediaTypes()}, and remove the media of options that respondents are not shown, as only
	 * images are shown with options, unless the user can edit the form
	 *
	 * @param list<FormsQuestion> $questions
	 * @param bool $canEdit whether the current user can edit the form of the questions
	 * @return list<FormsQuestion>
	 */
	public function withMediaShownToUser(array $questions, bool $canEdit): array {
		$questions = $this->withCurrentMediaTypes($questions);
		if ($canEdit) {
			return $questions;
		}
		return array_map(static function (array $question): array {
			foreach ($question['options'] as $index => $option) {
				if (($option['media']['type'] ?? null) !== Constants::MEDIA_TYPE_IMAGE) {
					$question['options'][$index]['media'] = null;
				}
			}
			return $question;
		}, $questions);
	}

	/**
	 * Load shares corresponding to form
	 *
	 * @param integer $formId
	 * @param ?list<Share> $shareEntities all shares of this form and of no other form if already loaded, null to load them
	 * @return list<FormsShare>
	 */
	public function getShares(int $formId, ?array $shareEntities = null): array {
		$shareList = [];

		$shareEntities ??= $this->shareMapper->findByForm($formId);
		foreach ($shareEntities as $shareEntity) {
			$share = $shareEntity->read();
			$share['displayName'] = $this->getShareDisplayName($share);
			$shareList[] = $share;
		}

		return $shareList;
	}

	/**
	 * Load the shares of a form with whether the current user may change them, and for the owner and admins of the team
	 * that owns the form whether the user who created them is no member of the team any more
	 *
	 * @param list<Share> $shareEntities all shares of the form and of no other form
	 * @return list<FormsShare>
	 */
	private function getSharesWithEditState(Form $form, array $shareEntities): array {
		return array_map(
			fn (array $share, Share $shareEntity): array => [
				...$share,
				'canEdit' => $this->canEditShare($form, $shareEntity),
				...$this->getFormerCreator($form, $shareEntity),
			],
			$this->getShares($form->getId(), $shareEntities),
			$shareEntities,
		);
	}

	/**
	 * Get whether a share of a team form was created by someone who is no member of the team any more, and their name.
	 * Nobody counts as former member while the membership cannot be determined.
	 *
	 * @return array{createdByFormerMember?: bool, creatorDisplayName?: ?string} empty for users who are not owner or admin of the team, without a name if the account was deleted
	 */
	private function getFormerCreator(Form $form, Share $share): array {
		if ($form->getTeamId() === null || !$this->isFormOwner($form)) {
			return [];
		}
		$creator = $share->getCreatedBy();
		$isFormerMember = !$this->isOwningTeam($form, (int)$share->getShareType(), (string)$share->getShareWith())
			&& ($creator === null || $this->getTeamLevel($form, $creator) === 0);
		return [
			'createdByFormerMember' => $isFormerMember,
			'creatorDisplayName' => $isFormerMember && $creator !== null ? $this->userManager->getDisplayName($creator) ?? $creator : null,
		];
	}

	/**
	 * Get a form data
	 *
	 * @param Form $form
	 * @param bool $withShares whether to add what only users who open the form in the app need: its shares, team, rights and the path of the linked file
	 * @return FormsForm
	 * @throws IMapperException
	 */
	public function getForm(Form $form, bool $withShares = true): array {
		$result = $form->read();
		$shares = $this->shareMapper->findByForm($form->getId());
		$permissions = $this->getPermissions($form, $shares);
		$result['questions'] = $this->canSeeQuestions($form, $permissions)
			? $this->withMediaShownToUser($this->getQuestions($form->getId()), in_array(Constants::PERMISSION_EDIT, $permissions, true))
			: [];
		$result['shares'] = $withShares && in_array(Constants::PERMISSION_EDIT, $permissions, true) ? $this->getSharesWithEditState($form, $shares) : [];

		// Append permissions for current user.
		$result['permissions'] = $permissions;
		// Append canSubmit, to be able to show proper EmptyContent on internal view.
		$result['canSubmit'] = $this->canSubmit($form, $shares);
		// Append isMaxSubmissionsReached to show proper message on submit view.
		$maxSubmissions = $form->getMaxSubmissions();
		$hasResultsPermission = in_array(Constants::PERMISSION_RESULTS, $permissions, true);
		$submissionCount = $maxSubmissions !== null || $hasResultsPermission
			? $this->submissionMapper->countSubmissions($form->getId())
			: 0;
		$result['isMaxSubmissionsReached'] = $this->hasReachedMaxSubmissions($form, $submissionCount);

		// Append submissionCount if currentUser has permissions to see results
		if ($hasResultsPermission) {
			$result['submissionCount'] = $submissionCount;
		} elseif ($this->currentUser) {
			$userSubmissionCount = $this->submissionMapper->countSubmissions($form->getId(), $this->currentUser->getUID());
			if ($userSubmissionCount > 0) {
				$result['submissionCount'] = $userSubmissionCount;
			}
		}

		if ($withShares) {
			$result['teamName'] = $this->getTeamName($form);
			$result = [...$result, ...$this->getUserRights($form)];
			$result = [...$result, ...$this->getTeamFolderInfo($form, $permissions)];
		}

		if ($withShares && $result['fileId']) {
			try {
				$result['filePath'] = $this->getFilePath($form);
				// If file was deleted, set filePath to null
			} catch (NotFoundException) {
				$result['filePath'] = null;
			}
		}

		return $result;
	}

	/**
	 * Create partial forms, as returned by Forms-Lists.
	 *
	 * @param Form[] $forms
	 * @return list<array>
	 * @throws IMapperException
	 */
	public function getPartialFormArrays(array $forms): array {
		$results = [];
		$formIdsWithResultsPermission = [];
		$formIdsWithoutResultsPermission = [];
		$shares = [];
		$shareTypes = [];
		$favoriteFormIds = [];
		$labelIds = [];
		if ($this->currentUser !== null) {
			$favoriteFormIds = array_flip($this->favoriteMapper->findFormIdsByUser($this->currentUser->getUID()));
			$labelIds = $this->formLabelMapper->findLabelIdsByUser($this->currentUser->getUID());
			$ownFormIds = [];
			$sharedFormIds = [];
			foreach ($forms as $form) {
				if ($this->isFormOwner($form)) {
					$ownFormIds[] = $form->getId();
				} else {
					$sharedFormIds[] = $form->getId();
				}
			}
			if ($ownFormIds !== []) {
				$shareTypes = $this->shareMapper->findShareTypesByForms($ownFormIds);
			}
			if ($sharedFormIds !== []) {
				$shares = $this->shareMapper->findByForms($sharedFormIds);
			}
		}

		foreach ($forms as $key => $form) {
			$ownerId = $form->getOwnerId();
			$permissions = $this->getPermissions($form, $shares[$form->getId()] ?? []);
			$results[$key] = [
				'id' => $form->getId(),
				'hash' => $form->getHash(),
				'title' => $form->getTitle(),
				'ownerId' => $ownerId,
				'ownerDisplayName' => $this->userManager->getDisplayName($ownerId) ?? $ownerId,
				'shareTypes' => $shareTypes[$form->getId()] ?? [],
				'teamId' => $form->getTeamId(),
				'teamName' => $this->getTeamName($form),
				...$this->getUserRights($form),
				'expires' => $form->getExpires(),
				'opens' => $form->getOpens(),
				'lastUpdated' => $form->getLastUpdated(),
				'permissions' => $permissions,
				'partial' => true,
				'state' => $form->getState(),
				'lockedBy' => $form->getLockedBy(),
				'lockedUntil' => $form->getLockedUntil(),
				'favorite' => isset($favoriteFormIds[$form->getId()]),
				'labels' => $labelIds[$form->getId()] ?? [],
				'headerImage' => $form->getHeaderImage(),
				'deletedAt' => $form->getDeletedAt(),
				'color' => $form->getColor(),
			];
			if ($this->isFormOwner($form)) {
				$results[$key]['access'] = $form->getAccess();
			}

			if (in_array(Constants::PERMISSION_RESULTS, $permissions)) {
				$formIdsWithResultsPermission[$key] = $form->getId();
			} else {
				$formIdsWithoutResultsPermission[$key] = $form->getId();
			}
		}

		// Append submissionCount if currentUser has permissions to see results
		$submissionCounts = $this->submissionMapper->countSubmissionsByForms(array_values($formIdsWithResultsPermission));
		foreach ($formIdsWithResultsPermission as $key => $formId) {
			$results[$key]['submissionCount'] = $submissionCounts[$formId] ?? 0;
		}

		if ($formIdsWithoutResultsPermission !== [] && $this->currentUser !== null) {
			$userSubmissionCounts = $this->submissionMapper->countSubmissionsByForms(array_values($formIdsWithoutResultsPermission), $this->currentUser->getUID());
			foreach ($formIdsWithoutResultsPermission as $key => $formId) {
				$userSubmissionCount = $userSubmissionCounts[$formId] ?? 0;
				if ($userSubmissionCount > 0) {
					$results[$key]['submissionCount'] = $userSubmissionCount;
					// Append `results` permission if user has submitted to the form
					$results[$key]['permissions'][] = Constants::PERMISSION_RESULTS;
				}
			}
		}

		return array_values($results);
	}

	/**
	 * Get a form data without sensitive informations
	 *
	 * @param Form $form
	 * @return array
	 * @throws IMapperException
	 */
	public function getPublicForm(Form $form): array {
		$formData = $this->getForm($form, false);

		// Remove sensitive data
		unset($formData['access']);
		unset($formData['ownerId']);
		unset($formData['teamId']);
		unset($formData['shares']);
		unset($formData['fileId']);
		unset($formData['filePath']);
		unset($formData['fileFormat']);
		unset($formData['fileTechnicalKeys']);
		unset($formData['lockedBy']);
		unset($formData['lockedUntil']);
		unset($formData['confirmationEmailSubject']);
		unset($formData['confirmationEmailBody']);
		unset($formData['confirmationEmailQuestionId']);

		return $formData;
	}

	/**
	 * Helper that retrieves a form if the current user is allowed to edit it
	 * This throws an exception in case either the form is not found or permissions are missing.
	 * @param int $formId The form ID to retrieve
	 * @param bool $includeTrashed whether a form in the trash is returned too
	 * @throws NoSuchFormException If the form was not found or the current user has no permission to edit
	 */
	public function getFormIfAllowed(int $formId, string $permissions = 'all', bool $includeTrashed = false): Form {
		try {
			$form = $this->formMapper->findById($formId, $includeTrashed);
		} catch (IMapperException) {
			$this->logger->debug('Could not find form');
			throw new NoSuchFormException('Could not find form');
		}

		if ($form->getDeletedAt() !== null && !$this->canEditForm($form)) {
			$this->logger->debug('Could not find form');
			throw new NoSuchFormException('Could not find form');
		}

		switch ($permissions) {
			case Constants::PERMISSION_SUBMIT:
				if (!$this->hasUserAccess($form)) {
					$this->logger->debug('User has no permissions to get this form');
					throw new NoSuchFormException('User has no permissions to get this form', Http::STATUS_FORBIDDEN);
				}
				break;
			case Constants::PERMISSION_RESULTS:
				if (!$this->canSeeResults($form)) {
					$this->logger->debug('The current user has no permission to get the results for this form');
					throw new NoSuchFormException($this->l10n->t('The current user has no permission to get the results for this form'), Http::STATUS_FORBIDDEN);
				}
				break;
			case Constants::PERMISSION_RESULTS_DELETE:
				if (!$this->canDeleteResults($form)) {
					$this->logger->debug('This form is not owned by the current user and user has no `results_delete` permission');
					throw new NoSuchFormException('This form is not owned by the current user and user has no `results_delete` permission', Http::STATUS_FORBIDDEN);
				}
				break;
			case Constants::PERMISSION_EDIT:
				if (!$this->canEditForm($form)) {
					$this->logger->debug('This form is not owned by the current user and user has no `edit` permission');
					throw new NoSuchFormException($this->l10n->t('You are not allowed to edit this form'), Http::STATUS_FORBIDDEN);
				}
				break;
			case Constants::FORM_ACTION_SHARE:
				if (!$this->canShareForm($form)) {
					$this->logger->debug('The current user is not allowed to share this form');
					throw new NoSuchFormException($this->l10n->t('This form is not owned by the current user'), Http::STATUS_FORBIDDEN);
				}
				break;
			case Constants::FORM_ACTION_TRASH:
				if (!$this->canTrashForm($form)) {
					$this->logger->debug('The current user is not allowed to move this form to the trash or restore it');
					throw new NoSuchFormException($this->l10n->t('This form is not owned by the current user'), Http::STATUS_FORBIDDEN);
				}
				break;
			default:
				// By default we request full permissions
				if (!$this->isFormOwner($form)) {
					$this->logger->debug('This form is not owned by the current user');
					throw new NoSuchFormException($this->l10n->t('This form is not owned by the current user'), Http::STATUS_FORBIDDEN);
				}
				break;
		}
		return $form;
	}

	/**
	 * Get the public link share with the given token
	 *
	 * @param string $hash The token of the public link share
	 * @throws DoesNotExistException If there is no public link share with this token, sharing by link is disabled,
	 *                               or the owner of the form, on a team form the creator of the share, is disabled and shares of disabled accounts are hidden
	 * @throws MultipleObjectsReturnedException If more than one public link share has this token
	 */
	public function getPublicShare(string $hash): Share {
		if (!$this->configService->getAllowPublicLink()) {
			throw new DoesNotExistException('Sharing by link is disabled');
		}
		$share = $this->shareMapper->findPublicShareByHash($hash);
		if ($this->configService->getHideDisabledUserShares()) {
			$form = $this->formMapper->findById($share->getFormId(), true);
			$sharedBy = $form->getTeamId() === null ? $form->getOwnerId() : $share->getCreatedBy();
			if ($sharedBy !== null && $this->userManager->get($sharedBy)?->isEnabled() === false) {
				throw new DoesNotExistException('The user who shared the form is disabled');
			}
		}
		return $share;
	}

	/**
	 * Whether a public link share of a team form does not work as the user who created it is disabled
	 */
	public function isLinkOfDisabledCreator(Share $share): bool {
		return (int)$share->getShareType() === IShare::TYPE_LINK
			&& $share->getCreatedBy() !== null
			&& $this->configService->getHideDisabledUserShares()
			&& $this->userManager->get($share->getCreatedBy())?->isEnabled() === false;
	}

	/**
	 * The read-only answers of a public link share by question id, empty if the form has no share with this hash
	 *
	 * @return array<array>
	 */
	public function getReadOnlyAnswers(int $formId, string $shareHash): array {
		if ($shareHash === '') {
			return [];
		}
		try {
			$share = $this->getPublicShare($shareHash);
		} catch (DoesNotExistException) {
			return [];
		}
		return $share->getFormId() === $formId ? $share->getReadOnlyAnswers() : [];
	}

	public function loadFormForSubmission(int $formId, string $shareHash): Form {
		try {
			$form = $this->formMapper->findById($formId);
		} catch (IMapperException) {
			$this->logger->debug('Could not find form');
			throw new NoSuchFormException('Could not find form');
		}

		// Does the user have access to the form (Either by logged-in user, or by providing public share-hash.)
		try {
			$isPublicShare = false;

			// If hash given, find the corresponding share & check if hash corresponds to given formId.
			if ($shareHash !== '') {
				// Public link share
				$share = $this->getPublicShare($shareHash);
				if ($share->getFormId() === $formId) {
					$isPublicShare = true;
				}
			}
		} catch (DoesNotExistException) {
			// $isPublicShare already false.
		} finally {
			// Now forbid, if no public share and no direct share.
			if (!$isPublicShare && !$this->hasUserAccess($form)) {
				throw new NoSuchFormException('Not allowed to access this form', Http::STATUS_FORBIDDEN);
			}
		}

		// Not allowed if form has expired.
		if ($this->hasFormExpired($form)) {
			throw new OCSForbiddenException('This form is no longer taking answers');
		}

		if (!$this->hasFormOpened($form)) {
			throw new OCSForbiddenException('This form is not yet taking answers');
		}

		return $form;
	}

	/**
	 * Get the public link share of a form that may show the summary of its results, also after the form has closed
	 *
	 * @param int $formId The form ID
	 * @param string $shareHash The token of the public link share
	 * @throws NoSuchFormException If the form has no public link share with this token or the share has no `results_summary` permission
	 * @throws OCSForbiddenException If the form is not yet open
	 */
	public function getPublicResultsShare(int $formId, string $shareHash): Share {
		try {
			$share = $this->getPublicShare($shareHash);
			$form = $this->formMapper->findById($formId);
		} catch (IMapperException) {
			throw new NoSuchFormException('Could not find form');
		}

		if ($share->getFormId() !== $formId || !in_array(Constants::PERMISSION_RESULTS_SUMMARY, $share->getPermissions(), true)) {
			throw new NoSuchFormException('Could not find form');
		}

		if (!$this->hasFormOpened($form)) {
			throw new OCSForbiddenException('This form is not yet taking answers');
		}

		return $share;
	}

	/**
	 * Throws if another user holds an unexpired or permanent lock on the form
	 *
	 * @throws OCSForbiddenException if the form is locked by another user
	 */
	public function checkFormLock(Form $form): void {
		if ($form->isMovingFiles()) {
			throw new OCSForbiddenException($this->l10n->t('The files of the form are being moved'));
		}
		if (
			$form->getLockedBy() !== null
			&& $form->getLockedBy() !== $this->currentUser->getUID()
			&& ($form->getLockedUntil() >= time() || $form->getLockedUntil() === 0)
		) {
			throw new OCSForbiddenException($this->l10n->t('Form is currently locked by another user.'));
		}
	}

	/**
	 * Locks the given form for the current user for a duration of 15 minutes.
	 *
	 * @param Form $form The form instance to lock.
	 */
	public function obtainFormLock(Form $form): void {
		$this->checkFormLock($form);

		$form->setLockedBy($this->currentUser->getUID());
		$form->setLockedUntil(time() + 15 * 60);
	}

	/**
	 * Locks the given form for a change that only takes access away. It is also possible while the files of the form are
	 * being moved, the form keeps the lock of the move then.
	 *
	 * @throws OCSForbiddenException if the form is locked by another user
	 */
	public function obtainFormLockToRemoveAccess(Form $form): void {
		if (!$form->isMovingFiles()) {
			$this->obtainFormLock($form);
		}
	}

	/**
	 * Get the level of a user in the team that owns a form
	 *
	 * @return ?int 0 if the form is no team form or the user is no member of its team, null if the level could not be determined
	 */
	private function getTeamLevel(Form $form, string $userId): ?int {
		$teamId = $form->getTeamId();
		return $teamId === null ? 0 : $this->circlesService->getUserLevel($teamId, $userId);
	}

	/**
	 * Whether a user has the rights of the owner of a form: its owner, or the owner and admins of the team that owns it.
	 * While the role in the team cannot be determined, only the user stored as owner has them.
	 *
	 * @param ?string $userId the user to check, null for the current user
	 */
	public function isFormOwner(Form $form, ?string $userId = null): bool {
		$userId ??= $this->currentUser?->getUID();
		if ($userId === null) {
			return false;
		}
		$teamLevel = $form->getTeamId() === null ? null : $this->getTeamLevel($form, $userId);
		return $teamLevel === null ? $form->getOwnerId() === $userId : $teamLevel >= Constants::TEAM_LEVEL_ADMIN;
	}

	/**
	 * Whether the current user may create shares of a form: its owner, or every member of the team that owns it
	 */
	public function canShareForm(Form $form): bool {
		return $this->currentUser !== null
			&& ($this->isFormOwner($form) || $this->getTeamLevel($form, $this->currentUser->getUID()) >= Constants::TEAM_LEVEL_MEMBER);
	}

	/**
	 * Whether the current user may change or delete a share of a form: the owner of the form every share, and members of
	 * the team that owns it the shares they created. Nobody may change the share that gives the team access to its form.
	 */
	public function canEditShare(Form $form, Share $share): bool {
		if ($this->isOwningTeam($form, (int)$share->getShareType(), (string)$share->getShareWith())) {
			return false;
		}
		return $this->isFormOwner($form)
			|| ($share->getCreatedBy() !== null && $share->getCreatedBy() === $this->currentUser?->getUID() && $this->canShareForm($form));
	}

	/**
	 * Whether a share target is the team that owns the form
	 */
	public function isOwningTeam(Form $form, int $shareType, string $shareWith): bool {
		return $form->getTeamId() !== null && $shareType === IShare::TYPE_CIRCLE && $shareWith === $form->getTeamId();
	}

	/**
	 * Whether the current user may move a form to the trash and restore it: its owner, or the member of the team that
	 * owns it who brought the form into the team
	 */
	public function canTrashForm(Form $form): bool {
		return $this->isFormOwner($form)
			|| ($form->getCreatedBy() !== null && $form->getCreatedBy() === $this->currentUser?->getUID()
				&& $this->getTeamLevel($form, $form->getCreatedBy()) >= Constants::TEAM_LEVEL_MEMBER);
	}

	/**
	 * @return array{isOwner: bool, canShare: bool, canTrash: bool} what the current user may do with a form beyond their permissions
	 */
	private function getUserRights(Form $form): array {
		return [
			'isOwner' => $this->isFormOwner($form),
			'canShare' => $this->canShareForm($form),
			'canTrash' => $this->canTrashForm($form),
		];
	}

	private function getTeamName(Form $form): ?string {
		return $form->getTeamId() === null ? null : $this->circlesService->getTeamName($form->getTeamId());
	}

	/**
	 * Get whether the team that owns a form has a folder, null if it is not available at the moment, and where the current user finds it in their files
	 *
	 * @param list<FormsPermission> $permissions of the current user, who needs to be able to edit the form or see its results
	 * @return array{hasTeamFolder: ?bool, teamFolderPath: ?string}
	 */
	private function getTeamFolderInfo(Form $form, array $permissions): array {
		if ($form->getTeamId() === null || $this->currentUser === null
			|| array_intersect([Constants::PERMISSION_EDIT, Constants::PERMISSION_RESULTS], $permissions) === []) {
			return ['hasTeamFolder' => null, 'teamFolderPath' => null];
		}
		try {
			$storageFolder = $this->filePathHelper->getStorageFolder($form);
		} catch (TeamFolderNotAvailableException) {
			return ['hasTeamFolder' => null, 'teamFolderPath' => null];
		} catch (NotFoundException|NotPermittedException) {
			return ['hasTeamFolder' => false, 'teamFolderPath' => null];
		}
		$userFolder = $this->rootFolder->getUserFolder($this->currentUser->getUID());
		$teamFolder = $userFolder->getFirstNodeById($storageFolder->getId());
		return [
			'hasTeamFolder' => true,
			'teamFolderPath' => $teamFolder === null ? null : $userFolder->getRelativePath($teamFolder->getPath()),
		];
	}

	/**
	 * Get current users permissions on a form
	 *
	 * @param Form $form
	 * @param ?list<Share> $shares all shares of this form and of no other form if already loaded, null to load them
	 * @return list<FormsPermission>
	 */
	public function getPermissions(Form $form, ?array $shares = null): array {
		if (!$this->currentUser) {
			return [];
		}

		// Owner is allowed to do everything
		if ($this->isFormOwner($form)) {
			return Constants::PERMISSION_ALL;
		}

		$permissions = [];
		$teamLevel = $this->getTeamLevel($form, $this->currentUser->getUID()) ?? 0;
		if ($teamLevel >= Constants::TEAM_LEVEL_MODERATOR) {
			$permissions = Constants::PERMISSION_ALL;
		} elseif ($teamLevel >= Constants::TEAM_LEVEL_MEMBER) {
			$permissions = Constants::PERMISSIONS_TEAM_MEMBER;
		}
		$shares = $this->getSharesWithUser($form->getId(), $this->currentUser->getUID(), $shares);
		foreach ($shares as $share) {
			$permissions = array_merge($permissions, $share->getPermissions());
		}

		// Fall back to submit permission if access is granted to all users
		if (count($permissions) === 0) {
			$access = $form->getAccess();
			if ($access['permitAllUsers'] && $this->configService->getAllowPermitAll()) {
				$permissions = [Constants::PERMISSION_SUBMIT];
			}
		}

		return array_values(array_unique($permissions));
	}

	/**
	 * Can the current user see the questions of a form.
	 * Before the opening date only users who can edit the form or see its results can see them.
	 *
	 * @param ?list<FormsPermission> $permissions the permissions of the current user if already known, null to load them
	 */
	public function canSeeQuestions(Form $form, ?array $permissions = null): bool {
		if ($this->hasFormOpened($form)) {
			return true;
		}

		$permissions ??= $this->getPermissions($form);
		return in_array(Constants::PERMISSION_EDIT, $permissions, true)
			|| in_array(Constants::PERMISSION_RESULTS, $permissions, true);
	}

	/**
	 * Can the current user edit a form
	 *
	 * @param Form $form
	 * @return boolean
	 */
	public function canEditForm(Form $form): bool {
		return in_array(Constants::PERMISSION_EDIT, $this->getPermissions($form));
	}

	/**
	 * Determines if the current user has permission to view the results of a given form.
	 *
	 * A user can see the results of a form if they have made at least one submission
	 * to the form or possess the required permission to view results.
	 *
	 * @param Form $form The form for which the results visibility is being checked.
	 * @param ?int $submissionCount the number of the user's submissions to the form if already counted, null to count them
	 * @param ?list<Share> $shares all shares of the form if already loaded, null to load them
	 * @return bool True if the user can see the results, false otherwise.
	 */
	public function canSeeResults(Form $form, ?int $submissionCount = null, ?array $shares = null): bool {
		return ($submissionCount ?? $this->submissionMapper->countSubmissions($form->getId(), $this->currentUser->getUID())) > 0
			|| in_array(Constants::PERMISSION_RESULTS, $this->getPermissions($form, $shares));
	}

	/**
	 * Determines if the current user has permission to delete the results of a given form.
	 *
	 * A user can delete the results of a form if the form is not archived and one of the following conditions is met:
	 * - The user has the "results_delete" permission.
	 * - The user has not submitted any responses, and the form allows editing.
	 * - The form is not archived.
	 *
	 * @param Form $form The form for which the results deletion permission is being checked.
	 * @return bool True if the user can delete the results, false otherwise.
	 */
	public function canDeleteResults(Form $form): bool {
		// Do not allow deleting results on archived forms
		if ($this->isFormArchived($form)) {
			return false;
		}

		// Allow deleting results if the current user has the "results_delete" permission
		if (in_array(Constants::PERMISSION_RESULTS_DELETE, $this->getPermissions($form))) {
			return true;
		}

		// Allow deleting results if the current user has already submitted
		if ($form->getAllowEditSubmissions() && $this->submissionMapper->countSubmissions($form->getId(), $this->currentUser->getUID()) > 0) {
			return true;
		}

		return false;
	}

	/**
	 * Can the user submit a form
	 *
	 * @param Form $form
	 * @param ?list<Share> $shares all shares of this form and of no other form if already loaded, null to load them
	 * @return boolean
	 */
	public function canSubmit(Form $form, ?array $shares = null): bool {
		// We cannot control how many time users can submit if public link available
		if ($this->hasPublicLink($form, $shares)) {
			return true;
		}

		if ($this->currentUser === null) {
			return false;
		}

		// Owner is always allowed to submit
		if ($this->isFormOwner($form)) {
			return true;
		}

		// Refuse access, if submitMultiple is not set and user already has taken part.
		if (
			!$form->getSubmitMultiple()
			&& $this->submissionMapper->hasFormSubmissionsByUser($form, $this->currentUser->getUID())
		) {
			return false;
		}

		return true;
	}

	/**
	 * Searching Shares for public link
	 *
	 * @param Form $form
	 * @param ?list<Share> $shareEntities all shares of this form and of no other form if already loaded, null to load them
	 * @return boolean
	 */
	private function hasPublicLink(Form $form, ?array $shareEntities = null): bool {
		if (!$this->configService->getAllowPublicLink()) {
			return false;
		}
		$shareEntities ??= $this->shareMapper->findByForm($form->getId());
		foreach ($shareEntities as $shareEntity) {
			if ($shareEntity->getShareType() === IShare::TYPE_LINK) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if current user has access to this form
	 *
	 * @param Form $form
	 * @return boolean
	 */
	public function hasUserAccess(Form $form): bool {
		return $this->currentUser !== null
			&& $this->checkUserAccess($form, $this->currentUser->getUID()) === true;
	}

	/**
	 * Check if a user has access to this form
	 *
	 * @param Form $form
	 * @param string $userId
	 * @param ?array<Share> $shares the shares of the form, loaded if not given
	 * @return ?bool null if access depends on a team whose membership could not be determined,
	 *               or on access for all users while the administrator does not allow it
	 */
	public function checkUserAccess(Form $form, string $userId, ?array $shares = null): ?bool {
		if ($this->isFormOwner($form, $userId)) {
			return true;
		}

		$teamLevel = $this->getTeamLevel($form, $userId);
		if ($teamLevel >= Constants::TEAM_LEVEL_MEMBER) {
			return true;
		}
		$unknown = $teamLevel === null;
		if ($form->getAccess()['permitAllUsers']) {
			if ($this->configService->getAllowPermitAll()) {
				return true;
			}
			$unknown = true;
		}

		foreach ($shares ?? $this->shareMapper->findByForm($form->getId()) as $share) {
			$hasAccess = $this->isShareWithUser($share, $userId);
			if ($hasAccess === true) {
				return true;
			}
			$unknown = $unknown || $hasAccess === null;
		}

		return $unknown ? null : false;
	}

	/**
	 * Whether the form is listed in the navigation of the current user
	 *
	 * @return bool true if the user owns the form or it is among the shared forms shown to the user
	 */
	public function isFormListed(Form $form): bool {
		if ($this->currentUser === null) {
			return false;
		}
		if ($this->isFormOwner($form)) {
			return true;
		}
		foreach ($this->getSharedForms($this->currentUser) as $shared) {
			if ($shared->getId() === $form->getId()) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Make another user the owner of a form and remove its lock
	 */
	public function transferOwnership(Form $form, IUser $newOwner): void {
		if ($form->isMovingFiles()) {
			throw new OCSForbiddenException($this->l10n->t('The files of the form are being moved'));
		}
		$previousOwnerId = $form->getOwnerId();
		$form->setOwnerId($newOwner->getUID());
		$form->setLockedBy(null);
		$form->setLockedUntil(null);
		$this->formMapper->update($form);
		$this->auditLogger->log(Operation::FormOwnerTransferred, 'Ownership of form %s was transferred from "%s" to "%s"', [
			'formId' => $form->getId(),
			'oldOwnerId' => $previousOwnerId,
			'newOwnerId' => $form->getOwnerId(),
		]);
		$this->removeFormFavoritesAndLabelsWithoutAccess($form, null, $previousOwnerId);
	}

	/**
	 * Delete a form permanently with its questions, shares, submissions and uploaded files
	 *
	 * @param string $cause who deleted it: `user` (also an admin on the command line), `owner_deleted` (deleted with its owner), `team_deleted` (deleted with its team) or `retention` (the trash purge job)
	 */
	public function deleteForm(Form $form, string $cause = Constants::FORM_DELETE_CAUSE_USER): void {
		$shares = $this->shareMapper->findByForm($form->getId());
		$this->formMapper->deleteForm($form);
		foreach ($shares as $share) {
			$this->auditLogger->logShare(Operation::ShareDeleted, 'Share %s of form %s was deleted with the form', $share, ['teamId' => $form->getTeamId()]);
		}
		if ($cause === Constants::FORM_DELETE_CAUSE_RETENTION) {
			$this->auditLogger->log(Operation::FormDeleted, 'Form %s of "%s" was deleted permanently after %s days in the trash', [
				'formId' => $form->getId(),
				'ownerId' => $form->getOwnerId(),
				'days' => $this->configService->getTrashRetentionDays(),
				'cause' => $cause,
				'teamId' => $form->getTeamId(),
			]);
			return;
		}
		$this->auditLogger->log(Operation::FormDeleted, 'Form %s of "%s" was deleted', [
			'formId' => $form->getId(),
			'ownerId' => $form->getOwnerId(),
			'cause' => $cause,
			'teamId' => $form->getTeamId(),
		]);
	}

	/**
	 * Delete the shares of all forms with a deleted user, group or team
	 *
	 * @param int $shareType IShare::TYPE_USER, IShare::TYPE_GROUP or IShare::TYPE_CIRCLE
	 * @param string $shareWith id of the user, group or team
	 * @return list<int> ids of the forms that were shared with the user, group or team
	 */
	public function deleteSharesWith(int $shareType, string $shareWith): array {
		$shares = $this->shareMapper->findByShareWith($shareType, $shareWith);
		if ($shares === []) {
			return [];
		}
		$this->shareMapper->deleteByShareWith($shareType, $shareWith);

		$formIds = array_values(array_unique(array_map(static fn (Share $share): int => $share->getFormId(), $shares)));
		$teamIds = $this->formMapper->findTeamIds($formIds);
		$message = match ($shareType) {
			IShare::TYPE_GROUP => 'Share %s of form %s was deleted with the group it was for',
			IShare::TYPE_CIRCLE => 'Share %s of form %s was deleted with the team it was for',
			default => 'Share %s of form %s was deleted with the user it was for',
		};
		foreach ($shares as $share) {
			$this->auditLogger->logShare(Operation::ShareDeleted, $message, $share, ['teamId' => $teamIds[$share->getFormId()] ?? null]);
		}
		return $formIds;
	}

	/**
	 * Delete the public links a user created on forms of teams if they do not work as the user is disabled
	 */
	public function deleteLinksOfDisabledCreator(string $userId): void {
		$shares = array_filter($this->shareMapper->findByCreator($userId), $this->isLinkOfDisabledCreator(...));
		$teamIds = $this->formMapper->findTeamIds(array_values(array_map(static fn (Share $share): int => $share->getFormId(), $shares)));
		foreach ($shares as $share) {
			$this->shareMapper->delete($share);
			$this->auditLogger->logShare(Operation::ShareDeleted, 'Share %s of form %s was deleted with the disabled user who created it', $share, ['teamId' => $teamIds[$share->getFormId()] ?? null]);
		}
	}

	/**
	 * Forget that a deleted user created forms of teams and shares of them, which only the owner and admins of the team manage then
	 */
	public function clearCreator(string $userId): void {
		$this->formMapper->clearCreator($userId);
		$shares = $this->shareMapper->findByCreator($userId);
		$teamIds = $this->formMapper->findTeamIds(array_map(static fn (Share $share): int => $share->getFormId(), $shares));
		foreach ($shares as $share) {
			$share->setCreatedBy(null);
			$this->shareMapper->update($share);
			$this->auditLogger->logShare(Operation::ShareUpdated, 'The creator of share %s of form %s was removed with their account', $share, [
				'previousCreatedBy' => $userId,
				'teamId' => $teamIds[$share->getFormId()] ?? null,
			]);
		}
	}

	/**
	 * Move a form to the trash, from which it is deleted permanently after the configured retention. It is also possible
	 * while the files of the form are being moved.
	 *
	 * @throws OCSForbiddenException if the form is locked by another user
	 */
	public function moveFormToTrash(Form $form): void {
		if (!$form->isMovingFiles()) {
			$this->checkFormLock($form);
		}
		$form->setDeletedAt(time());
		$this->formMapper->update($form);
		$this->uploadedFilesShareService->removeAllForForm($form);
		$this->auditLogger->log(Operation::FormTrashed, 'Form %s of "%s" was moved to the trash', [
			'formId' => $form->getId(),
			'ownerId' => $form->getOwnerId(),
			'deletedPermanentlyAfter' => $this->getPermanentDeletionTime($form),
		]);
	}

	/**
	 * Take a form out of the trash and share its uploaded files again with everyone who may see its results, which happens
	 * after the move if they are being moved
	 *
	 * @throws OCSForbiddenException if the form is locked by another user
	 * @throws OCSNotFoundException if the form is not in the trash any more, or due for permanent deletion
	 */
	public function restoreForm(Form $form): void {
		if (!$form->isMovingFiles()) {
			$this->checkFormLock($form);
		}
		$deletedAt = $form->getDeletedAt();
		$notBefore = time() - $this->configService->getTrashRetentionDays() * 86400;
		if ($deletedAt === null || !$this->formMapper->restoreFromTrash($form->getId(), $deletedAt, $notBefore)) {
			throw new OCSNotFoundException('Form not found');
		}
		$form->setDeletedAt(null);
		$form->setLastUpdated(time());
		if (!$form->isMovingFiles()) {
			$this->uploadedFilesShareService->addAllForForm($form);
		}
		$this->auditLogger->log(Operation::FormRestored, 'Form %s of "%s" was restored from the trash', [
			'formId' => $form->getId(),
			'ownerId' => $form->getOwnerId(),
		]);
	}

	/**
	 * The time after which the purge job deletes a form in the trash permanently, null if it is not in the trash
	 */
	public function getPermanentDeletionTime(Form $form): ?int {
		$deletedAt = $form->getDeletedAt();
		return $deletedAt === null ? null : $deletedAt + $this->configService->getTrashRetentionDays() * 86400;
	}

	/**
	 * Remove the favorites and labels on each of the given forms of users who have no access to it any more
	 *
	 * Forms that do not exist any more are skipped.
	 *
	 * @param list<int> $formIds
	 * @param ?string $userId the only user whose access changed, null to check every user
	 */
	public function removeFavoritesAndLabelsWithoutAccess(array $formIds, ?string $userId = null): void {
		$formIds = array_unique([...$this->favoriteMapper->filterFormIds($formIds), ...$this->formLabelMapper->filterFormIds($formIds)]);
		foreach ($formIds as $formId) {
			try {
				$form = $this->formMapper->findById($formId, true);
			} catch (IMapperException) {
				continue;
			}
			$this->removeFormFavoritesAndLabelsWithoutAccess($form, null, $userId);
		}
	}

	/**
	 * Remove the favorites and labels on a form of every user who has no access to it any more
	 *
	 * Errors are logged, not thrown. Unless $inline is set, the check is handed to a queued CleanUpFormAccessJob.
	 *
	 * @param Form $form
	 * @param ?Share $removedShare the share whose removal changed the access, null to check every user
	 * @param ?string $userId the only user whose access changed, null to check every user
	 * @param bool $inline check the users in this call instead of queueing a CleanUpFormAccessJob
	 */
	public function removeFormFavoritesAndLabelsWithoutAccess(Form $form, ?Share $removedShare = null, ?string $userId = null, bool $inline = false): void {
		try {
			$userIds = array_values(array_unique([
				...$this->favoriteMapper->findUserIdsByForm($form->getId()),
				...$this->formLabelMapper->findUserIdsByForm($form->getId()),
			]));
			if ($removedShare !== null) {
				$userIds = match ($removedShare->getShareType()) {
					IShare::TYPE_USER => array_values(array_intersect($userIds, [$removedShare->getShareWith()])),
					IShare::TYPE_GROUP, IShare::TYPE_CIRCLE => $userIds,
					default => [],
				};
			}
			if ($userId !== null) {
				$userIds = array_values(array_intersect($userIds, [$userId]));
			}
			if ($userIds === []) {
				return;
			}
			if (!$inline) {
				$this->jobList->add(CleanUpFormAccessJob::class, [
					'formId' => $form->getId(),
					'shareType' => $removedShare?->getShareType(),
					'shareWith' => $removedShare?->getShareWith(),
					'userId' => $userId,
				]);
				return;
			}

			$shares = $this->shareMapper->findByForm($form->getId());
			$userIds = array_values(array_filter(
				$userIds,
				fn (string $userId) => $this->checkUserAccess($form, $userId, $shares) === false,
			));
			if ($userIds !== []) {
				$this->favoriteMapper->deleteByFormAndUsers($form->getId(), $userIds);
				$this->formLabelMapper->deleteByFormAndUsers($form->getId(), $userIds);
			}
		} catch (\Throwable $e) {
			$this->logger->error('Could not remove the favorites and labels of users without access to form {formId}', [
				'formId' => $form->getId(),
				'exception' => $e,
			]);
		}
	}

	/**
	 * Get the forms a user has the rights of the owner of: their own ones, and those of the teams they own or administrate
	 *
	 * @param ?string $queryTerm only return forms with this text in the title or description
	 * @return list<Form>
	 */
	public function getOwnedForms(IUser $user, ?string $queryTerm = null): array {
		$userId = $user->getUID();
		$teamIds = array_filter(
			$this->circlesService->getUserTeamIds($userId),
			fn (string $teamId): bool => $this->circlesService->getUserLevel($teamId, $userId) >= Constants::TEAM_LEVEL_ADMIN,
		);
		$forms = $this->formMapper->findAllByOwnerId($userId, $queryTerm, false, array_values($teamIds));
		return array_values(array_filter($forms, fn (Form $form): bool => $this->isFormOwner($form, $userId)));
	}

	/**
	 * Get the forms in the trash that the current user may restore, most recently trashed first
	 *
	 * @return list<Form>
	 */
	public function getTrashedForms(): array {
		$userId = $this->currentUser->getUID();
		$forms = $this->formMapper->findTrashedByOwnerId(
			$userId,
			time() - $this->configService->getTrashRetentionDays() * 86400,
			$this->circlesService->getUserTeamIds($userId),
		);
		return array_values(array_filter($forms, $this->canTrashForm(...)));
	}

	/**
	 * Get all forms shared to the user, without those they have the rights of the owner of
	 * @param IUser $user User to query shared forms for
	 * @param bool $filterShown Set to false to also include forms shared but not visible on sidebar
	 */
	public function getSharedForms(IUser $user, bool $filterShown = true): array {
		$groups = $this->groupManager->getUserGroupIds($user);
		$teams = $this->circlesService->getUserTeamIds($user->getUID());
		$forms = $this->formMapper->findSharedForms(
			$user->getUID(),
			$groups,
			$teams,
			$filterShown,
		);
		$forms = array_filter($forms, fn (Form $form): bool => !$this->isFormOwner($form, $user->getUID()));

		return $this->filterShownSharedForms($forms);
	}

	/**
	 * Filter the shared forms shown on the sidebar to the current user
	 *
	 * Expired forms are only shown if the user submitted to them or may see their results, as members of the team that owns a form may.
	 *
	 * @param array<array-key, Form> $forms
	 * @return array<array-key, Form> the shown forms, keys preserved
	 */
	private function filterShownSharedForms(array $forms): array {
		$userId = $this->currentUser->getUID();
		$expiredFormIds = $this->findExpiredFormIds(array_filter(
			$forms,
			fn (Form $form): bool => ($this->getTeamLevel($form, $userId) ?? 0) < Constants::TEAM_LEVEL_MEMBER,
		));
		if ($expiredFormIds === []) {
			return $forms;
		}

		$submissionCounts = $this->submissionMapper->countSubmissionsByForms($expiredFormIds, $userId);
		$shares = $this->shareMapper->findByForms($expiredFormIds);
		return array_filter(
			$forms,
			fn (Form $form) => !in_array($form->getId(), $expiredFormIds, true)
				|| $this->canSeeResults($form, $submissionCounts[$form->getId()] ?? 0, $shares[$form->getId()] ?? []),
		);
	}

	/**
	 * Check if the form is archived
	 * If a form is archived no changes are allowed
	 */
	public function isFormArchived(Form $form): bool {
		return $form->getState() === Constants::FORM_STATE_ARCHIVED;
	}

	/**
	 * Check if the form was closed or archived or has expired, or takes files that it cannot store.
	 *
	 * @param Form $form The form to check
	 * @param int|null $now Current timestamp; defaults to the current time
	 * @return bool Whether the form has expired, is closed, is archived, or cannot store the files it takes
	 */
	public function hasFormExpired(Form $form, ?int $now = null): bool {
		return $this->findExpiredFormIds([$form], $now) !== [];
	}

	/**
	 * Find the forms that were closed or archived or have expired, or take files that they cannot store.
	 *
	 * @param array<array-key, Form> $forms The forms to check
	 * @param int|null $now Current timestamp; defaults to the current time
	 * @return list<int> The ids of these forms
	 */
	public function findExpiredFormIds(array $forms, ?int $now = null): array {
		$expiredFormIds = [];
		$teamIds = [];
		foreach ($forms as $form) {
			if ($this->isFormClosed($form, $now)) {
				$expiredFormIds[] = $form->getId();
			} elseif ($form->getTeamId() !== null) {
				$teamIds[$form->getId()] = $form->getTeamId();
			}
		}
		if ($teamIds === []) {
			return $expiredFormIds;
		}
		foreach ($this->questionMapper->findFormIdsWithType(array_keys($teamIds), Constants::ANSWER_TYPE_FILE) as $formId) {
			if ($this->circlesService->getTeamFolder($teamIds[$formId]) === null) {
				$expiredFormIds[] = $formId;
			}
		}
		return $expiredFormIds;
	}

	/**
	 * Whether a form is not active or its expiration date is over
	 */
	private function isFormClosed(Form $form, ?int $now = null): bool {
		$expires = (int)$form->getExpires();
		return $form->getState() !== Constants::FORM_STATE_ACTIVE
			|| ($expires !== 0 && $expires < ($now ?? time()));
	}

	/**
	 * Check that the opening and expiration date are valid timestamps
	 * and the form opens before it expires, `0` means not set.
	 */
	public static function areFormDatesValid(int $opens, int $expires): bool {
		if ($opens < 0 || $expires < 0) {
			return false;
		}
		return $opens === 0 || $expires === 0 || $opens < $expires;
	}

	/**
	 * Check if the opening date of the form has been reached.
	 *
	 * @param Form $form The form to check
	 * @param int|null $now Current timestamp; defaults to the current time
	 * @return bool Whether the opening date has been reached
	 */
	public function hasFormOpened(Form $form, ?int $now = null): bool {
		return $form->getOpens() <= ($now ?? time());
	}

	/**
	 * Check if the form has reached its configured submission limit.
	 *
	 * @param Form $form The form to check
	 * @param int $count Number of submissions received
	 * @return bool Whether the configured limit has been reached
	 */
	public function hasReachedMaxSubmissions(Form $form, int $count): bool {
		$max = $form->getMaxSubmissions();
		return $max !== null && $max > 0 && $count >= $max;
	}

	/**
	 * Get DisplayNames to Shares
	 *
	 * @param array $share
	 * @return string
	 */
	public function getShareDisplayName(array $share): string {
		$displayName = '';

		switch ($share['shareType']) {
			case IShare::TYPE_USER:
				$user = $this->userManager->get($share['shareWith']);
				if ($user instanceof IUser) {
					$displayName = $user->getDisplayName();
				}
				break;
			case IShare::TYPE_GROUP:
				$group = $this->groupManager->get($share['shareWith']);
				if ($group instanceof IGroup) {
					$displayName = $group->getDisplayName();
				}
				break;
			case IShare::TYPE_CIRCLE:
				$circle = $this->circlesService->getCircle($share['shareWith']);
				if (!is_null($circle)) {
					$displayName = $circle->getDisplayName();
				}
				break;
			default:
				// Preset Empty.
		}

		return $displayName;
	}

	/**
	 * Creates activities for sharing to users.
	 * @param Form $form Related Form
	 * @param Share $share The new Share
	 */
	public function notifyNewShares(Form $form, Share $share): void {
		try {
			switch ($share->getShareType()) {
				case IShare::TYPE_USER:
					$this->activityManager->publishNewShare($form, $share->getShareWith());
					break;
				case IShare::TYPE_GROUP:
					$this->activityManager->publishNewGroupShare($form, $share->getShareWith());
					break;
				case IShare::TYPE_CIRCLE:
					$this->activityManager->publishNewCircleShare($form, $share->getShareWith());
					break;
				default:
					// Do nothing.
			}
		} catch (\Exception $e) {
			// Handle exceptions silently, as this is not critical.
			// We don't want to break the share creation process just because of an activity error.
			$this->logger->error(
				'Error while publishing new share activity',
				[$e]
			);

		}

	}

	/**
	 * Creates activities for new submissions on a form
	 *
	 * @param Form $form Related Form
	 * @param Submission $submission the current submission
	 * @param array{answers: list<FormsAnswer>, answersByKey: array<string, list<mixed>>|\stdClass} $keyedAnswers the answers of the submission, for the webhook payload
	 */
	public function notifyNewSubmission(Form $form, Submission $submission, array $keyedAnswers = ['answers' => [], 'answersByKey' => []]): void {
		try {
			$this->activityManager->publishNewSubmission($form, $submission->getUserId());
		} catch (\Exception $e) {
			// Handle exceptions silently, as this is not critical.
			// We don't want to break the submission process just because of an activity error.
			$this->logger->error(
				'Error while publishing new submission activity',
				[$e]
			);
		}

		$shares = $this->getShares($form->getId());
		$sharedUserIds = [];
		foreach ($shares as $share) {
			if (!in_array(Constants::PERMISSION_RESULTS, $share['permissions'])) {
				continue;
			}
			try {
				switch ($share['shareType']) {
					case IShare::TYPE_USER:
						$sharedUserIds[] = $share['shareWith'];
						break;
					case IShare::TYPE_GROUP:
						$group = $this->groupManager->get($share['shareWith']);
						if ($group !== null) {
							foreach ($group->getUsers() as $user) {
								$sharedUserIds[] = $user->getUID();
							}
						}
						break;
					case IShare::TYPE_CIRCLE:
						$users = $this->circlesService->getCircleUsers($share['shareWith']);
						foreach ($users as $userId) {
							$sharedUserIds[] = $userId;
						}
						break;
					default:
						// ignore other share types
				}
			} catch (\Exception $e) {
				// Handle exceptions silently, as this is not critical.
				// We don't want to break the submission process just because of an activity error.
				$this->logger->error(
					'Error while resolving users',
					[$e]
				);
			}
		}

		// Deduplicate and exclude form owner to avoid duplicates
		$sharedUserIds = array_unique(array_filter($sharedUserIds, fn (string $userId) => $userId !== $form->getOwnerId()));

		foreach ($sharedUserIds as $userId) {
			try {
				$this->activityManager->publishNewSharedSubmission($form, $userId, $submission->getUserId());
			} catch (\Exception $e) {
				// Handle exceptions silently, as this is not critical.
				// We don't want to break the submission process just because of an activity error.
				$this->logger->error(
					'Error while publishing new shared submission activity',
					[$e]
				);
			}
		}

		try {
			$this->eventDispatcher->dispatchTyped($this->getSubmittedEvent($form, $submission, $keyedAnswers));
		} catch (\Exception $e) {
			$this->logger->error('Error while dispatching the event of a new submission', [$e]);
		}

		$this->confirmationEmailService->send($form, $submission);
	}

	/**
	 * The event of a new submission; texts of answers are cut, halving their length down to
	 * WEBHOOK_TEXT_MIN_LENGTH, until the webhook payload fits WEBHOOK_PAYLOAD_MAX_LENGTH, which is logged as an error
	 *
	 * @param array{answers: list<FormsAnswer>, answersByKey: array<string, list<mixed>>|\stdClass} $keyedAnswers the answers of the submission
	 */
	private function getSubmittedEvent(Form $form, Submission $submission, array $keyedAnswers): FormSubmittedEvent {
		$event = new FormSubmittedEvent($form, $submission, $keyedAnswers);
		$maxLength = self::WEBHOOK_TEXT_MAX_LENGTH;
		$cutTo = null;
		while (strlen((string)json_encode($event->getWebhookSerializable())) > self::WEBHOOK_PAYLOAD_MAX_LENGTH
			&& $maxLength >= self::WEBHOOK_TEXT_MIN_LENGTH) {
			$event = new FormSubmittedEvent($form, $submission, self::cutTexts($keyedAnswers, $maxLength));
			$cutTo = $maxLength;
			$maxLength = intdiv($maxLength, 2);
		}
		if ($cutTo !== null) {
			$this->logger->error('Texts of answers were cut to {length} characters to fit the webhook payload of submission {submissionId} of form {formId}', [
				'length' => $cutTo,
				'submissionId' => $submission->getId(),
				'formId' => $form->getId(),
			]);
		}
		return $event;
	}

	/**
	 * The answers with every text longer than the given length cut to that length, ending with "…"
	 *
	 * @param array{answers: list<FormsAnswer>, answersByKey: array<string, list<mixed>>|\stdClass} $keyedAnswers the answers of the submission
	 * @return array{answers: list<FormsAnswer>, answersByKey: array<string, list<mixed>>|\stdClass}
	 */
	private static function cutTexts(array $keyedAnswers, int $maxLength): array {
		foreach ($keyedAnswers['answers'] as $index => $answer) {
			$keyedAnswers['answers'][$index]['text'] = self::cutText($answer['text'], $maxLength);
		}
		if (is_array($keyedAnswers['answersByKey'])) {
			foreach ($keyedAnswers['answersByKey'] as $key => $values) {
				$keyedAnswers['answersByKey'][$key] = array_map(static fn (mixed $value): mixed => self::cutValue($value, $maxLength), $values);
			}
		}
		return $keyedAnswers;
	}

	/**
	 * The value with every text longer than the given length cut to that length, ending with "…"
	 */
	private static function cutValue(mixed $value, int $maxLength): mixed {
		if (is_string($value)) {
			return self::cutText($value, $maxLength);
		}
		if (is_array($value)) {
			return array_map(static fn (mixed $item): mixed => self::cutValue($item, $maxLength), $value);
		}
		return $value;
	}

	/**
	 * The text cut to the given length, ending with "…", if it is longer
	 */
	private static function cutText(string $text, int $maxLength): string {
		return mb_strlen($text) > $maxLength ? mb_substr($text, 0, $maxLength - 1) . '…' : $text;
	}

	/**
	 * Return shares of a form shared with given user
	 *
	 * @param int $formId The form to query shares for
	 * @param string $userId The user to check if shared with
	 * @param ?list<Share> $shareEntities all shares of the form if already loaded, null to load them; shares of other forms are ignored
	 * @return Share[]
	 */
	private function getSharesWithUser(int $formId, string $userId, ?array $shareEntities = null): array {
		return array_filter(
			$shareEntities ?? $this->shareMapper->findByForm($formId),
			fn (Share $share) => $share->getFormId() === $formId && $this->isShareWithUser($share, $userId) === true,
		);
	}

	/**
	 * Check if a share gives a user access
	 *
	 * @param Share $share
	 * @param string $userId
	 * @return ?bool null if the share is with a team whose membership could not be determined
	 */
	private function isShareWithUser(Share $share, string $userId): ?bool {
		$shareWith = $share->getShareWith();
		return match ($share->getShareType()) {
			IShare::TYPE_USER => $shareWith === $userId,
			IShare::TYPE_GROUP => $this->groupManager->isInGroup($userId, $shareWith),
			IShare::TYPE_CIRCLE => $this->circlesService->checkUserInCircle($shareWith, $userId),
			default => false,
		};
	}

	/**
	 * The extra settings a question type allows, with the allowed types of their values
	 *
	 * @param string $questionType the question type
	 * @return array<string, list<string>> the allowed value types by extra setting
	 */
	public static function getAllowedExtraSettings(string $questionType): array {
		if (!in_array($questionType, Constants::ANSWER_TYPES, true)) {
			return [];
		}
		return Constants::EXTRA_SETTINGS_ALL_TYPES + match ($questionType) {
			Constants::ANSWER_TYPE_DROPDOWN => Constants::EXTRA_SETTINGS_DROPDOWN,
			Constants::ANSWER_TYPE_MULTIPLE => Constants::EXTRA_SETTINGS_MULTIPLE,
			Constants::ANSWER_TYPE_MULTIPLEUNIQUE => Constants::EXTRA_SETTINGS_MULTIPLEUNIQUE,
			Constants::ANSWER_TYPE_SHORT => Constants::EXTRA_SETTINGS_SHORT,
			Constants::ANSWER_TYPE_LONG => Constants::EXTRA_SETTINGS_LONG,
			Constants::ANSWER_TYPE_FILE => Constants::EXTRA_SETTINGS_FILE,
			Constants::ANSWER_TYPE_DATE => Constants::EXTRA_SETTINGS_DATE,
			Constants::ANSWER_TYPE_DATEPOLL => Constants::EXTRA_SETTINGS_DATEPOLL,
			Constants::ANSWER_TYPE_GRID => Constants::EXTRA_SETTINGS_GRID,
			Constants::ANSWER_TYPE_CONTENT => Constants::EXTRA_SETTINGS_CONTENT,
			Constants::ANSWER_TYPE_RANKING => Constants::EXTRA_SETTINGS_RANKING,
			Constants::ANSWER_TYPE_COLOR => Constants::EXTRA_SETTINGS_COLOR,
			Constants::ANSWER_TYPE_TIME => Constants::EXTRA_SETTINGS_TIME,
			Constants::ANSWER_TYPE_LINEARSCALE => Constants::EXTRA_SETTINGS_LINEARSCALE,
			Constants::ANSWER_TYPE_SECTION => Constants::EXTRA_SETTINGS_SECTION,
			default => [],
		};
	}

	/**
	 * Oldest slot first. The same time or day is ordered by option id.
	 * Timestamps are compared as numbers, days (`YYYY-MM-DD`) as text.
	 */
	public function compareDatePollSlots(string $leftText, int $leftId, string $rightText, int $rightId): int {
		$byTime = ctype_digit($leftText) && ctype_digit($rightText)
			? (int)$leftText <=> (int)$rightText
			: strcmp($leftText, $rightText);
		return $byTime !== 0 ? $byTime : $leftId <=> $rightId;
	}

	/**
	 * A datepoll slot is a Unix timestamp in seconds, or a day `YYYY-MM-DD` in a poll of whole days.
	 * The timezone is not stored. Each viewer converts the timestamp for their own computer. A day is the same everywhere.
	 *
	 * @param string $text the stored slot
	 * @param bool $allDay whether the poll asks for whole days
	 */
	public function isDatePollSlot(string $text, bool $allDay = false): bool {
		if ($allDay) {
			if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $text, $matches) !== 1) {
				return false;
			}
			$year = (int)$matches[1];
			return $year >= 1970 && checkdate((int)$matches[2], (int)$matches[3], $year);
		}

		if (preg_match('/^(?:0|[1-9]\d{0,11})$/D', $text) !== 1) {
			return false;
		}

		$year = (int)(new \DateTimeImmutable('@' . $text))->format('Y');

		return $year >= 1970 && $year <= 9999;
	}

	/**
	 * Show a stored slot in the given timezone. The timezone belongs to the person looking at the slot.
	 * A day is returned as it is stored.
	 */
	public function formatDatePollSlot(string $text, string $timeZone): string {
		if (!$this->isDatePollSlot($text)) {
			return $text;
		}

		try {
			$zone = new \DateTimeZone($timeZone !== '' ? $timeZone : 'UTC');
		} catch (\Exception) {
			$zone = new \DateTimeZone('UTC');
		}

		return (new \DateTimeImmutable('@' . $text))
			->setTimezone($zone)
			->format('Y-m-d H:i') . ' ' . $zone->getName();
	}

	/*
	 * Validates the extraSettings
	 *
	 * @param array $extraSettings input extra settings
	 * @param string $questionType the question type
	 * @return bool if the settings are valid
	 */
	public function areExtraSettingsValid(array $extraSettings, string $questionType): bool {
		if (count($extraSettings) === 0) {
			return true;
		}

		// Ensure only allowed keys are set
		$allowed = self::getAllowedExtraSettings($questionType);
		// Number of keys in extraSettings but not in allowed (but not the other way round)
		$diff = array_diff(array_keys($extraSettings), array_keys($allowed));
		if (count($diff) > 0) {
			return false;
		}

		// Check type of extra settings
		foreach ($extraSettings as $key => $value) {
			if (!in_array(gettype($value), $allowed[$key])) {
				// Not allowed type
				return false;
			}
		}

		if (isset($extraSettings['media']) && !self::isMediaValid($extraSettings['media'])) {
			return false;
		}

		if (array_key_exists('next', $extraSettings) && !JumpHelper::isJumpTarget($extraSettings['next'])) {
			return false;
		}
		if (array_key_exists('goTo', $extraSettings) && !JumpHelper::isGoToValid($extraSettings['goTo'], $questionType)) {
			return false;
		}
		if (!$this->areRestrictionsValid($extraSettings)) {
			return false;
		}

		// Length limits of choice questions only apply to their "Other" answer
		if (in_array($questionType, [Constants::ANSWER_TYPE_MULTIPLE, Constants::ANSWER_TYPE_MULTIPLEUNIQUE], true)
			&& ($extraSettings['allowOtherAnswer'] ?? false) !== true
			&& (array_key_exists('lengthMin', $extraSettings) || array_key_exists('lengthMax', $extraSettings))) {
			return false;
		}

		// Validate extraSettings for specific question types
		if ($questionType === Constants::ANSWER_TYPE_DATE) {
			$format = Constants::ANSWER_PHPDATETIME_FORMAT['date'];
			$dateMinDate = null;
			$dateMaxDate = null;

			// Validate dateMin format
			if (isset($extraSettings['dateMin'])) {
				if (is_numeric($extraSettings['dateMin'])) {
					$dateMinDate = \DateTime::createFromFormat('!Y-m-d', (new \DateTime('@' . (int)$extraSettings['dateMin']))
						->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'));
				} else {
					$dateMinString = $extraSettings['dateMin'];
					$dateMinDate = \DateTime::createFromFormat('!' . $format, $dateMinString);
					if (!$dateMinDate || $dateMinDate->format($format) !== $dateMinString) {
						return false;
					}
				}
			}

			// Validate dateMax format
			if (isset($extraSettings['dateMax'])) {
				if (is_numeric($extraSettings['dateMax'])) {
					$dateMaxDate = \DateTime::createFromFormat('!Y-m-d', (new \DateTime('@' . (int)$extraSettings['dateMax']))
						->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'));
				} else {
					$dateMaxString = $extraSettings['dateMax'];
					$dateMaxDate = \DateTime::createFromFormat('!' . $format, $dateMaxString);
					if (!$dateMaxDate || $dateMaxDate->format($format) !== $dateMaxString) {
						return false;
					}
				}
			}

			// Ensure dateMin and dateMax don't overlap
			if ($dateMinDate !== null && $dateMaxDate !== null && $dateMinDate > $dateMaxDate) {
				return false;
			}
		} elseif ($questionType === Constants::ANSWER_TYPE_TIME) {
			$format = Constants::ANSWER_PHPDATETIME_FORMAT['time'];

			// Validate timeMin format
			if (isset($extraSettings['timeMin'])) {
				$timeMinString = $extraSettings['timeMin'];
				$timeMinDate = \DateTime::createFromFormat($format, $timeMinString);
				if (!$timeMinDate || $timeMinDate->format($format) !== $timeMinString) {
					return false;
				}
			}

			// Validate timeMax format
			if (isset($extraSettings['timeMax'])) {
				$timeMaxString = $extraSettings['timeMax'];
				$timeMaxDate = \DateTime::createFromFormat($format, $timeMaxString);
				if (!$timeMaxDate || $timeMaxDate->format($format) !== $timeMaxString) {
					return false;
				}
			}

			// Ensure timeMin and timeMax don't overlap
			if (isset($extraSettings['timeMin']) && isset($extraSettings['timeMax'])
				&& $timeMinDate > $timeMaxDate) {
				return false;
			}
		} elseif ($questionType === Constants::ANSWER_TYPE_MULTIPLE) {
			// Ensure limits are sane
			if (isset($extraSettings['optionsLimitMax']) && isset($extraSettings['optionsLimitMin'])
				&& $extraSettings['optionsLimitMax'] < $extraSettings['optionsLimitMin']) {
				return false;
			}

			// Special handling of short input for validation
		} elseif ($questionType === Constants::ANSWER_TYPE_SHORT && isset($extraSettings['validationType'])) {
			// Ensure input validation type is known
			if (!in_array($extraSettings['validationType'], Constants::SHORT_INPUT_TYPES)) {
				return false;
			}

			// For custom validation we need to sanitize the regex
			if ($extraSettings['validationType'] === 'regex') {
				// regex is required for "custom" input validation type
				if (!isset($extraSettings['validationRegex'])) {
					return false;
				}

				// regex option must be a string
				if (!is_string($extraSettings['validationRegex'])) {
					return false;
				}

				// empty regex matches every thing, this happens also when a new question is created
				if (strlen($extraSettings['validationRegex']) === 0) {
					return true;
				}

				// general pattern of a valid regex
				$VALID_REGEX = '/^\/(.+)\/([smi]{0,3})$/';
				// pattern to look for unescaped slashes
				$REGEX_UNESCAPED_SLASHES = '/(?<=(^|[^\\\\]))(\\\\\\\\)*\\//';

				$matches = [];
				// only pattern with delimiters and supported modifiers (by PHP *and* JS)
				if (@preg_match($VALID_REGEX, $extraSettings['validationRegex'], $matches) !== 1) {
					return false;
				}

				// We use slashes as delimters, so unescaped slashes within the pattern are **not** allowed
				if (@preg_match($REGEX_UNESCAPED_SLASHES, $matches[1]) === 1) {
					return false;
				}

				// Try to compile the given pattern, `preg_match` will return false if the pattern is invalid
				if (@preg_match($extraSettings['validationRegex'], 'some string') === false) {
					return false;
				}
			}

			// Special handling of linear scale validation
		} elseif ($questionType === Constants::ANSWER_TYPE_LINEARSCALE) {
			// Ensure limits are sane
			if (isset($extraSettings['optionsLowest']) && ($extraSettings['optionsLowest'] < 0 || $extraSettings['optionsLowest'] > 1)
				|| isset($extraSettings['optionsHighest']) && ($extraSettings['optionsHighest'] < 2 || $extraSettings['optionsHighest'] > 10)) {
				return false;
			}

			$subtype = $extraSettings['questionType'] ?? null;
			if ($subtype !== null && !in_array($subtype, Constants::EXTRA_SETTINGS_LINEARSCALE_QUESTION_TYPE, true)) {
				return false;
			}

			if ($subtype === Constants::ANSWER_LINEARSCALE_TYPE_RATING && ($extraSettings['optionsLowest'] ?? 1) !== 1) {
				return false;
			}

			if ($subtype === Constants::ANSWER_LINEARSCALE_TYPE_PROMOTER
				&& (($extraSettings['optionsLowest'] ?? null) !== Constants::LINEARSCALE_PROMOTER_RANGE['optionsLowest']
				|| ($extraSettings['optionsHighest'] ?? null) !== Constants::LINEARSCALE_PROMOTER_RANGE['optionsHighest'])) {
				return false;
			}

			if (isset($extraSettings['ratingIcon'])
				&& ($subtype !== Constants::ANSWER_LINEARSCALE_TYPE_RATING || !in_array($extraSettings['ratingIcon'], Constants::RATING_ICONS, true))) {
				return false;
			}

			if ($subtype === Constants::ANSWER_LINEARSCALE_TYPE_RATING
				&& (isset($extraSettings['optionsLabelLowest']) || isset($extraSettings['optionsLabelHighest']))) {
				return false;
			}
		} elseif ($questionType === Constants::ANSWER_TYPE_GRID) {
			if (isset($extraSettings['questionType'])
				&& !in_array($extraSettings['questionType'], Constants::EXTRA_SETTINGS_GRID_QUESTION_TYPE, true)) {
				return false;
			}
		} elseif ($questionType === Constants::ANSWER_TYPE_FILE) {
			foreach (['allowedFileTypes', 'allowedFileExtensions'] as $listKey) {
				$list = $extraSettings[$listKey] ?? [];
				if (!array_is_list($list) || array_filter($list, is_string(...)) !== $list) {
					return false;
				}
			}
		} elseif ($questionType === Constants::ANSWER_TYPE_DATEPOLL) {
			// Empty means unlimited. a set limit is at least one yes vote.
			foreach (['yesLimitPerPerson', 'yesLimitPerSlot'] as $limitKey) {
				if (isset($extraSettings[$limitKey]) && $extraSettings[$limitKey] < 1) {
					return false;
				}
			}
			if (isset($extraSettings['timeZone']) && !self::isDatePollTimeZone($extraSettings['timeZone'])) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A date poll timezone is a name this PHP can use.
	 * An old name such as Asia/Calcutta counts only when this system's timezone data still includes it.
	 * A raw offset such as +02:00 is not a timezone name.
	 */
	public static function isDatePollTimeZone(mixed $timeZone): bool {
		if (!is_string($timeZone) || $timeZone === '') {
			return false;
		}

		try {
			$name = (new \DateTimeZone($timeZone))->getName();
		} catch (\Exception) {
			return false;
		}

		return preg_match('/^[+-]\d{2}:\d{2}$/', $name) !== 1;
	}

	/**
	 * Whether the media of a question or option has only known keys, values of the allowed types and a known media type
	 *
	 * @param array<array-key, mixed> $media the extra setting `media` of a question, or the `media` of an option
	 */
	public static function isMediaValid(array $media): bool {
		foreach ($media as $key => $value) {
			if (!isset(Constants::EXTRA_SETTINGS_MEDIA[$key]) || !in_array(gettype($value), Constants::EXTRA_SETTINGS_MEDIA[$key], true)) {
				return false;
			}
		}
		if (isset($media['url']) && !in_array(parse_url($media['url'], PHP_URL_SCHEME), ['http', 'https'], true)) {
			return false;
		}
		return !isset($media['type']) || in_array($media['type'], Constants::MEDIA_TYPES, true);
	}

	/**
	 * Whether the jump targets are questions of the form, deleted ones included
	 *
	 * @param array $extraSettings the extra settings of the question, with a valid structure
	 * @param list<Question> $formQuestions the questions of the form, deleted ones included
	 */
	public function areJumpsOfForm(array $extraSettings, array $formQuestions): bool {
		$goTo = is_array($extraSettings['goTo'] ?? null) ? $extraSettings['goTo'] : [];
		$correlationIds = array_map(static fn (Question $question): ?string => $question->getCorrelationId(), $formQuestions);
		foreach ([$extraSettings['next'] ?? null, ...array_column($goTo, 'target')] as $target) {
			if ($target !== null && $target !== Constants::JUMP_TARGET_SUBMIT && !in_array($target, $correlationIds, true)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Remove the jumps for options that are not options of the question
	 *
	 * @param Question $question the question, with extra settings of a valid structure
	 * @return bool whether jumps were removed, with the new extra settings set
	 */
	public function removeJumpsOfMissingOptions(Question $question): bool {
		$extraSettings = $question->getExtraSettings();
		$goTo = is_array($extraSettings['goTo'] ?? null) ? $extraSettings['goTo'] : [];
		if (array_column($goTo, 'option') === []) {
			return false;
		}

		$optionCorrelationIds = array_map(static fn (Option $option): ?string => $option->getCorrelationId(), $this->optionMapper->findByQuestion($question->getId()));
		$kept = array_values(array_filter($goTo, static fn (array $jump): bool => !isset($jump['option']) || in_array($jump['option'], $optionCorrelationIds, true)));
		if (count($kept) === count($goTo)) {
			return false;
		}

		$extraSettings['goTo'] = $kept;
		$question->setExtraSettings($extraSettings);
		return true;
	}

	/**
	 * Whether the length and number limits of a text answer are consistent
	 *
	 * A length limit is allowed on plain text answers and on the "Other" answer
	 * of choice questions, a number range only on answers validated as number,
	 * like whole numbers only. Excluding the
	 * range of one bound only accepts numbers below the minimum or above the
	 * maximum. Lengths are counted in characters from 1
	 * up to the stored answer length, and a minimum must not exceed its maximum.
	 * A required text must fit the maximum length and must not contain the
	 * excluded text.
	 * A range for whole numbers only must contain a whole number.
	 *
	 * @param array $extraSettings the extra settings of the question
	 * @return bool true if the limits are valid or not set
	 */
	private function areRestrictionsValid(array $extraSettings): bool {
		$validationType = $extraSettings['validationType'] ?? null;
		$lengthMin = $extraSettings['lengthMin'] ?? null;
		$lengthMax = $extraSettings['lengthMax'] ?? null;
		$numberMin = $extraSettings['numberMin'] ?? null;
		$numberMax = $extraSettings['numberMax'] ?? null;
		$numberExclude = $extraSettings['numberExclude'] ?? null;
		$numberInteger = $extraSettings['numberInteger'] ?? null;

		foreach (['textContains', 'textNotContains'] as $key) {
			$text = $extraSettings[$key] ?? null;
			if ($text !== null && ($validationType !== null || $text === '' || mb_strlen($text) > Constants::MAX_STRING_LENGTHS['answerText'])) {
				return false;
			}
		}

		if ($numberExclude !== null && ($numberExclude !== true || ($numberMin === null && $numberMax === null))) {
			return false;
		}

		if ($numberInteger !== null && ($numberInteger !== true || $validationType !== 'number')) {
			return false;
		}

		if ($lengthMin !== null || $lengthMax !== null) {
			if ($validationType !== null) {
				return false;
			}
			foreach ([$lengthMin, $lengthMax] as $length) {
				if ($length !== null && ($length < 1 || $length > Constants::MAX_STRING_LENGTHS['answerText'])) {
					return false;
				}
			}
			if ($lengthMin !== null && $lengthMax !== null && $lengthMin > $lengthMax) {
				return false;
			}
		}

		$textContains = $extraSettings['textContains'] ?? null;
		$textNotContains = $extraSettings['textNotContains'] ?? null;
		if (is_string($textContains) && is_string($textNotContains) && mb_stripos($textContains, $textNotContains) !== false) {
			return false;
		}
		if (is_string($textContains) && $lengthMax !== null && mb_strlen($textContains) > $lengthMax) {
			return false;
		}

		if ($numberMin !== null || $numberMax !== null) {
			if ($validationType !== 'number') {
				return false;
			}
			foreach ([$numberMin, $numberMax] as $number) {
				if ($number !== null && !is_finite((float)$number)) {
					return false;
				}
			}
			if ($numberMin !== null && $numberMax !== null && $numberMin > $numberMax) {
				return false;
			}
			if ($numberInteger === true && $numberExclude === null && $numberMin !== null && $numberMax !== null && ceil((float)$numberMin) > $numberMax) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The number of questions before the first section, 0 for a form without sections
	 *
	 * @param list<string> $types the question types of the form in their order
	 * @return int the number of questions outside any section
	 */
	public static function countQuestionsOutsideSections(array $types): int {
		$first = array_search(Constants::ANSWER_TYPE_SECTION, $types, true);
		return $first === false ? 0 : $first;
	}

	/**
	 * Get list of forms
	 *
	 * @param ISearchQuery $query the query to search the forms
	 * @return Form[] list of forms that match the query
	 */
	public function search(ISearchQuery $query): array {
		$formsList = [];
		$groups = $this->groupManager->getUserGroupIds($this->currentUser);
		$teams = $this->circlesService->getUserTeamIds($this->currentUser->getUID());

		try {
			$ownedForms = $this->getOwnedForms($this->currentUser, $query->getTerm());
			$sharedForms = $this->formMapper->findSharedForms(
				$this->currentUser->getUID(),
				$groups,
				$teams,
				true,
				$query->getTerm()
			);
			$formsList = array_merge($ownedForms, array_filter($sharedForms, fn (Form $form): bool => !$this->isFormOwner($form)));
		} catch (DoesNotExistException) {
			// silent catch
		}
		return $formsList;
	}

	/**
	 * Get the path of the linked results file in the home of the form owner, or for a team form of the user its team folder was found for
	 *
	 * @throws NotFoundException if the file or the storage of the form does not exist
	 */
	public function getFilePath(Form $form): ?string {
		$fileId = $form->getFileId();

		if ($fileId === null) {
			return null;
		}

		$node = $this->filePathHelper->getStorageFolder($form)->getFirstNodeById($fileId)
			?? throw new NotFoundException('File not found');

		$userId = $form->getTeamId() === null ? $form->getOwnerId() : explode('/', $node->getPath())[1];
		return $this->rootFolder->getUserFolder($userId)->getRelativePath($node->getPath());
	}

	/**
	 * Unlink the form's results file if it is stored by a user other than the form owner
	 * who is covered by the given share and holds the results permission through no share of the form.
	 * The file of a team form is always in the folder of its team and stays linked, as does a file that is being moved.
	 *
	 * @param Form $form the form, modified in place; the caller persists it
	 * @param Share $share the share that was removed or whose permissions were reduced
	 */
	public function unlinkFileOfRevokedShare(Form $form, Share $share): void {
		$fileId = $form->getFileId();
		if ($fileId === null || $form->getTeamId() !== null || $form->isMovingFiles()) {
			return;
		}

		$mount = current($this->userMountCache->getMountsForFileId($fileId));
		$fileOwnerId = $mount === false
			? null
			: $this->rootFolder->getUserFolder($mount->getUser()->getUID())->getFirstNodeById($fileId)?->getOwner()?->getUID();
		if ($fileOwnerId === null
			|| $fileOwnerId === $form->getOwnerId()
			|| $this->getSharesWithUser($form->getId(), $fileOwnerId, [$share]) === []) {
			return;
		}

		foreach ($this->getSharesWithUser($form->getId(), $fileOwnerId) as $remainingShare) {
			if (in_array(Constants::PERMISSION_RESULTS, $remainingShare->getPermissions(), true)) {
				return;
			}
		}

		$form->setFileId(null);
		$form->setFileFormat(null);
	}

	public function getFileName(Form $form, string $fileFormat): string {
		if (!isset(Constants::SUPPORTED_EXPORT_FORMATS[$fileFormat])) {
			throw new \InvalidArgumentException('Invalid file format');
		}

		// TRANSLATORS Appendix for CSV-Export: 'Form Title (responses).csv'
		$fileName = $form->getTitle() . ' (' . $this->l10n->t('responses') . ').' . $fileFormat;

		return $this->filePathHelper->normalizeDownloadName($fileName);
	}

	public function getFormUploadedFilesFolderPath(Form $form): string {
		return $this->filePathHelper->getFormUploadedFilesFolderPath($form);
	}

	/**
	 * Keep Forms upload folder name in sync with the form title.
	 */
	public function syncFormUploadFolderName(Form $form): void {
		try {
			$this->filePathHelper->syncFormUploadFolderName($form);
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to sync form upload folder name', ['exception' => $e]);
		}
	}

	public function getUploadedFilePath(Form $form, int $submissionId, int $questionId, ?string $questionName, string $questionText): string {
		return $this->filePathHelper->getUploadedFilePath($form, $submissionId, $questionId, $questionName, $questionText);
	}

	public function getTemporaryUploadedFilePath(Form $form, Question $question): string {
		return implode('/', [
			Constants::UNSUBMITTED_FILES_FOLDER,
			microtime(true),
			$this->filePathHelper->normalizeFileName($form->getId() . ' - ' . $form->getTitle()),
			$this->filePathHelper->normalizeFileName($question->getId() . ' - ' . ($question->getName() ?: $question->getText()))
		]);
	}

}
