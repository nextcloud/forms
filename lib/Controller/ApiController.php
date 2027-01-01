<?php

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Controller;

use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
use OCA\Forms\BackgroundJob\DeleteQuestionFoldersJob;
use OCA\Forms\BackgroundJob\SyncSubmissionsWithLinkedFileJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\Answer;
use OCA\Forms\Db\AnswerMapper;
use OCA\Forms\Db\FavoriteMapper;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Option;
use OCA\Forms\Db\OptionMapper;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Db\Share;
use OCA\Forms\Db\Submission;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Db\UploadedFile;
use OCA\Forms\Db\UploadedFileMapper;
use OCA\Forms\Exception\InvalidFormFileException;
use OCA\Forms\Exception\NoSuchFormException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Helper\JumpHelper;
use OCA\Forms\Helper\TechnicalNameHelper;
use OCA\Forms\ResponseDefinitions;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\ConfirmationEmailService;
use OCA\Forms\Service\FormColorService;
use OCA\Forms\Service\FormFileService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\MediaService;
use OCA\Forms\Service\SubmissionService;
use OCA\Forms\Service\TeamFormsService;
use OCA\Forms\Service\TemplateService;
use OCA\Forms\Service\UploadedFilesShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\IMapperException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\CORS;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\BackgroundJob\IJobList;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type FormsForm from ResponseDefinitions
 * @psalm-import-type FormsImportedForm from ResponseDefinitions
 * @psalm-import-type FormsMedia from ResponseDefinitions
 * @psalm-import-type FormsOption from ResponseDefinitions
 * @psalm-import-type FormsOrder from ResponseDefinitions
 * @psalm-import-type FormsPartialForm from ResponseDefinitions
 * @psalm-import-type FormsQuestion from ResponseDefinitions
 * @psalm-import-type FormsQuestionOrder from ResponseDefinitions
 * @psalm-import-type FormsQuestionType from ResponseDefinitions
 * @psalm-import-type FormsQuestionSubtype from ResponseDefinitions
 * @psalm-import-type FormsSubmission from ResponseDefinitions
 * @psalm-import-type FormsSubmissions from ResponseDefinitions
 * @psalm-import-type FormsPublicSubmissions from ResponseDefinitions
 * @psalm-import-type FormsSummary from ResponseDefinitions
 * @psalm-import-type FormsTeam from ResponseDefinitions
 * @psalm-import-type FormsTemplate from ResponseDefinitions
 * @psalm-import-type FormsUploadedFile from ResponseDefinitions
 */
class ApiController extends OCSController {
	/** Largest Unix timestamp the submissions' `timestamp` column holds */
	private const TIMESTAMP_MAX = 2147483647;

	private readonly ?IUser $currentUser;

	public function __construct(
		string $appName,
		IRequest $request,
		IUserSession $userSession,
		private readonly AnswerMapper $answerMapper,
		private readonly FormMapper $formMapper,
		private readonly OptionMapper $optionMapper,
		private readonly QuestionMapper $questionMapper,
		private readonly SubmissionMapper $submissionMapper,
		private readonly ConfirmationEmailService $confirmationEmailService,
		private readonly ConfigService $configService,
		private readonly FormsService $formsService,
		private readonly FormColorService $formColorService,
		private readonly MediaService $mediaService,
		private readonly SubmissionService $submissionService,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
		private readonly IUserManager $userManager,
		private readonly IRootFolder $rootFolder,
		private readonly UploadedFileMapper $uploadedFileMapper,
		private readonly IMimeTypeDetector $mimeTypeDetector,
		private readonly IJobList $jobList,
		private readonly ISecureRandom $secureRandom,
		private readonly AuditLogger $auditLogger,
		private readonly FilePathHelper $filePathHelper,
		private readonly FavoriteMapper $favoriteMapper,
		private readonly FormFileService $formFileService,
		private readonly TemplateService $templateService,
		private readonly TeamFormsService $teamFormsService,
		private readonly UploadedFilesShareService $uploadedFilesShareService,
		private readonly CirclesService $circlesService,
	) {
		parent::__construct($appName, $request);
		$this->currentUser = $userSession->getUser();
	}

	// CORS preflight
	/**
	 * Handle CORS options request by calling parent function
	 *
	 * @return void
	 */
	#[\Override]
	#[ApiRoute(verb: 'OPTIONS', url: '/api/v3/{path}', requirements: ['path' => '.+'])]
	public function preflightedCors() {
		parent::preflightedCors();
	}

	// API v3 methods
	// Forms
	/**
	 * Get all forms available to the user (owned/shared)
	 *
	 * @param string $type The type of forms to retrieve. Defaults to `owned`.
	 *                     Possible values:
	 *                     - `owned`: Forms owned by the user, or by a team the user owns or administrates.
	 *                     - `shared`: Forms shared with the user, also those of the other teams the user is a member of.
	 *                     - `trashed`: Forms in the trash that the user can restore, most recently trashed first.
	 * @return DataResponse<Http::STATUS_OK, list<FormsPartialForm>, array{}>
	 * @throws OCSBadRequestException wrong form type supplied
	 *
	 * 200: Array containing the partial owned or shared forms
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[ApiRoute(verb: 'GET', url: '/api/v3/forms')]
	public function getForms(string $type = 'owned'): DataResponse {
		if ($type === 'owned') {
			$forms = $this->formsService->getOwnedForms($this->currentUser);
		} elseif ($type === 'shared') {
			$forms = $this->formsService->getSharedForms($this->currentUser);
		} elseif ($type === 'trashed') {
			$forms = $this->formsService->getTrashedForms();
		} else {
			throw new OCSBadRequestException('wrong form type supplied');
		}

		$result = $this->formsService->getPartialFormArrays($forms);

		return new DataResponse($result, Http::STATUS_OK);
	}

	/**
	 * Get the teams that can own forms of the user
	 *
	 * @return DataResponse<Http::STATUS_OK, list<FormsTeam>, array{}>
	 *
	 * 200: the regular teams the user is a member of, none if teams cannot own forms on this server
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[ApiRoute(verb: 'GET', url: '/api/v3/teams')]
	public function getTeams(): DataResponse {
		return new DataResponse($this->circlesService->getTeamsForForms($this->currentUser->getUID()));
	}

	/**
	 * Create a new form and return the form
	 * Return a copy of the form if the parameter $fromId is set
	 *
	 * @param ?int $fromId (optional) Id of the form that should be cloned
	 * @param ?string $teamId (optional) Id of the team that shall own the form, a copy of a team form belongs to the current user without it
	 * @return DataResponse<Http::STATUS_CREATED, FormsForm, array{}>
	 * @throws OCSForbiddenException The user is not allowed to create forms
	 * @throws OCSForbiddenException Teams cannot own forms on this server, the user is no member of the team, the form to clone is locked, or the team needs a team folder for the form
	 * @throws OCSBadRequestException The team cannot own forms, or media of the form is not in the team folder
	 *
	 * 201: the created form
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'POST', url: '/api/v3/forms')]
	public function newForm(?int $fromId = null, ?string $teamId = null): DataResponse {
		// Check if user is allowed
		if (!$this->configService->canCreateForms()) {
			$this->logger->debug('This user is not allowed to create Forms.');
			throw new OCSForbiddenException($this->l10n->t('This user is not allowed to create Forms.'));
		}

		if ($fromId === null) {
			// Create Form
			$form = new Form();
			$form->setOwnerId($this->currentUser->getUID());
			$form->setHash($this->formsService->generateFormHash());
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
			$this->formColorService->updateColor($form);
			if ($teamId !== null) {
				$this->teamFormsService->assignToTeam($form, $teamId, $this->currentUser->getUID());
			}

			$teamId === null ? $this->formMapper->insert($form) : $this->teamFormsService->insertForm($form);
			$this->logFormCreated($form, 'Form %s was created by "%s"');
		} else {
			$oldForm = $this->formsService->getFormIfAllowed($fromId, Constants::PERMISSION_EDIT);

			// Read old form, (un)set new form specific data, extend title
			$formData = $oldForm->read();
			unset($formData['id']);
			unset($formData['created']);
			unset($formData['lastUpdated']);
			unset($formData['teamId']);
			unset($formData['state']);
			unset($formData['fileId']);
			unset($formData['fileFormat']);
			unset($formData['fileTechnicalKeys']);
			unset($formData['lockedBy']);
			unset($formData['lockedUntil']);
			unset($formData['confirmationEmailQuestionId']);
			$formData['ownerId'] = $this->currentUser->getUID();
			$formData['hash'] = $this->formsService->generateFormHash();
			// TRANSLATORS Appendix to the form Title of a duplicated/copied form.
			$formData['title'] .= ' - ' . $this->l10n->t('Copy');
			$formData['access'] = [
				'permitAllUsers' => false,
				'showToAllUsers' => false,
			];
			$formData['submitMultiple'] = false;
			$formData['allowEditSubmissions'] = false;
			$formData['showExpiration'] = false;
			$formData['expires'] = 0;
			$formData['opens'] = 0;
			$formData['isAnonymous'] = false;

			$form = Form::fromParams($formData);
			if ($teamId !== null) {
				$this->teamFormsService->assignToTeam($form, $teamId, $this->currentUser->getUID(), $oldForm);
			}
			$this->formColorService->updateColor($form);
			$teamId === null ? $this->formMapper->insert($form) : $this->teamFormsService->insertForm($form);

			// Get Questions, set new formId, reinsert
			$questions = $this->questionMapper->findByForm($oldForm->getId());
			$oldConfirmationEmailQuestionId = $oldForm->getConfirmationEmailQuestionId();
			$newQuestions = [];
			$optionCorrelationIds = [];

			foreach ($questions as $oldQuestion) {
				$questionData = $oldQuestion->read();

				unset($questionData['id']);
				$questionData['formId'] = $form->getId();
				$newQuestion = Question::fromParams($questionData);
				$this->questionMapper->insert($newQuestion);
				$newQuestions[] = $newQuestion;
				$questionOptions = [];

				if (isset($oldConfirmationEmailQuestionId) && $oldConfirmationEmailQuestionId === $oldQuestion->getId()) {
					$form->setConfirmationEmailQuestionId($newQuestion->getId());
				}

				// Get Options, set new QuestionId, reinsert
				$options = $this->optionMapper->findByQuestion($oldQuestion->getId());
				foreach ($options as $oldOption) {
					$optionData = $oldOption->read();

					unset($optionData['id']);
					$optionData['questionId'] = $newQuestion->getId();
					$newOption = Option::fromParams($optionData);
					$this->optionMapper->insert($newOption);
					$questionOptions[] = (string)$newOption->getCorrelationId();
				}
				$optionCorrelationIds[] = $questionOptions;
			}

			foreach (JumpHelper::removeInvalidJumpsOfCopies($newQuestions, $optionCorrelationIds) as $newQuestion) {
				$this->questionMapper->update($newQuestion);
			}

			$this->formMapper->update($form);
			$this->logFormCreated($form, 'Form %s was created by "%s" as a copy of form %s', $oldForm->getId());
		}

		return new DataResponse($this->formsService->getForm($form), Http::STATUS_CREATED);
	}

	/**
	 * Read all information to edit a Form (form, questions, options, except submissions/answers)
	 *
	 * A form in the trash is only returned to its owner and users who may edit it, with `deletedAt` set.
	 *
	 * @param int $formId Id of the form
	 * @return DataResponse<Http::STATUS_OK, FormsForm, array{}>
	 * @throws OCSBadRequestException Could not find form
	 * @throws OCSForbiddenException User has no permissions to get this form
	 *
	 * 200: the requested form
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'GET', url: '/api/v3/forms/{formId}')]
	public function getForm(int $formId): DataResponse {
		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_SUBMIT, true);

		return new DataResponse($this->withInvalidReadOnlyAnswers($this->withEditableMedia($this->formsService->getForm($form))));
	}

	/**
	 * Writes the given key-value pairs into Database
	 *
	 * @param int $formId FormId of form to update
	 * @param array<string, mixed> $keyValuePairs Array of key=>value pairs to update.
	 * @param bool $acceptFileLoss Whether a form is also moved out of a team if it loses its files, as the team has no team folder any more
	 * @return DataResponse<Http::STATUS_OK, int|string, array{}>
	 * @throws OCSBadRequestException Invalid state
	 * @throws OCSBadRequestException Invalid opening or expiration date, or opening date not before expiration date
	 * @throws OCSBadRequestException Duplicate key provided
	 * @throws OCSBadRequestException Invalid header image, or its address is not the public share link of an image
	 * @throws OCSBadRequestException Could not find new form owner
	 * @throws OCSBadRequestException The team cannot own forms, or media of the form is not in the team folder
	 * @throws OCSForbiddenException The form belongs to a team, so its owner cannot be changed
	 * @throws OCSForbiddenException Teams cannot own forms on this server, the user is no member of the team, the form is locked, or the team cannot store the files of the form
	 * @throws OCSForbiddenException This form is archived and can not be modified
	 * @throws OCSForbiddenException Empty keyValuePairs provided
	 * @throws OCSForbiddenException Not allowed to update the given keys. OwnerId only allowed if no other key provided.
	 * @throws OCSForbiddenException User is not allowed to modify the form
	 * @throws OCSNotFoundException Form not found
	 *
	 * 200: the id of the updated form
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'PATCH', url: '/api/v3/forms/{formId}')]
	public function updateForm(int $formId, array $keyValuePairs, bool $acceptFileLoss = false): DataResponse {
		$this->logger->debug('Updating form: formId: {formId}, values: {keyValuePairs}', [
			'formId' => $formId,
			'keyValuePairs' => $keyValuePairs
		]);

		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_EDIT);
		$currentUserId = $this->currentUser->getUID();

		if (empty($keyValuePairs)) {
			$this->logger->info('Empty keyValuePairs, will not update.');
			throw new OCSForbiddenException('Empty keyValuePairs, will not update.');
		}

		$keyValuePairs = $this->normalizeKeys($keyValuePairs, Constants::UPDATABLE_FORM_KEYS, Form::class);

		// Only allow the form owner to set/unset the "archived" state
		$this->checkArchivePermission($form, $currentUserId, $keyValuePairs);

		// Handle form locking/unlocking
		if ($this->isLockingRequest($keyValuePairs)) {
			return $this->handleFormLocking($form, $currentUserId);
		}
		if ($this->isUnlockingRequest($keyValuePairs)) {
			return $this->handleFormUnlocking($form, $currentUserId);
		}

		if ($this->isTeamChangeRequest($keyValuePairs)) {
			return $this->handleTeamChange($form, $currentUserId, $keyValuePairs['teamId'], $acceptFileLoss);
		}

		// Lock form temporary
		$this->formsService->obtainFormLock($form);

		// Handle owner transfer
		if ($this->isOwnerTransferRequest($keyValuePairs)) {
			return $this->handleOwnerTransfer($form, $formId, $currentUserId, $keyValuePairs);
		}

		// Don't allow to change the following attributes
		$this->checkForbiddenKeys($keyValuePairs);

		// Don't allow to change fileId
		$this->checkFileIdUpdate($keyValuePairs);

		// Linking a file exports all submissions, so it needs the results permission too
		$this->checkFileLinkPermission($form, $keyValuePairs);

		// Do not allow changing showToAllUsers or permitAllUsers if disabled or not the owner
		$this->checkAccessUpdate($form, $currentUserId, $keyValuePairs);

		if (!empty($keyValuePairs['allowComments']) && !$this->configService->getAllowComments()) {
			$this->logger->info('Not allowed to enable comments');
			throw new OCSForbiddenException($this->l10n->t('Comments are disabled by the administrator'));
		}

		$this->checkDatesUpdate($form, $keyValuePairs);

		$maxSubmissions = $keyValuePairs['maxSubmissions'] ?? null;
		if ((is_string($maxSubmissions) && ctype_digit($maxSubmissions)) || (is_float($maxSubmissions) && $maxSubmissions <= Constants::MAX_INTEGER && floor($maxSubmissions) === $maxSubmissions)) {
			$maxSubmissions = $keyValuePairs['maxSubmissions'] = (int)$maxSubmissions;
		}
		if ($maxSubmissions !== null && $maxSubmissions !== $form->getMaxSubmissions() && (!is_int($maxSubmissions) || $maxSubmissions < 1 || $maxSubmissions > Constants::MAX_INTEGER)) {
			throw new OCSBadRequestException('Invalid maxSubmissions, must be null or a positive integer');
		}

		if (is_array($keyValuePairs['headerImage'] ?? null)) {
			unset($keyValuePairs['headerImage']['editable']);
		}
		if (array_key_exists('headerImage', $keyValuePairs)
			&& !$this->mediaService->isHeaderImageValid($keyValuePairs['headerImage'], $form->getHeaderImage())) {
			throw new OCSBadRequestException('Invalid headerImage, will not update.');
		}
		$this->checkMediaOfTeam($form, $keyValuePairs['headerImage']['url'] ?? null, $form->getHeaderImage()['url'] ?? null);

		if (array_key_exists('confirmationEmailQuestionId', $keyValuePairs)) {
			try {
				$this->confirmationEmailService->validateRecipientQuestionId($form, $keyValuePairs['confirmationEmailQuestionId']);
			} catch (\InvalidArgumentException) {
				throw new OCSBadRequestException('Invalid confirmationEmailQuestionId, will not update.');
			}
		}

		foreach (['title' => 'formTitle', 'description' => 'formDescription', 'submissionMessage' => 'submissionMessage', 'confirmationEmailSubject' => 'confirmationEmailSubject', 'confirmationEmailBody' => 'confirmationEmailBody'] as $field => $limit) {
			if (($keyValuePairs[$field] ?? null) !== $form->{'get' . ucfirst($field)}()) {
				self::checkStringLength($field, $limit, $keyValuePairs[$field] ?? null);
			}
		}

		$previousAccess = $form->getAccess();
		$previousState = $form->getState();
		$previousSettings = $this->getResponseSettings($form);

		if (isset($keyValuePairs['path'], $keyValuePairs['fileFormat'])) {
			$this->checkLinkedFileOfTeam($form, $currentUserId, $keyValuePairs['path'], $keyValuePairs['fileFormat']);
			$this->formMapper->update($form);
		}

		if (array_key_exists('fileTechnicalKeys', $keyValuePairs)) {
			if (!is_bool($keyValuePairs['fileTechnicalKeys'])) {
				throw new OCSBadRequestException('fileTechnicalKeys must be a boolean');
			}
			$technicalKeysChanged = $keyValuePairs['fileTechnicalKeys'] !== (bool)$form->getFileTechnicalKeys();
			$form->setFileTechnicalKeys($keyValuePairs['fileTechnicalKeys']);
			if ($technicalKeysChanged && !isset($keyValuePairs['path'])) {
				$this->queueLinkedFileSync($form);
			}
		}

		// Process file linking
		$fileLinked = false;
		if (isset($keyValuePairs['path']) && isset($keyValuePairs['fileFormat'])) {
			$file = $this->submissionService->writeFileToCloud($form, $keyValuePairs['path'], $keyValuePairs['fileFormat'], null, (bool)$form->getFileTechnicalKeys());
			$form->setFileId($file->getId());
			$form->setFileFormat($keyValuePairs['fileFormat']);
			$fileLinked = true;
		}

		// Process file unlinking
		if (array_key_exists('fileId', $keyValuePairs) && array_key_exists('fileFormat', $keyValuePairs) && !isset($keyValuePairs['fileFormat'])) {
			$form->setFileId(null);
			$form->setFileFormat(null);
			$form->setFileTechnicalKeys(false);
		}

		unset($keyValuePairs['path']);
		unset($keyValuePairs['fileId']);
		unset($keyValuePairs['fileFormat']);
		unset($keyValuePairs['fileTechnicalKeys']);

		// Create FormEntity with given Params & Id.
		$titleChanged = array_key_exists('title', $keyValuePairs);
		foreach ($keyValuePairs as $key => $value) {
			$method = 'set' . ucfirst($key);
			$form->$method($value);
		}

		if ($titleChanged) {
			$this->formsService->syncFormUploadFolderName($form);
		}
		if (array_key_exists('headerImage', $keyValuePairs) || ($titleChanged && $form->getHeaderImage() === null)) {
			$this->formColorService->updateColor($form);
		}

		// Update changed Columns in Db.
		$this->formMapper->update($form);

		$this->logFormUpdate($form, $previousAccess, $previousState, $previousSettings, $fileLinked);

		if ($previousAccess['permitAllUsers'] && !$form->getAccess()['permitAllUsers']) {
			$this->formsService->removeFormFavoritesAndLabelsWithoutAccess($form);
		}

		return new DataResponse($form->getId());
	}

	/**
	 * Delete a form
	 *
	 * Moves the form to the trash if the trash is enabled, otherwise deletes it permanently.
	 * Without `permanent`, a form already in the trash is not found.
	 *
	 * @param int $formId the form id
	 * @param bool $permanent whether to delete the form permanently, also if it is in the trash
	 * @param bool $trash whether to refuse deleting permanently because the client expects the trash
	 * @return DataResponse<Http::STATUS_OK, int, array{}>|DataResponse<Http::STATUS_PRECONDITION_FAILED, string, array{}>
	 * @throws OCSForbiddenException User is not allowed to delete the form
	 * @throws OCSForbiddenException Form is currently locked by another user
	 * @throws OCSForbiddenException Deleting forms permanently without the trash is turned off
	 * @throws OCSNotFoundException Form not found
	 *
	 * 200: the id of the deleted form
	 * 412: the trash is turned off and `trash` was requested, nothing was deleted
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'DELETE', url: '/api/v3/forms/{formId}')]
	public function deleteForm(int $formId, bool $permanent = false, bool $trash = false): DataResponse {
		$this->logger->debug('Delete Form: {formId}', [
			'formId' => $formId,
		]);

		$toTrash = !$permanent && $this->configService->getAllowTrash();
		$form = $this->formsService->getFormIfAllowed($formId, $toTrash ? Constants::FORM_ACTION_TRASH : 'all', $permanent);
		if ($toTrash) {
			$this->formsService->moveFormToTrash($form);
			return new DataResponse($formId);
		}
		if ($trash && !$permanent) {
			return new DataResponse('The trash is turned off', Http::STATUS_PRECONDITION_FAILED);
		}
		if ($form->getDeletedAt() === null && !$this->configService->getAllowPermanentDelete()) {
			throw new OCSForbiddenException($this->l10n->t('Deleting forms permanently without the trash is turned off'));
		}

		$this->formsService->checkFormLock($form);
		$this->formsService->deleteForm($form);

		return new DataResponse($formId);
	}

	/**
	 * Restore a form from the trash
	 *
	 * @param int $formId the form id
	 * @return DataResponse<Http::STATUS_OK, FormsPartialForm, array{}>
	 * @throws OCSBadRequestException Form is not in the trash
	 * @throws OCSForbiddenException User is not allowed to restore the form
	 * @throws OCSForbiddenException Form is currently locked by another user
	 * @throws OCSNotFoundException Form not found, or its time in the trash is over
	 *
	 * 200: the restored form
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'POST', url: '/api/v3/forms/{formId}/restore')]
	public function restoreForm(int $formId): DataResponse {
		$form = $this->formsService->getFormIfAllowed($formId, Constants::FORM_ACTION_TRASH, true);
		if ($form->getDeletedAt() === null) {
			throw new OCSBadRequestException('Form is not in the trash');
		}

		$this->formsService->restoreForm($form);

		return new DataResponse($this->formsService->getPartialFormArrays([$form])[0]);
	}

	/**
	 * Mark a form as favorite of the current user
	 *
	 * @param int $formId the form id
	 * @return DataResponse<Http::STATUS_OK, int, array{}>
	 * @throws OCSForbiddenException User has no access to the form, or it is not listed in the user's navigation
	 * @throws OCSNotFoundException Form not found
	 *
	 * 200: the id of the form
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'POST', url: '/api/v3/forms/{formId}/favorite')]
	public function addFavorite(int $formId): DataResponse {
		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_SUBMIT);
		if (!$this->formsService->isFormListed($form)) {
			throw new OCSForbiddenException('The form is not listed for the user');
		}
		$this->favoriteMapper->add($this->currentUser->getUID(), $form->getId());

		return new DataResponse($form->getId());
	}

	/**
	 * Remove a form from the favorites of the current user
	 *
	 * @param int $formId the form id
	 * @return DataResponse<Http::STATUS_OK, int, array{}>
	 *
	 * 200: the id of the form
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[ApiRoute(verb: 'DELETE', url: '/api/v3/forms/{formId}/favorite')]
	public function removeFavorite(int $formId): DataResponse {
		$this->favoriteMapper->deleteByUserAndForms($this->currentUser->getUID(), [$formId]);

		return new DataResponse($formId);
	}

	/**
	 * Export a form to a form file: its questions and settings, without responses and shares
	 *
	 * An optional part is only in the file if it is requested here and has content.
	 *
	 * @param int $formId the form id
	 * @param bool $confirmationMail (optional) Whether the file contains the confirmation mail. Defaults to `false`
	 * @param bool $datesAndAccess (optional) Whether the file contains the opening and expiration date and the access of all users. Defaults to `false`
	 * @param bool $labels (optional) Whether the file contains the names of the labels the current user gave the form. Defaults to `false`
	 * @return DataDownloadResponse<Http::STATUS_OK, 'application/json', array{}>
	 * @throws OCSForbiddenException The current user has no permission to edit the form
	 * @throws OCSNotFoundException Could not find form, or it is in the trash
	 *
	 * 200: the form file
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'GET', url: '/api/v3/forms/{formId}/export')]
	public function exportForm(int $formId, bool $confirmationMail = false, bool $datesAndAccess = false, bool $labels = false): DataDownloadResponse {
		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_EDIT);

		return new DataDownloadResponse(
			$this->formFileService->export($form, $this->currentUser->getUID(), $confirmationMail, $datesAndAccess, $labels),
			$this->formFileService->getFileName($form),
			'application/json',
		);
	}

	/**
	 * Create a form from a form file
	 *
	 * An optional part is only applied if it is in the file and requested here; otherwise the form gets the settings of a new form.
	 *
	 * @param string $content the content of the form file, at most 5 MB
	 * @param bool $confirmationMail (optional) Whether to apply the confirmation mail. Defaults to `false`
	 * @param bool $datesAndAccess (optional) Whether to apply the opening and expiration date and the access of all users. Defaults to `false`
	 * @param bool $labels (optional) Whether to give the form the labels in the file, creating the ones the current user does not have. Defaults to `false`
	 * @return DataResponse<Http::STATUS_CREATED, FormsImportedForm, array{}>
	 * @throws OCSBadRequestException The content is no form file, is invalid or too large, or was exported by a newer version of Forms
	 * @throws OCSForbiddenException The user is not allowed to create forms
	 *
	 * 201: the created form, the ids of the labels it got, the keys in the file that were left out, and the labels that were skipped
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v3/forms/import')]
	public function importForm(string $content, bool $confirmationMail = false, bool $datesAndAccess = false, bool $labels = false): DataResponse {
		if (!$this->configService->canCreateForms()) {
			throw new OCSForbiddenException($this->l10n->t('This user is not allowed to create Forms.'));
		}

		try {
			$imported = $this->formFileService->import($content, $this->currentUser->getUID(), $confirmationMail, $datesAndAccess, $labels);
		} catch (InvalidFormFileException $e) {
			throw new OCSBadRequestException($e->getMessage(), $e);
		}

		return new DataResponse(['form' => $this->formsService->getForm($imported['form'])] + $imported, Http::STATUS_CREATED);
	}

	/**
	 * List the form templates of the current user: the valid form files in their Templates folder
	 *
	 * @param int<1, 100>|null $limit (optional) Return only this many templates, the most recently changed ones first. Defaults to `null`
	 * @return DataResponse<Http::STATUS_OK, list<FormsTemplate>, array{}>
	 *
	 * 200: the templates, at most 100, sorted by title if there is no limit
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v3/templates')]
	public function getTemplates(?int $limit = null): DataResponse {
		return new DataResponse($this->templateService->getTemplates($this->currentUser->getUID(), $limit));
	}

	/**
	 * Create a form from a template
	 *
	 * An optional part is only applied if it is in the template and requested here; otherwise the form gets the settings of a new form.
	 *
	 * @param int $templateId the id of the template
	 * @param bool $confirmationMail (optional) Whether to apply the confirmation mail. Defaults to `false`
	 * @param bool $datesAndAccess (optional) Whether to apply the opening and expiration date and the access of all users. Defaults to `false`
	 * @param bool $labels (optional) Whether to give the form the labels in the template, creating the ones the current user does not have. Defaults to `false`
	 * @return DataResponse<Http::STATUS_CREATED, FormsImportedForm, array{}>
	 * @throws OCSBadRequestException The template is no valid form file, is too large, or was exported by a newer version of Forms
	 * @throws OCSForbiddenException The user is not allowed to create forms
	 * @throws OCSNotFoundException Could not find template
	 *
	 * 201: the created form, the ids of the labels it got, the keys in the template that were left out, and the labels that were skipped
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v3/templates/{templateId}/forms')]
	public function newFormFromTemplate(int $templateId, bool $confirmationMail = false, bool $datesAndAccess = false, bool $labels = false): DataResponse {
		if (!$this->configService->canCreateForms()) {
			throw new OCSForbiddenException($this->l10n->t('This user is not allowed to create Forms.'));
		}

		try {
			$content = $this->templateService->getContent($this->currentUser->getUID(), $templateId);
			$imported = $this->formFileService->import($content, $this->currentUser->getUID(), $confirmationMail, $datesAndAccess, $labels);
		} catch (NotFoundException $e) {
			throw new OCSNotFoundException('Could not find template', $e);
		} catch (InvalidFormFileException $e) {
			throw new OCSBadRequestException($e->getMessage(), $e);
		}

		return new DataResponse(['form' => $this->formsService->getForm($imported['form'])] + $imported, Http::STATUS_CREATED);
	}

	/**
	 * Save a form as a template: a form file in the Templates folder of the current user, which is created if there is none
	 *
	 * An optional part is only in the template if it is requested here and has content.
	 *
	 * @param int $formId the form id
	 * @param bool $confirmationMail (optional) Whether the template contains the confirmation mail. Defaults to `false`
	 * @param bool $datesAndAccess (optional) Whether the template contains the opening and expiration date and the access of all users. Defaults to `false`
	 * @param bool $labels (optional) Whether the template contains the names of the labels the current user gave the form. Defaults to `false`
	 * @return DataResponse<Http::STATUS_CREATED, array{path: string}, array{}>
	 * @throws OCSForbiddenException The current user has no permission to edit the form, or the template cannot be stored
	 * @throws OCSNotFoundException Could not find form, or it is in the trash
	 *
	 * 201: the path of the template in the files of the current user
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v3/forms/{formId}/template')]
	public function saveFormAsTemplate(int $formId, bool $confirmationMail = false, bool $datesAndAccess = false, bool $labels = false): DataResponse {
		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_EDIT);

		try {
			$path = $this->templateService->saveTemplate($form, $this->currentUser->getUID(), $confirmationMail, $datesAndAccess, $labels);
		} catch (NotFoundException|NotPermittedException|LockedException $e) {
			$this->logger->error('Could not save form {formId} as a template', ['formId' => $formId, 'exception' => $e]);
			throw new OCSForbiddenException('The template cannot be stored', $e);
		}

		return new DataResponse(['path' => $path], Http::STATUS_CREATED);
	}

	// Questions
	/**
	 * Read all questions (including options)
	 *
	 * @param int $formId the form id
	 * @return DataResponse<Http::STATUS_OK, list<FormsQuestion>, array{}>
	 * @throws OCSForbiddenException Form is not yet open
	 * @throws OCSForbiddenException User has no permissions to get this form
	 * @throws OCSNotFoundException Could not find form
	 *
	 * 200: the questions of the given form
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[ApiRoute(verb: 'GET', url: '/api/v3/forms/{formId}/questions')]
	public function getQuestions(int $formId): DataResponse {
		try {
			$form = $this->formMapper->findById($formId);
		} catch (IMapperException) {
			$this->logger->debug('Could not find form');
			throw new OCSNotFoundException('Could not find form');
		}

		if (!$this->formsService->hasUserAccess($form)) {
			$this->logger->debug('User has no permissions to get this form');
			throw new OCSForbiddenException('User has no permissions to get this form');
		}

		if (!$this->formsService->canSeeQuestions($form)) {
			$this->logger->debug('Form is not yet open');
			throw new OCSForbiddenException('This form is not yet open');
		}

		$canEdit = $this->formsService->canEditForm($form);
		$questionData = $this->formsService->withMediaShownToUser($this->formsService->getQuestions($formId), $canEdit);
		if ($canEdit) {
			$questionData = $this->mediaService->withEditableShares($questionData);
		}
		$questionData = array_map(static function (array $question) {
			if (empty($question['extraSettings'])) {
				$question['extraSettings'] = new \stdClass();
			}
			return $question;
		}, $questionData);

		return new DataResponse($questionData);
	}

	/**
	 * Read a specific question (including options)
	 *
	 * @param int $formId FormId
	 * @param int $questionId QuestionId
	 * @return DataResponse<Http::STATUS_OK, FormsQuestion, array{}>
	 * @throws OCSBadRequestException Question doesn\'t belong to given Form
	 * @throws OCSForbiddenException Form is not yet open
	 * @throws OCSForbiddenException User has no permissions to get this form
	 * @throws OCSNotFoundException Question doesn\'t exist
	 * @throws OCSNotFoundException Could not find form
	 *
	 * 200: the requested question
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[ApiRoute(verb: 'GET', url: '/api/v3/forms/{formId}/questions/{questionId}')]
	public function getQuestion(int $formId, int $questionId): DataResponse {
		try {
			$form = $this->formMapper->findById($formId);
		} catch (IMapperException) {
			$this->logger->debug('Could not find form');
			throw new OCSNotFoundException('Could not find form');
		}

		if (!$this->formsService->hasUserAccess($form)) {
			$this->logger->debug('User has no permissions to get this form');
			throw new OCSForbiddenException('User has no permissions to get this form');
		}

		if (!$this->formsService->canSeeQuestions($form)) {
			$this->logger->debug('Form is not yet open');
			throw new OCSForbiddenException('This form is not yet open');
		}

		$question = $this->formsService->getQuestion($questionId);
		if ($question === null) {
			throw new OCSNotFoundException('Question doesn\'t exist');
		}

		if ($question['formId'] !== $formId) {
			throw new OCSBadRequestException('Question doesn\'t belong to given form');
		}
		$canEdit = $this->formsService->canEditForm($form);
		[$question] = $this->formsService->withMediaShownToUser([$question], $canEdit);

		if ($canEdit) {
			[$question] = $this->mediaService->withEditableShares([$question]);
		}

		if (empty($question['extraSettings'])) {
			$question['extraSettings'] = new \stdClass();
		}

		return new DataResponse($question);
	}

	/**
	 * Add a new question
	 *
	 * A clone is a copy of one question, see {@see copyQuestions()}.
	 * A section inserted at a position removes the jumps of other questions that would go into its middle, and the header `X-Forms-Adjusted` then holds `removed-jumps` with their ids.
	 *
	 * @param int $formId the form id
	 * @param FormsQuestionType $type the new question type
	 * @param FormsQuestionSubtype $subtype the new question subtype
	 * @param string $text the new question title
	 * @param ?int $fromId (optional) id of the question that should be cloned, of this form or of another form the user can edit
	 * @param ?int $position (optional) the position of the new question
	 * @return DataResponse<Http::STATUS_CREATED, FormsQuestion, array{X-Forms-Adjusted?: string, Access-Control-Expose-Headers?: string}>
	 * @throws OCSBadRequestException Invalid type
	 * @throws OCSBadRequestException Invalid subtype
	 * @throws OCSBadRequestException Every question must be in a section
	 * @throws OCSBadRequestException Datetime question type no longer supported
	 * @throws OCSForbiddenException User has no permissions to get this form
	 * @throws OCSForbiddenException This form is archived and can not be modified
	 * @throws OCSNotFoundException Could not find form
	 * @throws OCSNotFoundException Could not find question
	 *
	 * 201: the created question
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'POST', url: '/api/v3/forms/{formId}/questions')]
	public function newQuestion(int $formId, ?string $type = null, ?string $subtype = null, string $text = '', ?int $fromId = null, ?int $position = null): DataResponse {
		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_EDIT);
		$this->formsService->obtainFormLock($form);

		if ($this->formsService->isFormArchived($form)) {
			$this->logger->debug('This form is archived and can not be modified');
			throw new OCSForbiddenException($this->l10n->t('This form is archived and can not be modified'));
		}

		$removedJumpIds = [];
		if ($fromId === null) {
			$this->logger->debug('Adding new question: formId: {formId}, type: {type}, text: {text}', [
				'formId' => $formId,
				'type' => $type,
				'text' => $text,
			]);

			self::checkStringLength('text', 'questionText', $text);

			if (array_search($type, Constants::ANSWER_TYPES) === false) {
				$this->logger->debug('Invalid type');
				throw new OCSBadRequestException('Invalid type');
			}

			// Block creation of datetime questions
			if ($type === 'datetime') {
				$this->logger->debug('Datetime question type no longer supported');
				throw new OCSBadRequestException('Datetime question type no longer supported');
			}

			if ($type === Constants::ANSWER_TYPE_GRID && !$subtype) {
				throw new OCSBadRequestException('Invalid subtype');
			}

			$extraSettings = $subtype ? ['questionType' => $subtype] : [];
			if ($type === Constants::ANSWER_TYPE_LINEARSCALE && $subtype === Constants::ANSWER_LINEARSCALE_TYPE_PROMOTER) {
				$extraSettings += Constants::LINEARSCALE_PROMOTER_RANGE;
			}
			if (!$this->formsService->areExtraSettingsValid($extraSettings, $type)) {
				throw new OCSBadRequestException('Invalid subtype');
			}
			$this->checkQuestionTypeOfTeam($form, (string)$type);

			// Retrieve all active questions sorted by Order.
			$questions = $this->questionMapper->findByForm($formId);
			self::checkInsertKeepsSections($questions, [(string)$type], $position);

			if ($position !== null) {
				$position = $this->shiftQuestionsForInsert($questions, $position);
				$questionOrder = $position;
			} else {
				// Append at the end
				$lastQuestion = array_pop($questions);
				if ($lastQuestion) {
					$questionOrder = $lastQuestion->getOrder() + 1;
				} else {
					$questionOrder = 1;
				}
			}

			$question = new Question();

			$question->setFormId($formId);
			$question->setOrder($questionOrder);
			$question->setType($type);
			$question->setText($text);
			$question->setDescription('');
			$question->setIsRequired(false);
			$question->setExtraSettings($extraSettings);

			$question = $this->questionMapper->insert($question);

			$response = $this->formsService->getQuestion($question->getId());
			if ($response === null) {
				throw new OCSException('Failed to create question');
			}
			$response['options'] = [];
			$response['accept'] = [];
		} else {
			$this->logger->debug('Question to be cloned: {fromId}', [
				'fromId' => $fromId
			]);

			$sources = $this->findCopySources($form, [$fromId]);
			[$copies, $headers] = $this->questionMapper->inTransaction(fn (): array => $this->insertCopies($form, $sources, $position));
			return new DataResponse($copies[0], Http::STATUS_CREATED, $headers);
		}

		if (($response['type'] ?? null) === Constants::ANSWER_TYPE_SECTION && $position !== null) {
			$changedQuestions = JumpHelper::removeDisallowedJumps($this->questionMapper->findByForm($formId));
			foreach ($changedQuestions as $changedQuestion) {
				$this->questionMapper->update($changedQuestion);
				$removedJumpIds[] = $changedQuestion->getId();
			}
		}

		$this->formMapper->update($form);

		[$response] = $this->mediaService->withEditableShares([$response]);
		if (empty($response['extraSettings'])) {
			$response['extraSettings'] = new \stdClass();
		}

		return new DataResponse($response, Http::STATUS_CREATED, self::getRemovedJumpsHeaders(array_values(array_unique($removedJumpIds))));
	}

	/**
	 * Copy questions
	 *
	 * Copies questions of this form or of other forms the user can edit into this form, with their options, in the order of `fromIds`.
	 * A copy keeps the correlation IDs of the question and its options unless this form holds the correlation ID of the question or of one of its options already, deleted questions included; then it gets new ones.
	 * A copy keeps the technical name of the question unless this form uses it already, deleted questions included; then the name gets the first free suffix `_2`, `_3`, …, shortened to 200 characters, also when the name breaks the rule. The options of a copy keep their technical names.
	 * Jumps between copied questions go to the copies. Jumps to questions that are not in this form, to the copy itself, to an earlier question or into the middle of another section are removed, and the header `X-Forms-Adjusted` then holds `removed-jumps` with the ids of the copies and of other questions of the form whose jumps were removed.
	 * The media of the copies and of their options is checked as when it is saved: media that is not valid, or that a team form may not show, is removed, with `removed-media` and the ids of the copies in the header, and the type of the other media is detected again, with `media-type` and the ids of the copies whose media type changed.
	 *
	 * @param int $formId the form id
	 * @param list<int> $fromIds ids of the questions to copy, in the order of the copies, at most 1000
	 * @param ?int $position (optional) the 1-based position of the first copy; the copies are appended when it is omitted
	 * @return DataResponse<Http::STATUS_CREATED, list<FormsQuestion>, array{X-Forms-Adjusted?: string, Access-Control-Expose-Headers?: string}>
	 * @throws OCSBadRequestException Invalid question ids
	 * @throws OCSBadRequestException Every question must be in a section
	 * @throws OCSBadRequestException Datetime question type no longer supported
	 * @throws OCSForbiddenException User has no permissions to get this form
	 * @throws OCSForbiddenException This form is archived and can not be modified
	 * @throws OCSNotFoundException Could not find form
	 * @throws OCSNotFoundException Could not find question
	 *
	 * 201: the copies, in their order
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'POST', url: '/api/v3/forms/{formId}/questions/copy')]
	public function copyQuestions(int $formId, array $fromIds, ?int $position = null): DataResponse {
		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_EDIT);
		$this->formsService->obtainFormLock($form);

		if ($this->formsService->isFormArchived($form)) {
			$this->logger->debug('This form is archived and can not be modified');
			throw new OCSForbiddenException($this->l10n->t('This form is archived and can not be modified'));
		}

		if ($fromIds === [] || !array_is_list($fromIds) || count($fromIds) > Constants::MAX_COPIED_QUESTIONS) {
			throw new OCSBadRequestException('Invalid question ids');
		}
		$ids = [];
		foreach ($fromIds as $fromId) {
			$id = filter_var($fromId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if ($id === false) {
				throw new OCSBadRequestException('Invalid question ids');
			}
			$ids[] = $id;
		}

		$sources = $this->findCopySources($form, $ids);
		[$copies, $headers] = $this->questionMapper->inTransaction(fn (): array => $this->insertCopies($form, $sources, $position));
		return new DataResponse($copies, Http::STATUS_CREATED, $headers);
	}

	/**
	 * Writes the given key-value pairs into Database
	 *
	 * Jumps to the question itself, to an earlier question or into the middle of another section, and jumps of a linear scale for values outside its bounds, are removed before saving, and the header `X-Forms-Adjusted` then holds `removed-jumps` with the id of the question.
	 * Jumps for options that are not options of the question are removed as well, with the same header. Jumps to questions of other forms are rejected as invalid `extraSettings`.
	 * The server sets `extraSettings.media.type` from `extraSettings.media.url`; when it differs from the type sent, the header `X-Forms-Adjusted` holds `media-type` with the id of the question.
	 *
	 * @param int $formId the form id
	 * @param int $questionId id of question to update
	 * @param array<string, mixed> $keyValuePairs Array of key=>value pairs to update.
	 * @return DataResponse<Http::STATUS_OK, int, array{X-Forms-Adjusted?: string, Access-Control-Expose-Headers?: string}>
	 * @throws OCSBadRequestException Duplicate key provided
	 * @throws OCSBadRequestException Question doesn\'t belong to given Form
	 * @throws OCSBadRequestException Invalid extraSettings, will not update.
	 * @throws OCSBadRequestException Technical name must start with a lowercase letter and only contain lowercase letters, numbers, and underscores.
	 * @throws OCSBadRequestException Another question of this form uses this technical name.
	 * @throws OCSForbiddenException Empty keyValuePairs, will not update
	 * @throws OCSForbiddenException Not allowed to update the given keys. Use reorderQuestions() to change order
	 * @throws OCSForbiddenException Not allowed to update `id`, `formId` or `type`
	 * @throws OCSForbiddenException Not allowed to update `extraSettings.questionType`
	 * @throws OCSForbiddenException Not allowed to update `extraSettings.allDay` of a date poll with options
	 * @throws OCSForbiddenException Please use reorderQuestions() to change order
	 * @throws OCSForbiddenException This form is archived and can not be modified
	 * @throws OCSForbiddenException User has no permissions to get this form
	 * @throws OCSNotFoundException Could not find form
	 * @throws OCSNotFoundException Could not find question
	 *
	 * 200: the id of the updated question
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'PATCH', url: '/api/v3/forms/{formId}/questions/{questionId}')]
	public function updateQuestion(int $formId, int $questionId, array $keyValuePairs): DataResponse {
		$this->logger->debug('Updating question: formId: {formId}, questionId: {questionId}, values: {keyValuePairs}', [
			'formId' => $formId,
			'questionId' => $questionId,
			'keyValuePairs' => $keyValuePairs
		]);

		// Make sure we query the form first to check the user has permissions
		// So the user does not get information about "questions" if they do not even have permissions to the form
		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_EDIT);
		$this->formsService->obtainFormLock($form);

		if ($this->formsService->isFormArchived($form)) {
			$this->logger->debug('This form is archived and can not be modified');
			throw new OCSForbiddenException($this->l10n->t('This form is archived and can not be modified'));
		}

		try {
			$question = $this->questionMapper->findById($questionId);
		} catch (IMapperException) {
			$this->logger->debug('Could not find question');
			throw new OCSNotFoundException('Could not find question');
		}

		if ($question->getFormId() !== $formId) {
			throw new OCSBadRequestException('Question doesn\'t belong to given Form');
		}

		// Don't allow empty array
		if (count($keyValuePairs) === 0) {
			$this->logger->info('Empty keyValuePairs, will not update.');
			throw new OCSBadRequestException('Empty keyValuePairs, will not update.');
		}

		$keyValuePairs = $this->normalizeKeys($keyValuePairs, Constants::UPDATABLE_QUESTION_KEYS, Question::class);

		// Don't allow to change id, formId, or type
		if (array_key_exists('id', $keyValuePairs) || array_key_exists('formId', $keyValuePairs) || array_key_exists('type', $keyValuePairs)) {
			$this->logger->debug('Not allowed to update \'id\', \'formId\' or \'type\'');
			throw new OCSForbiddenException('Not allowed to update \'id\', \'formId\' or \'type\'');
		}

		// Don't allow to reorder here
		if (array_key_exists('order', $keyValuePairs)) {
			$this->logger->debug('Key \'order\' is not allowed on updateQuestion. Please use reorderQuestions() to change order.');
			throw new OCSForbiddenException('Please use reorderQuestions() to change order');
		}

		self::checkStringLength('text', 'questionText', $keyValuePairs['text'] ?? null);
		self::checkStringLength('name', 'questionName', $keyValuePairs['name'] ?? null);
		if (($keyValuePairs['description'] ?? null) !== $question->getDescription()) {
			self::checkStringLength('description', 'questionDescription', $keyValuePairs['description'] ?? null);
		}
		if (array_key_exists('name', $keyValuePairs)) {
			$keyValuePairs['name'] = $this->checkQuestionName($keyValuePairs['name'], $question);
		}

		if (array_key_exists('extraSettings', $keyValuePairs)
			&& ($keyValuePairs['extraSettings']['questionType'] ?? null) !== ($question->getExtraSettings()['questionType'] ?? null)) {
			$this->logger->debug('Not allowed to update \'extraSettings.questionType\'');
			throw new OCSForbiddenException('Not allowed to update \'extraSettings.questionType\'');
		}

		if (array_key_exists('extraSettings', $keyValuePairs) && !$this->formsService->areExtraSettingsValid($keyValuePairs['extraSettings'], $question->getType())) {
			throw new OCSBadRequestException('Invalid extraSettings, will not update.');
		}

		if ($question->getType() === Constants::ANSWER_TYPE_DATEPOLL
			&& array_key_exists('extraSettings', $keyValuePairs)
			&& (($keyValuePairs['extraSettings']['allDay'] ?? false) === true) !== (($question->getExtraSettings()['allDay'] ?? false) === true)
			&& $this->optionMapper->findByQuestion($questionId) !== []) {
			$this->logger->debug('Not allowed to update \'extraSettings.allDay\' of a date poll with options');
			throw new OCSForbiddenException('Not allowed to update \'extraSettings.allDay\' of a date poll with options');
		}

		$removedJumps = false;
		if (is_array($keyValuePairs['extraSettings'] ?? null)
			&& (array_key_exists('goTo', $keyValuePairs['extraSettings']) || array_key_exists('next', $keyValuePairs['extraSettings']))) {
			$allQuestions = $this->questionMapper->findByForm($formId, true);
			if (!$this->formsService->areJumpsOfForm($keyValuePairs['extraSettings'], $allQuestions)) {
				throw new OCSBadRequestException('Invalid extraSettings, will not update.');
			}
			$updatedQuestion = clone $question;
			$updatedQuestion->setExtraSettings($keyValuePairs['extraSettings']);
			$removedJumps = $this->formsService->removeJumpsOfMissingOptions($updatedQuestion);
			$formQuestions = array_values(array_map(static fn (Question $formQuestion): Question => $formQuestion->getId() === $questionId ? $updatedQuestion : $formQuestion, array_filter($allQuestions, static fn (Question $formQuestion): bool => $formQuestion->getOrder() !== 0)));
			if (JumpHelper::removeJumpsOutsideScale($updatedQuestion)) {
				$removedJumps = true;
			}
			if (in_array($updatedQuestion, JumpHelper::removeDisallowedJumps($formQuestions), true)) {
				$removedJumps = true;
			}
			$keyValuePairs['extraSettings'] = $updatedQuestion->getExtraSettings();
		}

		$mediaTypeChanged = false;
		if (is_array($keyValuePairs['extraSettings']['media'] ?? null)) {
			$sentType = $keyValuePairs['extraSettings']['media']['type'] ?? null;
			$keyValuePairs['extraSettings'] = $this->mediaService->withDetectedType($keyValuePairs['extraSettings'], $question->getExtraSettings());
			$this->checkMediaOfTeam($form, $keyValuePairs['extraSettings']['media']['url'] ?? null, $question->getExtraSettings()['media']['url'] ?? null);
			$mediaTypeChanged = $keyValuePairs['extraSettings']['media']['type'] !== $sentType;
		}

		if ($form->getConfirmationEmailQuestionId() === $question->getId()
			&& !$question->isEmailType(extraSettings: $keyValuePairs['extraSettings'] ?? null)) {
			$form->setConfirmationEmailQuestionId(null);
		}

		// Create QuestionEntity with given Params & Id.
		$question = Question::fromParams($keyValuePairs);
		$question->setId($questionId);

		// Update changed Columns in Db.
		$this->questionMapper->update($question);
		$this->formMapper->update($form);

		$headers = $removedJumps ? self::getRemovedJumpsHeaders([$questionId]) : [];
		if ($mediaTypeChanged) {
			$headers['X-Forms-Adjusted'] = implode(', ', array_filter([$headers['X-Forms-Adjusted'] ?? null, 'media-type=(' . $questionId . ')']));
			$headers['Access-Control-Expose-Headers'] = 'X-Forms-Adjusted';
		}

		return new DataResponse($question->getId(), Http::STATUS_OK, $headers);
	}

	/**
	 * Delete a question
	 *
	 * Deleting the first section moves the next section up to its place, so its questions stay in a section; jumps that become backward are removed, and the header `X-Forms-Adjusted` then holds `removed-jumps` with the ids of their questions
	 *
	 * @param int $formId the form id
	 * @param int $questionId the question id
	 * @return DataResponse<Http::STATUS_OK, int, array{X-Forms-Adjusted?: string, Access-Control-Expose-Headers?: string}>
	 * @throws OCSBadRequestException Question doesn\'t belong to given Form
	 * @throws OCSForbiddenException This form is archived and can not be modified
	 * @throws OCSForbiddenException User has no permissions to get this form
	 * @throws OCSNotFoundException Could not find form
	 * @throws OCSNotFoundException Could not find question
	 *
	 * 200: the id of the deleted question
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'DELETE', url: '/api/v3/forms/{formId}/questions/{questionId}')]
	public function deleteQuestion(int $formId, int $questionId): DataResponse {
		$this->logger->debug('Mark question as deleted: {questionId}', [
			'questionId' => $questionId,
		]);

		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_EDIT);
		$this->formsService->obtainFormLock($form);

		if ($this->formsService->isFormArchived($form)) {
			$this->logger->debug('This form is archived and can not be modified');
			throw new OCSForbiddenException($this->l10n->t('This form is archived and can not be modified'));
		}

		try {
			$question = $this->questionMapper->findById($questionId);
		} catch (IMapperException) {
			$this->logger->debug('Could not find question');
			throw new OCSNotFoundException('Could not find question');
		}

		if ($question->getFormId() !== $formId) {
			throw new OCSBadRequestException('Question doesn\'t belong to given Form');
		}

		// Store Order of deleted Question
		$deletedOrder = $question->getOrder();
		$deletedType = $question->getType();

		// Mark question as deleted
		$question->setOrder(0);
		$this->questionMapper->update($question);

		if ($question->getType() === Constants::ANSWER_TYPE_FILE) {
			$this->jobList->add(DeleteQuestionFoldersJob::class, [
				'formId' => $form->getId(),
				'questionId' => $question->getId(),
			]);
		}

		// Update all question-order > deleted order.
		$formQuestions = $this->questionMapper->findByForm($formId);
		$changed = [];
		foreach ($formQuestions as $question) {
			$questionOrder = $question->getOrder();
			if ($questionOrder > $deletedOrder) {
				$question->setOrder($questionOrder - 1);
				$changed[spl_object_id($question)] = $question;
			}
		}

		$headers = [];
		if ($deletedType === Constants::ANSWER_TYPE_SECTION) {
			[$adjusted, $headers] = $this->moveNextSectionUp($formQuestions, $deletedOrder);
			foreach ($adjusted as $question) {
				$changed[spl_object_id($question)] = $question;
			}
		}
		foreach ($changed as $question) {
			$this->questionMapper->update($question);
		}

		if ($form->getConfirmationEmailQuestionId() === $questionId) {
			$form->setConfirmationEmailQuestionId(null);
		}

		$this->formMapper->update($form);

		return new DataResponse($questionId, Http::STATUS_OK, $headers);
	}

	/**
	 * Updates the Order of all Questions of a Form
	 *
	 * Jumps that would go to the question itself, to an earlier question or into the middle of another section are removed: the new extra settings of these questions are returned, and the header `X-Forms-Adjusted` holds `removed-jumps` with their ids, or alone for more than 100 questions
	 *
	 * @param int $formId Id of the form to reorder
	 * @param list<int> $newOrder Array of Question-Ids in new order.
	 * @return DataResponse<Http::STATUS_OK, array<string, FormsQuestionOrder>, array{X-Forms-Adjusted?: string, Access-Control-Expose-Headers?: string}>
	 * @throws OCSBadRequestException The given array contains duplicates
	 * @throws OCSBadRequestException The length of the given array does not match the number of stored questions
	 * @throws OCSBadRequestException Every question must be in a section
	 * @throws OCSBadRequestException Question doesn't belong to given Form
	 * @throws OCSForbiddenException This form is archived and can not be modified
	 * @throws OCSForbiddenException User has no permissions to get this form
	 * @throws OCSNotFoundException Could not find form
	 * @throws OCSNotFoundException Could not find question
	 *
	 * 200: the question ids of the given form in the new order, with the new extra settings of the questions whose jumps were removed
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'PATCH', url: '/api/v3/forms/{formId}/questions')]
	public function reorderQuestions(int $formId, array $newOrder): DataResponse {
		$this->logger->debug('Reordering Questions on Form {formId} as Question-Ids {newOrder}', [
			'formId' => $formId,
			'newOrder' => $newOrder
		]);

		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_EDIT);
		$this->formsService->obtainFormLock($form);

		if ($this->formsService->isFormArchived($form)) {
			$this->logger->debug('This form is archived and can not be modified');
			throw new OCSForbiddenException($this->l10n->t('This form is archived and can not be modified'));
		}

		// Check if array contains duplicates
		if (array_unique($newOrder) !== $newOrder) {
			$this->logger->debug('The given array contains duplicates');
			throw new OCSBadRequestException('The given array contains duplicates');
		}

		// Check if all questions are given in Array.
		$questions = $this->questionMapper->findByForm($formId);
		if (count($questions) !== count($newOrder)) {
			$this->logger->debug('The length of the given array does not match the number of stored questions');
			throw new OCSBadRequestException('The length of the given array does not match the number of stored questions');
		}
		$typesBefore = array_map(static fn (Question $question) => $question->getType(), $questions);

		$questions = []; // Clear Array of Entities
		$response = []; // Array of ['questionId' => ['order' => newOrder]]

		// Store array of Question-Entities and check the Questions FormId & old Order.
		foreach ($newOrder as $arrayKey => $questionId) {
			try {
				$questions[$arrayKey] = $this->questionMapper->findById($questionId);
			} catch (IMapperException) {
				$this->logger->debug('Could not find question {questionId}', [
					'questionId' => $questionId
				]);
				throw new OCSNotFoundException('Could not find question');
			}

			// Abort if a question is not part of the Form.
			if ($questions[$arrayKey]->getFormId() !== $formId) {
				$this->logger->debug('This Question is not part of the given form: {questionId}', [
					'questionId' => $questionId
				]);
				throw new OCSBadRequestException('Question doesn\'t belong to given Form');
			}

			// Only set order, if it changed.
			$oldOrder = $questions[$arrayKey]->getOrder();
			if ($oldOrder !== $arrayKey + 1) {
				// Set Order. ArrayKey counts from zero, order counts from 1.
				$questions[$arrayKey]->setOrder($arrayKey + 1);
			}
		}

		self::checkQuestionsStayInSections($typesBefore, array_map(static fn (Question $question) => $question->getType(), $questions));

		$changedQuestions = JumpHelper::removeDisallowedJumps($questions);

		// Write to Database
		foreach ($questions as $question) {
			$this->questionMapper->update($question);

			$response[(string)$question->getId()] = [
				'order' => $question->getOrder()
			];
			if (in_array($question, $changedQuestions, true)) {
				$response[(string)$question->getId()]['extraSettings'] = $question->getExtraSettings() ?: new \stdClass();
			}
		}

		$this->formMapper->update($form);

		return new DataResponse($response, Http::STATUS_OK, self::getRemovedJumpsHeaders(array_map(static fn (Question $question): int => $question->getId(), $changedQuestions)));
	}

	// Options

	/**
	 * Add a new option to a question
	 *
	 * @param int $formId id of the form
	 * @param int $questionId id of the question
	 * @param list<string> $optionTexts the new option text
	 * @param string|null $optionType the new option type (e.g. 'row'), defaults to 'choice'
	 * @return DataResponse<Http::STATUS_CREATED, list<FormsOption>, array{}> Returns a DataResponse containing the added options
	 * @throws OCSBadRequestException This question is not part ot the given form
	 * @throws OCSBadRequestException This question type takes no options
	 * @throws OCSBadRequestException Invalid option type for this question
	 * @throws OCSBadRequestException A datepoll option must be a Unix timestamp in seconds, or a date YYYY-MM-DD in a poll of whole days
	 * @throws OCSBadRequestException This date and time is already an option
	 * @throws OCSBadRequestException This date is already an option
	 * @throws OCSForbiddenException This form is archived and can not be modified
	 * @throws OCSForbiddenException Current user has no permission to edit
	 * @throws OCSNotFoundException Could not find form
	 * @throws OCSNotFoundException Could not find question
	 *
	 * 201: the created option
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'POST', url: '/api/v3/forms/{formId}/questions/{questionId}/options')]
	public function newOption(int $formId, int $questionId, array $optionTexts, ?string $optionType = 'choice'): DataResponse {
		$this->logger->debug('Adding new options: formId: {formId}, questionId: {questionId}, text: {text}, optionType: {optionType}', [
			'formId' => $formId,
			'questionId' => $questionId,
			'text' => $optionTexts,
			'optionType' => $optionType,
		]);

		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_EDIT);
		$this->formsService->obtainFormLock($form);

		if ($this->formsService->isFormArchived($form)) {
			$this->logger->debug('This form is archived and can not be modified');
			throw new OCSForbiddenException($this->l10n->t('This form is archived and can not be modified'));
		}

		try {
			$question = $this->questionMapper->findById($questionId);
		} catch (IMapperException $e) {
			$this->logger->debug('Could not find question');
			throw new OCSNotFoundException('Could not find question');
		}

		if ($question->getFormId() !== $formId) {
			$this->logger->debug('This question is not part of the given form: questionId: {questionId}', [
				'questionId' => $questionId
			]);
			throw new OCSBadRequestException('This question is not part ot the given form');
		}

		$allowedOptionTypes = Constants::OPTION_TYPES_PER_ANSWER_TYPE[$question->getType()] ?? [];
		if ($allowedOptionTypes === []) {
			$this->logger->debug('This question type takes no options');
			throw new OCSBadRequestException('This question type takes no options');
		}

		$optionType ??= Constants::OPTION_TYPE_CHOICE;
		if (!in_array($optionType, $allowedOptionTypes, true)) {
			$this->logger->debug('Invalid option type for this question');
			throw new OCSBadRequestException('Invalid option type for this question');
		}

		foreach ($optionTexts as $text) {
			self::checkStringLength('text', 'optionText', $text);
		}

		if ($question->getType() === Constants::ANSWER_TYPE_DATEPOLL) {
			$allDay = ($question->getExtraSettings()['allDay'] ?? false) === true;
			foreach ($optionTexts as $text) {
				if (!$this->formsService->isDatePollSlot($text, $allDay)) {
					throw new OCSBadRequestException('A datepoll option must be a Unix timestamp in seconds, or a date YYYY-MM-DD in a poll of whole days');
				}
			}
			$this->assertDatePollSlotsAreUnique($questionId, $optionTexts, $allDay);
		}

		// Retrieve all options sorted by 'order'. Takes the order of the last array-element and adds one.
		$options = $this->optionMapper->findByQuestion($questionId, $optionType);
		$lastOption = array_pop($options);
		if ($lastOption) {
			$optionOrder = $lastOption->getOrder() + 1;
		} else {
			$optionOrder = 1;
		}

		$addedOptions = [];
		foreach ($optionTexts as $text) {
			$option = new Option();

			$option->setQuestionId($questionId);
			$option->setText($text);
			$option->setOrder($optionOrder++);
			$option->setOptionType($optionType);

			try {
				$option = $this->optionMapper->insert($option);
				// Add the stored option to the collection of added options
				$addedOptions[] = $option->read();
			} catch (IMapperException $e) {
				$this->logger->error("Failed to add option: {$e->getMessage()}");
				// Optionally handle the error, e.g., by continuing to the next iteration or returning an error response
			}
		}

		if ($question->getType() === Constants::ANSWER_TYPE_DATEPOLL) {
			$this->orderDatePollSlots($questionId);
			foreach ($addedOptions as $index => $added) {
				$addedOptions[$index] = $this->optionMapper->findById($added['id'])->read();
			}
		}

		$this->formMapper->update($form);

		return new DataResponse($addedOptions, Http::STATUS_CREATED);
	}

	/**
	 * Writes the given key-value pairs into Database
	 *
	 * The server sets `media.type` from `media.url`; when it differs from the type sent, the header `X-Forms-Adjusted` holds `media-type` with the id of the question.
	 *
	 * @param int $formId id of form
	 * @param int $questionId id of question
	 * @param int $optionId id of option to update
	 * @param array<string, mixed> $keyValuePairs Array of key=>value pairs to update.
	 * @return DataResponse<Http::STATUS_OK, int, array{X-Forms-Adjusted?: string, Access-Control-Expose-Headers?: string}> Returns the id of the updated option
	 * @throws OCSBadRequestException Duplicate key provided
	 * @throws OCSBadRequestException The given option id doesn't match the question or form
	 * @throws OCSBadRequestException Invalid media, will not update
	 * @throws OCSBadRequestException Only options of checkbox and radio questions can have media
	 * @throws OCSBadRequestException A datepoll option must be a Unix timestamp in seconds, or a date YYYY-MM-DD in a poll of whole days
	 * @throws OCSBadRequestException This date and time is already an option
	 * @throws OCSBadRequestException This date is already an option
	 * @throws OCSBadRequestException Technical name must start with a lowercase letter and only contain lowercase letters, numbers, and underscores.
	 * @throws OCSBadRequestException The technical name "other" is reserved.
	 * @throws OCSBadRequestException Another option of this question uses this technical name.
	 * @throws OCSBadRequestException Options of a date poll have no technical name.
	 * @throws OCSForbiddenException This form is archived and can not be modified
	 * @throws OCSForbiddenException Current user has no permission to edit
	 * @throws OCSForbiddenException Empty keyValuePairs, will not update
	 * @throws OCSForbiddenException Not allowed to update the given keys
	 * @throws OCSNotFoundException Could not find form
	 * @throws OCSNotFoundException Could not find option or question
	 *
	 * 200: the id of the updated option
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'PATCH', url: '/api/v3/forms/{formId}/questions/{questionId}/options/{optionId}')]
	public function updateOption(int $formId, int $questionId, int $optionId, array $keyValuePairs): DataResponse {
		$this->logger->debug('Updating option: form: {formId}, question: {questionId}, option: {optionId}, values: {keyValuePairs}', [
			'formId' => $formId,
			'questionId' => $questionId,
			'optionId' => $optionId,
			'keyValuePairs' => $keyValuePairs
		]);

		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_EDIT);
		$this->formsService->obtainFormLock($form);

		if ($this->formsService->isFormArchived($form)) {
			$this->logger->debug('This form is archived and can not be modified');
			throw new OCSForbiddenException($this->l10n->t('This form is archived and can not be modified'));
		}

		try {
			$option = $this->optionMapper->findById($optionId);
			$question = $this->questionMapper->findById($questionId);
		} catch (IMapperException) {
			$this->logger->debug('Could not find option or question');
			throw new OCSNotFoundException('Could not find option or question');
		}

		if ($option->getQuestionId() !== $questionId || $question->getFormId() !== $formId) {
			$this->logger->debug('The given option id doesn\'t match the question or form.');
			throw new OCSBadRequestException('The given option id doesn\'t match the question or form.');
		}

		// Don't allow empty array
		if (count($keyValuePairs) === 0) {
			$this->logger->info('Empty keyValuePairs, will not update');
			throw new OCSForbiddenException('Empty keyValuePairs, will not update');
		}

		$keyValuePairs = $this->normalizeKeys($keyValuePairs, Constants::UPDATABLE_OPTION_KEYS, Option::class);

		// Don't allow to change id or questionId
		if (array_key_exists('id', $keyValuePairs) || array_key_exists('questionId', $keyValuePairs)) {
			$this->logger->debug('Not allowed to update id or questionId');
			throw new OCSForbiddenException('Not allowed to update id or questionId');
		}

		self::checkStringLength('text', 'optionText', $keyValuePairs['text'] ?? null);
		if (array_key_exists('name', $keyValuePairs)) {
			$keyValuePairs['name'] = $this->checkOptionName($keyValuePairs['name'], $question, $optionId);
		}

		if ($question->getType() === Constants::ANSWER_TYPE_DATEPOLL
			&& array_key_exists('text', $keyValuePairs)) {
			$allDay = ($question->getExtraSettings()['allDay'] ?? false) === true;
			if (!$this->formsService->isDatePollSlot((string)$keyValuePairs['text'], $allDay)) {
				throw new OCSBadRequestException('A datepoll option must be a Unix timestamp in seconds, or a date YYYY-MM-DD in a poll of whole days');
			}
			$this->assertDatePollSlotsAreUnique($questionId, [(string)$keyValuePairs['text']], $allDay, $optionId);
		}

		$mediaTypeChanged = false;
		if (array_key_exists('media', $keyValuePairs) && $keyValuePairs['media'] !== null) {
			if (!is_array($keyValuePairs['media']) || !FormsService::isMediaValid($keyValuePairs['media'])) {
				throw new OCSBadRequestException('Invalid media, will not update');
			}
			if (!in_array($question->getType(), Constants::ANSWER_TYPES_OPTION_MEDIA, true)) {
				throw new OCSBadRequestException('Only options of checkbox and radio questions can have media');
			}
			$sentType = $keyValuePairs['media']['type'] ?? null;
			$keyValuePairs['media'] = $this->mediaService->withDetectedType(['media' => $keyValuePairs['media']], ['media' => $option->getMedia()])['media'];
			$this->checkMediaOfTeam($form, $keyValuePairs['media']['url'] ?? null, $option->getMedia()['url'] ?? null);
			$mediaTypeChanged = $keyValuePairs['media']['type'] !== $sentType;
		}

		// Create OptionEntity with given Params & Id.
		$option = Option::fromParams($keyValuePairs);
		$option->setId($optionId);

		// Update changed Columns in Db.
		$this->optionMapper->update($option);

		if ($question->getType() === Constants::ANSWER_TYPE_DATEPOLL) {
			$this->orderDatePollSlots($questionId);
		}

		$this->formMapper->update($form);

		$headers = $mediaTypeChanged ? ['X-Forms-Adjusted' => 'media-type=(' . $questionId . ')', 'Access-Control-Expose-Headers' => 'X-Forms-Adjusted'] : [];
		return new DataResponse($option->getId(), Http::STATUS_OK, $headers);
	}

	/**
	 * Delete an option
	 *
	 * The jumps of the question for this option are removed as well, and the header `X-Forms-Adjusted` then holds `removed-jumps` with the id of the question.
	 *
	 * @param int $formId id of form
	 * @param int $questionId id of question
	 * @param int $optionId id of option to update
	 * @return DataResponse<Http::STATUS_OK, int, array{X-Forms-Adjusted?: string, Access-Control-Expose-Headers?: string}> Returns the id of the deleted option
	 * @throws OCSBadRequestException The given option id doesn't match the question or form
	 * @throws OCSForbiddenException This form is archived and can not be modified
	 * @throws OCSForbiddenException Current user has no permission to edit
	 * @throws OCSNotFoundException Could not find form
	 * @throws OCSNotFoundException Could not find question or option
	 *
	 * 200: the id of the deleted option
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'DELETE', url: '/api/v3/forms/{formId}/questions/{questionId}/options/{optionId}')]
	public function deleteOption(int $formId, int $questionId, int $optionId): DataResponse {
		$this->logger->debug('Deleting option: {optionId}', [
			'optionId' => $optionId
		]);

		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_EDIT);
		$this->formsService->obtainFormLock($form);

		if ($this->formsService->isFormArchived($form)) {
			$this->logger->debug('This form is archived and can not be modified');
			throw new OCSForbiddenException($this->l10n->t('This form is archived and can not be modified'));
		}

		try {
			$option = $this->optionMapper->findById($optionId);
			$question = $this->questionMapper->findById($questionId);
		} catch (IMapperException) {
			$this->logger->debug('Could not find option or question');
			throw new OCSNotFoundException('Could not find option or question');
		}

		if ($option->getQuestionId() !== $questionId || $question->getFormId() !== $formId) {
			$this->logger->debug('The given option id doesn\'t match the question or form.');
			throw new OCSBadRequestException('The given option id doesn\'t match the question or form.');
		}

		$this->optionMapper->delete($option);

		$headers = [];
		if ($this->formsService->removeJumpsOfMissingOptions($question)) {
			$this->questionMapper->update($question);
			$headers = self::getRemovedJumpsHeaders([$questionId]);
		}

		if ($question->getType() === Constants::ANSWER_TYPE_DATEPOLL) {
			$this->orderDatePollSlots($questionId);
		} else {
			// Reorder the remaining options
			$options = array_values($this->optionMapper->findByQuestion($questionId));
			foreach ($options as $order => $option) {
				// Always start order with 1
				$option->setOrder($order + 1);
				$this->optionMapper->update($option);
			}
		}

		$this->formMapper->update($form);

		return new DataResponse($optionId, Http::STATUS_OK, $headers);
	}

	/**
	 * Reorder options for a given question
	 * @param int $formId id of form
	 * @param int $questionId id of question
	 * @param list<int> $newOrder Array of option ids in new order.
	 * @param string|null $optionType the new option type (e.g. 'row')
	 * @return DataResponse<Http::STATUS_OK, array<string, FormsOrder>, array{}>
	 * @throws OCSBadRequestException The given question id doesn't match the form
	 * @throws OCSBadRequestException Date poll slots are ordered by time
	 * @throws OCSBadRequestException The given array contains duplicates
	 * @throws OCSBadRequestException The length of the given array does not match the number of stored options
	 * @throws OCSBadRequestException This option is not part of the given question
	 * @throws OCSForbiddenException This form is archived and can not be modified
	 * @throws OCSForbiddenException Current user has no permission to edit
	 * @throws OCSNotFoundException Could not find form
	 * @throws OCSNotFoundException Could not find question
	 *
	 * 200: the options of the question in the new order
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'PATCH', url: '/api/v3/forms/{formId}/questions/{questionId}/options')]
	public function reorderOptions(int $formId, int $questionId, array $newOrder, ?string $optionType = null): DataResponse {
		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_EDIT);
		$this->formsService->obtainFormLock($form);

		if ($this->formsService->isFormArchived($form)) {
			$this->logger->debug('This form is archived and can not be modified');
			throw new OCSForbiddenException($this->l10n->t('This form is archived and can not be modified'));
		}

		try {
			$question = $this->questionMapper->findById($questionId);
		} catch (IMapperException) {
			$this->logger->debug('Could not find question');
			throw new OCSNotFoundException('Could not find question');
		}

		if ($question->getFormId() !== $formId) {
			$this->logger->debug('The given question id doesn\'t match the form.');
			throw new OCSBadRequestException('The given question id doesn\'t match the form.');
		}

		if ($question->getType() === Constants::ANSWER_TYPE_DATEPOLL) {
			throw new OCSBadRequestException('Date poll slots are ordered by time');
		}

		// Check if array contains duplicates
		if (array_unique($newOrder) !== $newOrder) {
			$this->logger->debug('The given array contains duplicates');
			throw new OCSBadRequestException('The given array contains duplicates');
		}

		$options = $this->optionMapper->findByQuestion($questionId, $optionType);

		if (count($options) !== count($newOrder)) {
			$this->logger->debug('The length of the given array does not match the number of stored options');
			throw new OCSBadRequestException('The length of the given array does not match the number of stored options');
		}

		$options = []; // Clear Array of Entities
		$response = []; // Array of ['optionId' => ['order' => newOrder]]

		// Store array of Option entities and check the Options questionId & old order.
		foreach ($newOrder as $arrayKey => $optionId) {
			try {
				$options[$arrayKey] = $this->optionMapper->findById($optionId);
			} catch (IMapperException) {
				$this->logger->debug('Could not find option. Id: {optionId}', [
					'optionId' => $optionId
				]);
				throw new OCSNotFoundException('Could not find option');
			}

			// Abort if a option is not part of the question.
			if ($options[$arrayKey]->getQuestionId() !== $questionId) {
				$this->logger->debug('This option is not part of the given question: formId: {formId}', [
					'formId' => $formId
				]);
				throw new OCSBadRequestException('This option is not part of the given question');
			}

			$oldOrder = $options[$arrayKey]->getOrder();

			// Only set order, if it changed.
			if ($oldOrder !== $arrayKey + 1) {
				// Set Order. ArrayKey counts from zero, order counts from 1.
				$options[$arrayKey]->setOrder($arrayKey + 1);
			}
		}

		// Write to Database
		foreach ($options as $option) {
			$this->optionMapper->update($option);

			$response[(string)$option->getId()] = [
				'order' => $option->getOrder()
			];
		}

		$this->formMapper->update($form);

		return new DataResponse($response);
	}

	// Submissions

	/**
	 * Get all the submissions of a given form
	 *
	 * @param int $formId of the form
	 * @param ?string $query (optional) A search query to filter submissions
	 * @param ?int $limit (optional) The maximum number of submissions to retrieve. Defaults to `null`
	 * @param int $offset (optional) The offset for pagination. Defaults to `0`
	 * @param ?string $fileFormat (optional) The file format that should be used for the download. Defaults to `null`
	 *                            Possible values:
	 *                            - `csv`: Comma-separated value
	 *                            - `ods`: OpenDocument Spreadsheet
	 *                            - `xlsx`: Excel Open XML Spreadsheet
	 * @param ?int $before (optional) Only submissions with a timestamp before this Unix timestamp, not with `fileFormat`. Defaults to `null`
	 * @param ?int $after (optional) Only submissions with a timestamp at or after this Unix timestamp, not with `fileFormat`. Defaults to `null`
	 * @param bool $technicalKeys (optional) With `fileFormat`, use the keys of questions and options (technical name or correlation ID) as column headers and choice values. Defaults to `false`
	 * @return DataResponse<Http::STATUS_OK, FormsSubmissions, array{}>|DataDownloadResponse<Http::STATUS_OK, 'text/csv'|'application/vnd.oasis.opendocument.spreadsheet'|'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', array{}>
	 * @throws OCSBadRequestException `fileFormat` combined with `before` or `after`, or `before` or `after` is negative or beyond 2147483647
	 * @throws OCSNotFoundException Could not find form
	 * @throws OCSForbiddenException The current user has no permission to get the results for this form
	 *
	 * 200: the submissions of the form
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'GET', url: '/api/v3/forms/{formId}/submissions')]
	public function getSubmissions(int $formId, ?string $query = null, ?int $limit = null, int $offset = 0, ?string $fileFormat = null, ?int $before = null, ?int $after = null, bool $technicalKeys = false): DataResponse|DataDownloadResponse {
		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_RESULTS);
		$permissions = $this->formsService->getPermissions($form);
		$canSeeAllSubmissions = in_array(Constants::PERMISSION_RESULTS, $permissions, true);

		if ($fileFormat !== null) {
			if (!$canSeeAllSubmissions) {
				throw new NoSuchFormException('The current user has no permission to get the results for this form', Http::STATUS_FORBIDDEN);
			}
			if ($before !== null || $after !== null) {
				throw new OCSBadRequestException('The file download contains all submissions and cannot be filtered by date');
			}

			$submissionsData = $this->submissionService->getSubmissionsData($form, $fileFormat, null, $technicalKeys);
			$fileName = $this->formsService->getFileName($form, $fileFormat);
			$this->auditLogger->log(Operation::ResultsDownloaded, 'Results of form %s were downloaded as %s', [
				'formId' => $form->getId(),
				'fileFormat' => $fileFormat,
			]);

			return new DataDownloadResponse($submissionsData, $fileName, Constants::SUPPORTED_EXPORT_FORMATS[$fileFormat]);
		}

		foreach (['before' => $before, 'after' => $after] as $name => $timestamp) {
			if ($timestamp !== null && ($timestamp < 0 || $timestamp > self::TIMESTAMP_MAX)) {
				throw new OCSBadRequestException($name . ' must be a Unix timestamp in seconds between 0 and ' . self::TIMESTAMP_MAX);
			}
		}

		// Cap user-supplied page size to avoid unbounded resource use
		if ($limit !== null) {
			$limit = max(1, min($limit, Constants::SUBMISSIONS_LIMIT_MAX));
		}

		// Load submissions and currently active questions
		if ($canSeeAllSubmissions) {
			$submissions = $this->submissionService->getSubmissions($formId, null, $query, $limit, $offset, $before, $after);
			$filteredSubmissionsCount = $this->submissionMapper->countSubmissions($formId, null, $query, $before, $after);
		} else {
			$userId = $this->currentUser->getUID();
			$submissions = $this->submissionService->getSubmissions($formId, $userId, $query, $limit, $offset, $before, $after);
			$filteredSubmissionsCount = $this->submissionMapper->countSubmissions($formId, $userId, $query, $before, $after);
		}
		$questions = $this->getResultsQuestions($formId, in_array(Constants::PERMISSION_EDIT, $permissions, true));
		$questionNames = array_column($questions, 'name', 'id');

		// Append Display Names
		$submissions = array_map(function (array $submission) use ($questionNames) {
			if (!empty($submission['answers'])) {
				$submission['answers'] = array_map(function (array $answer) use ($questionNames) {
					$name = $questionNames[$answer['questionId']] ?? null;
					if ($name) {
						$answer['questionName'] = $name;
					}
					return $answer;
				}, $submission['answers']);
			}

			$submission['userDisplayName'] = $this->getSubmissionDisplayName($submission['userId']);
			return $submission;
		}, $submissions);

		$response = [
			'submissions' => $submissions,
			'questions' => $questions,
			'filteredSubmissionsCount' => $filteredSubmissionsCount,
		];

		return new DataResponse($response);
	}

	/**
	 * Get the summary of the submissions of a given form: the answer totals per question
	 *
	 * Users without the `results` permission get the summary of their own submissions.
	 *
	 * @param int $formId of the form
	 * @return DataResponse<Http::STATUS_OK, FormsSummary, array{}>
	 * @throws OCSNotFoundException Could not find form
	 * @throws OCSForbiddenException The current user has no permission to get the results for this form
	 *
	 * 200: the summary of the submissions of the form
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'GET', url: '/api/v3/forms/{formId}/summary')]
	public function getSummary(int $formId): DataResponse {
		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_RESULTS);
		$canSeeAllSubmissions = in_array(Constants::PERMISSION_RESULTS, $this->formsService->getPermissions($form), true);
		$summary = $this->submissionService->getSummary($formId, $canSeeAllSubmissions ? null : $this->currentUser->getUID());

		return new DataResponse([
			'questions' => $this->getResultsQuestions($formId, $this->formsService->canEditForm($form)),
			'submissionsCount' => $summary['submissionsCount'],
			'summaries' => $summary['summaries'],
		]);
	}

	/**
	 * Get the summary of all submissions of a form through a public link share with the `results_summary` permission
	 *
	 * Contains the totals of choice, dropdown, linear scale, ranking and grid questions. The answers to the other
	 * questions only with the `results_responses` permission, and never those to file questions. All "Other" answers
	 * are counted together under the text `system-other-answer:`. Available once the form has opened, also after it
	 * has closed.
	 *
	 * @param int $formId of the form
	 * @param string $shareHash the token of the public link share
	 * @return DataResponse<Http::STATUS_OK, FormsSummary, array{}>|DataResponse<Http::STATUS_NOT_FOUND, list<empty>, array{}>
	 * @throws OCSForbiddenException This form is not yet taking answers
	 *
	 * 200: the summary of the submissions of the form
	 * 404: the form has no public link share with this token that shows the summary
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[NoCSRFRequired()]
	#[PublicPage()]
	#[BruteForceProtection(action: 'share')]
	#[UserRateLimit(limit: 60, period: 60)]
	#[AnonRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v3/forms/{formId}/summary/{shareHash}', requirements: ['shareHash' => Constants::PUBLIC_SHARE_HASH_REQUIREMENT])]
	public function getPublicSummary(int $formId, string $shareHash): DataResponse {
		try {
			$share = $this->formsService->getPublicResultsShare($formId, $shareHash);
		} catch (NoSuchFormException) {
			$response = new DataResponse([], Http::STATUS_NOT_FOUND);
			$response->throttle(['formId' => $formId]);
			return $response;
		}

		$questions = $this->getResultsQuestions($formId, false);
		$hiddenQuestionIds = $this->getPublicResultsHiddenQuestionIds($questions, $share);
		$questionIds = array_values(array_filter(array_column($questions, 'id'), static fn (int $id) => !isset($hiddenQuestionIds[$id])));
		$summary = $this->submissionService->getSummary($formId, null, $questionIds, true);
		$summaries = array_map(function (array $questionSummary): array {
			if (isset($questionSummary['votes'])) {
				$questionSummary['votes'] = array_map(function (array $vote): array {
					$vote['userDisplayName'] = $this->getSubmissionDisplayName($vote['userId'], true);
					$vote['userId'] = '';
					return $vote;
				}, $questionSummary['votes']);
			}
			return $questionSummary;
		}, $summary['summaries']);

		return new DataResponse([
			'questions' => $questions,
			'submissionsCount' => $summary['submissionsCount'],
			'summaries' => $summaries,
		]);
	}

	/**
	 * Get the submissions of a form through a public link share with the `results_responses` permission
	 *
	 * The submissions are sorted newest first and carry the display name of the respondent as in the results, but
	 * never the user id, also not for deleted users, and no answers to file questions. Available once the form has opened, also after it has closed.
	 *
	 * @param int $formId of the form
	 * @param string $shareHash the token of the public link share
	 * @param int $limit The maximum number of submissions to retrieve, from 1 to 1000. Defaults to `20`
	 * @param int $offset The offset for pagination. Defaults to `0`
	 * @return DataResponse<Http::STATUS_OK, FormsPublicSubmissions, array{}>|DataResponse<Http::STATUS_NOT_FOUND, list<empty>, array{}>
	 * @throws OCSForbiddenException This form is not yet taking answers
	 *
	 * 200: the submissions of the form
	 * 404: the form has no public link share with this token that shows the responses
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[NoCSRFRequired()]
	#[PublicPage()]
	#[BruteForceProtection(action: 'share')]
	#[UserRateLimit(limit: 60, period: 60)]
	#[AnonRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v3/forms/{formId}/responses/{shareHash}', requirements: ['shareHash' => Constants::PUBLIC_SHARE_HASH_REQUIREMENT])]
	public function getPublicSubmissions(int $formId, string $shareHash, int $limit = 20, int $offset = 0): DataResponse {
		try {
			$share = $this->formsService->getPublicResultsShare($formId, $shareHash);
			if (!in_array(Constants::PERMISSION_RESULTS_RESPONSES, $share->getPermissions(), true)) {
				throw new NoSuchFormException('The share does not show the responses');
			}
		} catch (NoSuchFormException) {
			$response = new DataResponse([], Http::STATUS_NOT_FOUND);
			$response->throttle(['formId' => $formId]);
			return $response;
		}

		$questions = $this->getResultsQuestions($formId, false);
		$hiddenQuestionIds = $this->getPublicResultsHiddenQuestionIds($questions, $share);
		$questionNames = array_column($questions, 'name', 'id');
		$limit = max(1, min($limit, Constants::SUBMISSIONS_LIMIT_MAX));

		$submissions = array_map(function (array $submission) use ($hiddenQuestionIds, $questionNames) {
			$answers = [];
			foreach ($submission['answers'] as $answer) {
				if (isset($hiddenQuestionIds[$answer['questionId']])) {
					continue;
				}
				$name = $questionNames[$answer['questionId']] ?? null;
				if ($name) {
					$answer['questionName'] = $name;
				}
				$answers[] = $answer;
			}

			return [
				'id' => $submission['id'],
				'formId' => $submission['formId'],
				'timestamp' => $submission['timestamp'],
				'answers' => $answers,
				'userDisplayName' => $this->getSubmissionDisplayName($submission['userId'], true),
			];
		}, $this->submissionService->getSubmissions($formId, null, null, $limit, $offset));

		return new DataResponse([
			'submissions' => $submissions,
			'questions' => $questions,
			'filteredSubmissionsCount' => $this->submissionMapper->countSubmissions($formId),
		]);
	}

	/**
	 * Get a specific submission
	 *
	 * @param int $formId of the form
	 * @param int $submissionId of the submission
	 * @return DataResponse<Http::STATUS_OK, FormsSubmission, array{}>
	 * @throws OCSBadRequestException Submission doesn't belong to given form
	 * @throws OCSNotFoundException Could not find form
	 * @throws OCSNotFoundException Submission doesn't exist
	 * @throws OCSForbiddenException The current user has no permission to get this submission
	 *
	 * 200: the submissions of the form
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'GET', url: '/api/v3/forms/{formId}/submissions/{submissionId}')]
	public function getSubmission(int $formId, int $submissionId): DataResponse|DataDownloadResponse {
		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_RESULTS);
		$permissions = $this->formsService->getPermissions($form);
		$canSeeAllSubmissions = in_array(Constants::PERMISSION_RESULTS, $permissions, true);

		$submission = $this->submissionService->getSubmission($submissionId);
		if ($submission === null) {
			throw new OCSNotFoundException('Submission doesn\'t exist');
		}

		if ($submission['formId'] !== $formId) {
			throw new OCSBadRequestException('Submission doesn\'t belong to given form');
		}

		if (!$canSeeAllSubmissions && $submission['userId'] !== $this->currentUser->getUID()) {
			throw new OCSForbiddenException('User is not allowed to see submission');
		}

		$submission['userDisplayName'] = $this->getSubmissionDisplayName($submission['userId']);

		return new DataResponse($submission);
	}

	/**
	 * Delete all submissions of a specified form, or only those older than a given time
	 *
	 * @param int $formId the form id
	 * @param ?int $before (optional) Only delete submissions with a timestamp before this Unix timestamp. Defaults to `null`, deleting all submissions
	 * @param ?int $after Not supported, a request with it is rejected with 400. Defaults to `null`
	 * @return DataResponse<Http::STATUS_OK, int, array{}>
	 * @throws OCSBadRequestException `before` is negative or lies in the future, or `after` is given
	 * @throws OCSNotFoundException Could not find form
	 * @throws OCSForbiddenException This form is not owned by the current user and user has no `results_delete` permission
	 *
	 * 200: the form id of the deleted submission
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'DELETE', url: '/api/v3/forms/{formId}/submissions')]
	public function deleteAllSubmissions(int $formId, ?int $before = null, ?int $after = null): DataResponse {
		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_RESULTS_DELETE);

		// Require explicit results_delete permission for bulk deletion.
		// canDeleteResults() also returns true for submitters with allowEditSubmissions,
		// but those users should only be able to delete their own submissions individually.
		if (!in_array(Constants::PERMISSION_RESULTS_DELETE, $this->formsService->getPermissions($form))) {
			$this->logger->debug('User lacks results_delete permission for bulk deletion');
			throw new OCSForbiddenException('No permission to delete all submissions');
		}

		if ($after !== null) {
			throw new OCSBadRequestException('after is not supported when deleting submissions, use before');
		}
		if ($before !== null && ($before < 0 || $before > time())) {
			throw new OCSBadRequestException('before must be a Unix timestamp in seconds that is not in the future');
		}

		$deleted = $this->submissionMapper->deleteByForm($form, $before);
		if ($before === null) {
			$this->auditLogger->log(Operation::SubmissionsDeletedAll, 'All submissions of form %s were deleted', [
				'formId' => $form->getId(),
			]);
		} else {
			$this->auditLogger->log(Operation::SubmissionsDeletedBefore, 'Submissions of form %s older than %s were deleted: %s', [
				'formId' => $form->getId(),
				'before' => $before,
				'count' => $deleted,
			]);
		}

		if ($before === null || $deleted > 0) {
			$this->formMapper->update($form);
			$this->queueLinkedFileSync($form);
		}

		return new DataResponse($formId);
	}

	/**
	 * Process a new submission
	 *
	 * The read-only answers of the public link share replace the submitted answers to these questions
	 *
	 * @param int $formId the form id
	 * @param array<string, list<string>> $answers [question_id => arrayOfString]
	 * @param string $shareHash public share-hash -> Necessary to submit on public link-shares.
	 * @return DataResponse<Http::STATUS_CREATED, null, array{}>
	 * @throws OCSBadRequestException At least one submitted answer is not valid
	 * @throws OCSForbiddenException Already submitted
	 * @throws OCSForbiddenException Not allowed to access this form
	 * @throws OCSForbiddenException This form is not yet taking answers
	 * @throws OCSForbiddenException This form is no longer taking answers
	 * @throws OCSForbiddenException The link has a read-only answer that is not valid anymore
	 * @throws OCSForbiddenException This form is not owned by the current user and user has no `results_delete` permission
	 * @throws OCSNotFoundException Could not find form
	 *
	 * 201: empty response
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[NoCSRFRequired()]
	#[PublicPage()]
	#[UserRateLimit(limit: 10, period: 60)]
	#[AnonRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v3/forms/{formId}/submissions')]
	public function newSubmission(int $formId, array $answers, string $shareHash = ''): DataResponse {
		$this->logger->debug('Inserting submission: formId: {formId}, answers: {answers}, shareHash: {shareHash}', [
			'formId' => $formId,
			'answers' => $answers,
			'shareHash' => $shareHash,
		]);

		$readOnlyAnswers = $this->formsService->getReadOnlyAnswers($formId, $shareHash);
		$form = $this->formsService->loadFormForSubmission($formId, $shareHash);

		$questions = $this->formsService->getQuestions($formId);
		if ($this->submissionService->getInvalidReadOnlyAnswers($questions, $readOnlyAnswers, $formId) !== []) {
			throw new OCSForbiddenException('This form is not available through this link');
		}
		$answers = array_intersect_key($readOnlyAnswers, array_flip(array_column($questions, 'id'))) + $answers;

		try {
			// Is the submission valid
			$answers = $this->submissionService->validateSubmission($questions, $answers, $form);
		} catch (\InvalidArgumentException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}

		// Create Submission
		$submission = new Submission();
		$submission->setFormId($formId);
		$submission->setTimestamp(time());

		// If not logged in, anonymous, or embedded use anonID
		if (!$this->currentUser || $form->getIsAnonymous()) {
			$anonID = 'anon-user-' . hash('md5', strval(time() + random_int(0, mt_getrandmax())));
			$submission->setUserId($anonID);
		} else {
			$submission->setUserId($this->currentUser->getUID());
		}

		// Does the user have permissions to submit
		// This is done right before insert so we minimize race conditions for submitting on unique-submission forms
		if (!$this->formsService->canSubmit($form)) {
			throw new OCSForbiddenException('Already submitted');
		}

		// Check if max submissions limit is reached
		$maxSubmissions = $form->getMaxSubmissions();
		if ($maxSubmissions > 0 && $this->formsService->hasReachedMaxSubmissions($form, $this->submissionMapper->countSubmissions($formId))) {
			throw new OCSForbiddenException('Maximum number of submissions reached');
		}

		// Insert new submission
		$this->submissionMapper->insert($submission);

		// Ensure the form is unique if needed.
		// If we can not submit anymore then the submission must be unique
		if (!$this->formsService->canSubmit($form) && $this->submissionMapper->hasMultipleFormSubmissionsByUser($form, $submission->getUserId())) {
			$this->submissionMapper->delete($submission);
			throw new OCSForbiddenException('Already submitted');
		}

		if ($maxSubmissions > 0 && $this->submissionMapper->countSubmissionsUpTo($formId, $submission->getId()) > $maxSubmissions) {
			$this->submissionMapper->delete($submission);
			throw new OCSForbiddenException('Maximum number of submissions reached');
		}

		try {
			// Process Answers
			foreach ($answers as $questionId => $answerArray) {
				// Search corresponding Question, skip processing if not found
				$questionIndex = array_search($questionId, array_column($questions, 'id'));
				if ($questionIndex === false) {
					continue;
				}

				$this->storeAnswersForQuestion($form, $submission->getId(), $questions[$questionIndex], $answerArray);
			}

			// Two people can both pass the earlier check and take the last yes. Count again and drop this submission if a slot is over its limit.
			$this->submissionService->enforceDatePollSlotLimit($questions, $submission->getId());
		} catch (\InvalidArgumentException $e) {
			$this->submissionMapper->deleteById($form, $submission->getId());
			throw new OCSBadRequestException($e->getMessage());
		} catch (\Throwable $e) {
			$this->submissionMapper->deleteById($form, $submission->getId());
			throw $e;
		}

		$this->formMapper->update($form);

		//Create Activity
		$this->formsService->notifyNewSubmission($form, $submission, $this->submissionService->getKeyedAnswers($form->getId(), $submission->getId()));

		$this->queueLinkedFileSync($form);

		return new DataResponse(null, Http::STATUS_CREATED);
	}

	/**
	 * Update an existing submission
	 *
	 * @param int $formId the form id
	 * @param int $submissionId the submission id
	 * @param array<string, list<string>> $answers [question_id => arrayOfString]
	 * @return DataResponse<Http::STATUS_OK, int, array{}>
	 * @throws OCSBadRequestException Can only update submission if allowEditSubmissions is set and the answers are valid
	 * @throws OCSForbiddenException This form is not yet taking answers
	 * @throws OCSForbiddenException Can only update your own submission
	 *
	 * 200: the id of the updated submission
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[NoCSRFRequired()]
	#[PublicPage()]
	#[UserRateLimit(limit: 10, period: 60)]
	#[AnonRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'PUT', url: '/api/v3/forms/{formId}/submissions/{submissionId}')]
	public function updateSubmission(int $formId, int $submissionId, array $answers): DataResponse {
		$this->logger->debug('Updating submission: formId: {formId}, answers: {answers}', [
			'formId' => $formId,
			'answers' => $answers,
		]);

		// submissions can't be updated on public shares, so passing empty shareHash
		$form = $this->formsService->loadFormForSubmission($formId, '');

		if (!$this->formsService->canDeleteResults($form)) {
			throw new OCSForbiddenException('You\'re not allowed to edit this submission');
		}

		try {
			$submission = $this->submissionMapper->findById($submissionId);
		} catch (DoesNotExistException) {
			throw new OCSBadRequestException('Submission doesn\'t exist');
		}

		if ($formId !== $submission->getFormId()) {
			throw new OCSBadRequestException('Submission doesn\'t belong to given form');
		}

		if (
			!in_array(Constants::PERMISSION_RESULTS_DELETE, $this->formsService->getPermissions($form))
			&& $this->currentUser->getUID() !== $submission->getUserId()
		) {
			throw new OCSForbiddenException('You can only update your own submission!');
		}

		$questions = $this->formsService->getQuestions($formId);
		try {
			// Is the submission valid. Exclude this submission so its current yes votes are not counted twice.
			$answers = $this->submissionService->validateSubmission($questions, $answers, $form, $submissionId);
		} catch (\InvalidArgumentException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}

		$previousAnswers = $this->answerMapper->findBySubmission($submissionId);
		$previousTimestamp = $submission->getTimestamp();

		$submission->setTimestamp(time());
		$this->submissionMapper->update($submission);

		// Delete current answers
		$this->answerMapper->deleteBySubmission($submissionId);

		try {
			// Process Answers
			foreach ($answers as $questionId => $answerArray) {
				// Search corresponding Question, skip processing if not found
				$questionIndex = array_search($questionId, array_column($questions, 'id'));
				if ($questionIndex === false) {
					continue;
				}

				$question = $questions[$questionIndex];

				$this->storeAnswersForQuestion($form, $submission->getId(), $question, $answerArray);
			}

			// The same second count applies when a submission is edited. Put the previous answers back if a slot is over its limit.
			$this->submissionService->enforceDatePollSlotLimit($questions, $submission->getId());
		} catch (\InvalidArgumentException $e) {
			$this->restoreAnswers($submission, $previousAnswers, $previousTimestamp);
			throw new OCSBadRequestException($e->getMessage());
		} catch (\Throwable $e) {
			$this->restoreAnswers($submission, $previousAnswers, $previousTimestamp);
			throw $e;
		}

		$this->auditLogger->log(Operation::SubmissionUpdated, 'Submission %s of form %s by "%s" was updated', [
			'submissionId' => $submissionId,
			'formId' => $form->getId(),
			'submissionUserId' => $submission->getUserId(),
		]);

		$this->formMapper->update($form);

		//Create Activity
		$this->formsService->notifyNewSubmission($form, $submission, $this->submissionService->getKeyedAnswers($form->getId(), $submission->getId()));

		$this->queueLinkedFileSync($form);

		return new DataResponse($submissionId);
	}

	/**
	 * Delete a specific submission
	 *
	 * @param int $formId the form id
	 * @param int $submissionId the submission id
	 * @return DataResponse<Http::STATUS_OK, int, array{}>
	 * @throws OCSBadRequestException Submission doesn't belong to given form
	 * @throws OCSNotFoundException Could not find form or submission
	 * @throws OCSForbiddenException This form is not owned by the current user and user has no `results_delete` permission
	 *
	 * 200: the id of the deleted submission
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'DELETE', url: '/api/v3/forms/{formId}/submissions/{submissionId}')]
	public function deleteSubmission(int $formId, int $submissionId): DataResponse {
		$this->logger->debug('Delete Submission: {submissionId}', [
			'submissionId' => $submissionId,
		]);

		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_RESULTS_DELETE);
		try {
			$submission = $this->submissionMapper->findById($submissionId);
		} catch (IMapperException) {
			$this->logger->debug('Could not find submission');
			throw new OCSNotFoundException('Could not find submission');
		}

		if ($formId !== $submission->getFormId()) {
			$this->logger->debug('Submission doesn\'t belong to given form');
			throw new OCSBadRequestException('Submission doesn\'t belong to given form');
		}

		if (
			!in_array(Constants::PERMISSION_RESULTS_DELETE, $this->formsService->getPermissions($form))
			&& $this->currentUser->getUID() !== $submission->getUserId()
		) {
			throw new OCSForbiddenException('Can only delete your own submissions');
		}

		// Delete submission (incl. Answers)
		$this->submissionMapper->deleteById($form, $submissionId);
		$this->formMapper->update($form);
		$this->auditLogger->log(Operation::SubmissionDeleted, 'Submission %s of form %s by "%s" was deleted', [
			'submissionId' => $submissionId,
			'formId' => $form->getId(),
			'submissionUserId' => $submission->getUserId(),
		]);

		$this->queueLinkedFileSync($form);

		return new DataResponse($submissionId);
	}

	/**
	 * Export Submissions to the Cloud
	 *
	 * @param int $formId of the form
	 * @param ?string $path The Cloud-Path to export to, or `null` to update the linked file with the format and keys it is linked with
	 * @param string $fileFormat File format used for export
	 * @param bool $technicalKeys Use the keys of questions and options (technical name or correlation ID) as column headers and choice values
	 * @return DataResponse<Http::STATUS_OK, string, array{}>
	 * @throws OCSForbiddenException The current user has no permission to get the results for this form
	 * @throws OCSNotFoundException Could not find form or the file linked to it
	 *
	 * 200: the file name used for storing the submissions
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[ApiRoute(verb: 'POST', url: '/api/v3/forms/{formId}/submissions/export')]
	public function exportSubmissionsToCloud(int $formId, ?string $path = null, string $fileFormat = Constants::DEFAULT_FILE_FORMAT, bool $technicalKeys = false) {
		$form = $this->formsService->getFormIfAllowed($formId, Constants::PERMISSION_RESULTS);

		// canSeeResults() (used by getFormIfAllowed) also accepts submitters;
		// exporting every submission needs the strict PERMISSION_RESULTS grant.
		$permissions = $this->formsService->getPermissions($form);
		if (!in_array(Constants::PERMISSION_RESULTS, $permissions, true)) {
			throw new OCSForbiddenException($this->l10n->t('The current user has no permission to get the results for this form'));
		}

		if ($path === null) {
			try {
				$file = $this->submissionService->writeLinkedFile($form);
			} catch (NotFoundException) {
				throw new OCSNotFoundException('Could not find the linked file');
			}
			$fileFormat = (string)$form->getFileFormat();
		} else {
			$file = $this->submissionService->writeFileToCloud($form, $path, $fileFormat, null, $technicalKeys);
		}
		$this->auditLogger->log(Operation::ResultsExported, 'Results of form %s were exported to file %s', [
			'formId' => $form->getId(),
			'fileId' => $file->getId(),
			'fileName' => $file->getName(),
			'fileFormat' => $fileFormat,
		]);

		return new DataResponse($file->getName());
	}

	/**
	 * Uploads a temporary files to the server during form filling
	 *
	 * @param int $formId id of the form
	 * @param int $questionId id of the question
	 * @param string $shareHash hash of the form share
	 * @return DataResponse<Http::STATUS_OK, list<FormsUploadedFile>, array{}>
	 * @throws OCSBadRequestException No files provided
	 * @throws OCSBadRequestException Question doesn't belong to the given form
	 * @throws OCSBadRequestException Wrong question type
	 * @throws OCSBadRequestException Invalid file provided
	 * @throws OCSBadRequestException Failed to upload the file
	 * @throws OCSBadRequestException File size exceeds the maximum allowed size
	 * @throws OCSBadRequestException File type is not allowed
	 * @throws OCSForbiddenException This form is not yet taking answers
	 * @throws OCSForbiddenException Already submitted
	 * @throws OCSNotFoundException Could not find question
	 *
	 * 200: the file id and name of the uploaded file
	 */
	#[CORS()]
	#[PublicPage()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'form')]
	#[UserRateLimit(limit: 30, period: 60)]
	#[AnonRateLimit(limit: 180, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v3/forms/{formId}/submissions/files/{questionId}')]
	public function uploadFiles(int $formId, int $questionId, string $shareHash = ''): DataResponse {
		$this->logger->debug('Uploading files for formId: {formId}, questionId: {questionId}', [
			'formId' => $formId,
			'questionId' => $questionId
		]);

		$uploadedFiles = [];
		foreach ($this->request->getUploadedFile('files') as $key => $files) {
			foreach ($files as $i => $value) {
				$uploadedFiles[$i][$key] = $value;
			}
		}

		if (!count($uploadedFiles)) {
			throw new OCSBadRequestException('No files provided');
		}

		$form = $this->formsService->loadFormForSubmission($formId, $shareHash);

		if (!$this->formsService->canSubmit($form)) {
			throw new OCSForbiddenException('Already submitted');
		}

		try {
			$question = $this->questionMapper->findById($questionId);
		} catch (IMapperException) {
			$this->logger->debug('Could not find question with id {questionId}', [
				'questionId' => $questionId
			]);
			throw new OCSNotFoundException('Could not find question');
		}

		if ($formId !== $question->getFormId()) {
			$this->logger->debug('Question doesn\'t belong to the given form');
			throw new OCSBadRequestException('Question doesn\'t belong to the given form');
		}

		if ($question->getType() !== Constants::ANSWER_TYPE_FILE) {
			$this->logger->debug('Question {questionId} is no file question', ['questionId' => $questionId]);
			throw new OCSBadRequestException('Wrong question type');
		}

		$path = $this->formsService->getTemporaryUploadedFilePath($form, $question);

		$response = [];
		foreach ($uploadedFiles as $uploadedFile) {
			$error = $uploadedFile['error'] ?? 0;
			if ($error !== UPLOAD_ERR_OK) {
				$this->logger->error(
					'Failed to get the uploaded file. PHP file upload error code: ' . $error,
					['file_name' => $uploadedFile['name']]
				);

				throw new OCSBadRequestException(sprintf('Failed to upload the file "%s".', $uploadedFile['name']));
			}

			if (!is_uploaded_file($uploadedFile['tmp_name'])) {
				throw new OCSBadRequestException('Invalid file provided');
			}

			$extraSettings = $question->getExtraSettings();
			if (($extraSettings['maxFileSize'] ?? 0) > 0 && $uploadedFile['size'] > $extraSettings['maxFileSize']) {
				throw new OCSBadRequestException(sprintf('File size exceeds the maximum allowed size of %s bytes.', $extraSettings['maxFileSize']));
			}

			if (!empty($extraSettings['allowedFileTypes']) || !empty($extraSettings['allowedFileExtensions'])) {
				$mimeType = $this->mimeTypeDetector->detectContent($uploadedFile['tmp_name']);
				$aliases = $this->mimeTypeDetector->getAllAliases();

				$valid = false;
				foreach ($extraSettings['allowedFileTypes'] ?? [] as $allowedFileType) {
					if (str_starts_with($mimeType, $allowedFileType) || str_starts_with($aliases[$mimeType] ?? '', $allowedFileType)) {
						$valid = true;
						break;
					}
				}

				if (!$valid && !empty($extraSettings['allowedFileExtensions'])) {
					$mimeTypesPerExtension = $this->mimeTypeDetector->getAllMappings();
					foreach ($extraSettings['allowedFileExtensions'] as $allowedFileExtension) {
						if (
							isset($mimeTypesPerExtension[$allowedFileExtension])
							&& in_array($mimeType, $mimeTypesPerExtension[$allowedFileExtension])
						) {
							$valid = true;
							break;
						}
					}
				}

				if (!$valid) {
					throw new OCSBadRequestException(sprintf(
						'File type is not allowed. Allowed file types: %s',
						implode(', ', array_merge($extraSettings['allowedFileTypes'] ?? [], $extraSettings['allowedFileExtensions'] ?? []))
					));
				}
			}

			$folder = $this->getUploadFolder($form, $path);
			$folder->getStorage()->verifyPath($path, $uploadedFile['name']);
			$freeSpace = $folder->getFreeSpace();
			if ($freeSpace >= 0 && $uploadedFile['size'] > $freeSpace) {
				throw new OCSBadRequestException(sprintf('Not enough free space to store the file "%s".', $uploadedFile['name']));
			}
			$fileName = $folder->getNonExistingName($uploadedFile['name']);
			$file = $folder->newFile($fileName, file_get_contents($uploadedFile['tmp_name']));

			$uploadToken = $this->secureRandom->generate(32, ISecureRandom::CHAR_ALPHANUMERIC);
			$uploadedFileEntity = new UploadedFile();
			$uploadedFileEntity->setFormId($formId);
			$uploadedFileEntity->setQuestionId($questionId);
			$uploadedFileEntity->setUploadToken($uploadToken);
			$uploadedFileEntity->setOriginalFileName($fileName);
			$uploadedFileEntity->setFileId($file->getId());
			$uploadedFileEntity->setCreated(time());
			$this->uploadedFileMapper->insert($uploadedFileEntity);

			$response[] = [
				'uploadedFileId' => $uploadedFileEntity->getId(),
				'fileName' => $fileName,
				'uploadToken' => $uploadToken,
			];
		}

		return new DataResponse($response);
	}

	// private functions

	/**
	 * Get the folder at the given path in the storage folder of the form, creating it if needed
	 *
	 * @throws OCSBadRequestException if files cannot be stored there
	 */
	private function getUploadFolder(Form $form, string $path): Folder {
		try {
			return $this->filePathHelper->getUploadFolder($form, $path);
		} catch (NotFoundException|NotPermittedException $e) {
			$this->logger->warning('Cannot store files of form {formId} in {path}', [
				'formId' => $form->getId(),
				'path' => $path,
				'exception' => $e,
			]);
			throw new OCSBadRequestException('Files cannot be stored for this form at the moment.');
		}
	}

	/**
	 * Get the folder for the files of an answer, and share the folder of a team form with everyone who sees its results when the first file is stored
	 *
	 * @throws OCSBadRequestException if files cannot be stored there
	 */
	private function getAnswerFolder(Form $form, string $path): Folder {
		$isFirst = $this->filePathHelper->lacksTeamUploadFolder($form);
		$folder = $this->getUploadFolder($form, $path);
		if ($isFirst) {
			$this->uploadedFilesShareService->addAllForForm($form);
		}
		return $folder;
	}

	/**
	 * The response headers reporting what the server changed beyond the request, readable by cross-origin clients as well:
	 * `X-Forms-Adjusted` is a structured field dictionary (RFC 8941), here with `removed-jumps` listing the questions whose jumps were removed,
	 * or with `removed-jumps` alone, a boolean, when they are more than 100
	 *
	 * @param list<int> $questionIds the ids of the questions whose jumps were removed
	 * @return array{X-Forms-Adjusted?: string, Access-Control-Expose-Headers?: string} no headers when nothing was adjusted
	 */
	private static function getRemovedJumpsHeaders(array $questionIds): array {
		return self::getAdjustedHeaders(['removed-jumps' => $questionIds]);
	}

	/**
	 * The response headers reporting what the server changed beyond the request, readable by cross-origin clients as well:
	 * `X-Forms-Adjusted` is a structured field dictionary (RFC 8941) with one member per kind of change listing the questions it
	 * concerns, or the member alone, a boolean, when they are more than 100
	 *
	 * @param array<string, list<int>> $adjustments the ids of the questions per kind of change, such as `removed-jumps`
	 * @return array{X-Forms-Adjusted?: string, Access-Control-Expose-Headers?: string} no headers when nothing was adjusted
	 */
	private static function getAdjustedHeaders(array $adjustments): array {
		$members = [];
		foreach ($adjustments as $key => $questionIds) {
			if ($questionIds !== []) {
				$members[] = count($questionIds) > 100 ? $key : $key . '=(' . implode(' ', $questionIds) . ')';
			}
		}
		if ($members === []) {
			return [];
		}
		return [
			'X-Forms-Adjusted' => implode(', ', $members),
			'Access-Control-Expose-Headers' => 'X-Forms-Adjusted',
		];
	}

	/**
	 * Replace the answers of a submission with the given previous answers and reset its timestamp
	 *
	 * @param Submission $submission the submission
	 * @param Answer[] $previousAnswers the answers to put back
	 * @param int $previousTimestamp the timestamp to put back
	 */
	private function restoreAnswers(Submission $submission, array $previousAnswers, int $previousTimestamp): void {
		$this->answerMapper->deleteBySubmission($submission->getId());
		foreach ($previousAnswers as $previous) {
			$answer = new Answer();
			$answer->setSubmissionId($submission->getId());
			$answer->setQuestionId($previous->getQuestionId());
			$answer->setFileId($previous->getFileId());
			$answer->setText($previous->getText());
			$answer->setOptionId($previous->getOptionId());
			$this->answerMapper->insert($answer);
		}
		$submission->setTimestamp($previousTimestamp);
		$this->submissionMapper->update($submission);
	}

	/**
	 * Insert answers for a question
	 *
	 * @param Form $form
	 * @param int $submissionId
	 * @param array $question
	 * @param string[]|array<array{uploadedFileId: string, fileName?: string, uploadToken: string}> $answerArray
	 */
	private function storeAnswersForQuestion(Form $form, $submissionId, array $question, array $answerArray): void {
		if ($question['type'] === Constants::ANSWER_TYPE_GRID || $question['type'] === Constants::ANSWER_TYPE_RANKING || $question['type'] === Constants::ANSWER_TYPE_DATEPOLL) {
			if (!$answerArray) {
				return;
			}

			$answerEntity = new Answer();
			$answerEntity->setSubmissionId($submissionId);
			$answerEntity->setQuestionId($question['id']);

			$answerText = json_encode($answerArray);
			$answerEntity->setText($answerText);
			$this->answerMapper->insert($answerEntity);

			return;
		}

		foreach ($answerArray as $answer) {
			$answerEntity = new Answer();
			$answerEntity->setSubmissionId($submissionId);
			$answerEntity->setQuestionId($question['id']);

			$answerText = '';
			$uploadedFile = null;
			// Are we using answer ids as values
			if (in_array($question['type'], Constants::ANSWER_TYPES_PREDEFINED) && $question['type'] !== Constants::ANSWER_TYPE_LINEARSCALE) {
				// Search corresponding option, skip processing if not found
				$optionIndex = array_search($answer, array_column($question['options'], 'id'));
				if ($optionIndex !== false) {
					$answerText = $question['options'][$optionIndex]['text'];
					$answerEntity->setOptionId($question['options'][$optionIndex]['id']);
				} elseif (SubmissionService::isOtherAnswer($question, $answer)) {
					$answerText = substr($answer, strlen(Constants::QUESTION_EXTRASETTINGS_OTHER_PREFIX));
				}
			} elseif ($question['type'] === Constants::ANSWER_TYPE_FILE) {
				$uploadedFile = $this->uploadedFileMapper->getForSubmission(
					(int)$answer['uploadedFileId'],
					$form->getId(),
					$question['id'],
					$answer['uploadToken'] ?? '',
				);
				$answerEntity->setFileId($uploadedFile->getFileId());

				$path = $this->formsService->getUploadedFilePath($form, $submissionId, $question['id'], $question['name'], $question['text']);

				$folder = $this->getAnswerFolder($form, $path);
				$file = $this->filePathHelper->findUploadedFile($form, $uploadedFile->getFileId()) ?? throw new NotFoundException('The uploaded file does not exist any more');
				$name = $folder->getNonExistingName($file->getName());
				$file->move($folder->getPath() . '/' . $name);

				$answerText = $name;
			} else {
				$answerText = $answer; // Not a multiple-question, answerText is given answer
			}

			if ($answerText === '') {
				continue;
			}

			$answerEntity->setText($answerText);
			$this->answerMapper->insert($answerEntity);
			if ($uploadedFile) {
				$this->uploadedFileMapper->delete($uploadedFile);
			}
		}
	}

	/**
	 * Schedule a background job to re-export submissions into the linked file,
	 * if the form is linked to one.
	 */
	private function queueLinkedFileSync(Form $form): void {
		if ($form->getFileId() !== null) {
			$this->jobList->add(SyncSubmissionsWithLinkedFileJob::class, ['form_id' => $form->getId()]);
		}
	}

	/**
	 * Maps the given keys onto the allowed key names and rejects all other keys
	 *
	 * @param list<string> $allowedKeys
	 * @param class-string $entityClass
	 * @throws OCSForbiddenException on the first key that is not allowed
	 * @throws OCSBadRequestException if several keys map onto the same name
	 */
	private function normalizeKeys(array $keyValuePairs, array $allowedKeys, string $entityClass): array {
		$normalized = [];
		foreach ($keyValuePairs as $key => $value) {
			$key = (string)$key;
			$name = null;
			foreach ($allowedKeys as $allowedKey) {
				if ($key === $allowedKey
					|| (property_exists($entityClass, $allowedKey) && lcfirst($key) === $allowedKey)
					|| (method_exists($entityClass, 'set' . ucfirst($allowedKey)) && strcasecmp($key, $allowedKey) === 0)) {
					$name = $allowedKey;
					break;
				}
			}
			if ($name === null) {
				$key = mb_substr($key, 0, 100);
				$this->logger->info('Not allowed to update {key}', ['key' => $key]);
				throw new OCSForbiddenException('Not allowed to update ' . $key);
			}
			if (array_key_exists($name, $normalized)) {
				throw new OCSBadRequestException('Duplicate key ' . $name);
			}
			$normalized[$name] = $value;
		}
		return $normalized;
	}
	/**
	 * Throws if forbidden keys are present in update
	 */
	private function checkForbiddenKeys(array $keyValuePairs): void {
		$forbiddenKeys = [
			'id', 'hash', 'ownerId', 'teamId', 'created', 'lastUpdated', 'lockedBy', 'lockedUntil', 'accessEnum'
		];
		foreach ($forbiddenKeys as $key) {
			if (array_key_exists($key, $keyValuePairs)) {
				$this->logger->info("Not allowed to update {$key}");
				throw new OCSForbiddenException("Not allowed to update {$key}");
			}
		}
	}

	/**
	 * Throws if the opening or expiration date is not a timestamp or the form would not open before it expires.
	 * Numeric strings are converted to integers.
	 *
	 * @param array<string, mixed> $keyValuePairs
	 */
	private function checkDatesUpdate(Form $form, array &$keyValuePairs): void {
		if (!array_key_exists('opens', $keyValuePairs) && !array_key_exists('expires', $keyValuePairs)) {
			return;
		}

		foreach (['opens' => 'opening', 'expires' => 'expiration'] as $key => $name) {
			if (!array_key_exists($key, $keyValuePairs)) {
				continue;
			}

			$value = $keyValuePairs[$key];
			if (is_string($value) && ctype_digit($value)) {
				$value = (int)$value;
			}
			if (!is_int($value) || $value < 0 || ($key === 'expires' && $value > Constants::MAX_INTEGER)) {
				$this->logger->info("Invalid {$name} date");
				throw new OCSBadRequestException("Invalid {$name} date");
			}
			$keyValuePairs[$key] = $value;
		}

		$opens = $keyValuePairs['opens'] ?? (int)$form->getOpens();
		$expires = $keyValuePairs['expires'] ?? (int)$form->getExpires();
		if (!FormsService::areFormDatesValid($opens, $expires)) {
			$this->logger->info('Opening date must be before expiration date');
			throw new OCSBadRequestException('Opening date must be before expiration date');
		}
	}

	/**
	 * Throws if fileId is present in update
	 */
	private function checkFileIdUpdate(array $keyValuePairs): void {
		if (isset($keyValuePairs['fileId'])) {
			$this->logger->info('Not allowed to update fileId');
			throw new OCSForbiddenException('Not allowed to update fileId');
		}
	}

	/**
	 * Throws if the form belongs to a team without a team folder and the question takes files
	 */
	private function checkQuestionTypeOfTeam(Form $form, string $type): void {
		if ($type === Constants::ANSWER_TYPE_FILE && !$this->filePathHelper->hasStorage($form)) {
			$this->logger->debug('The team of the form has no team folder to store files in');
			throw new OCSForbiddenException($this->l10n->t('File questions need a team folder'));
		}
	}

	/**
	 * Throws if the form belongs to a team and the results file would not be in its team folder
	 *
	 * @param string $path the path of the file or its folder in the files of the current user; for a file of another format, its folder is used
	 */
	private function checkLinkedFileOfTeam(Form $form, string $currentUserId, string $path, string $fileFormat): void {
		if ($form->getTeamId() === null) {
			return;
		}
		try {
			$node = $this->rootFolder->getUserFolder($currentUserId)->get($path);
		} catch (NotFoundException) {
			throw new OCSNotFoundException('Could not find the file');
		}
		if ($node instanceof File && $node->getExtension() !== $fileFormat) {
			$node = $node->getParent();
		}
		if (!$this->filePathHelper->isInStorage($form, $node->getId())) {
			$this->logger->debug('The results file of a team form must be in the team folder');
			throw new OCSForbiddenException($this->l10n->t('The results file must be in the team folder'));
		}
	}

	/**
	 * Throws if the form belongs to a team and the media is shared from outside its team folder
	 */
	private function checkMediaOfTeam(Form $form, ?string $url, ?string $storedUrl): void {
		if (!$this->mediaService->isAllowedOnForm($form, $url, $storedUrl)) {
			$this->logger->debug('The media of a team form must be in the team folder');
			throw new OCSForbiddenException($this->l10n->t('The media must be in the team folder'));
		}
	}

	/**
	 * Throws if a results file should be linked but the user lacks the strict results permission
	 */
	private function checkFileLinkPermission(Form $form, array $keyValuePairs): void {
		if (!isset($keyValuePairs['path']) || !isset($keyValuePairs['fileFormat'])) {
			return;
		}

		// canSeeResults() also accepts submitters; exporting every submission
		// needs the strict PERMISSION_RESULTS grant (same as exportSubmissionsToCloud).
		$permissions = $this->formsService->getPermissions($form);
		if (!in_array(Constants::PERMISSION_RESULTS, $permissions, true)) {
			$this->logger->info('Not allowed to link a results file without results permission');
			throw new OCSForbiddenException($this->l10n->t('The current user has no permission to get the results for this form'));
		}
	}

	/**
	 * Throws if access keys are being updated when not allowed
	 *
	 * Only the owner can change the access of a form; other users may only send it unchanged.
	 */
	private function checkAccessUpdate(Form $form, string $currentUserId, array $keyValuePairs): void {
		if (isset($keyValuePairs['access'])) {
			$showAll = $keyValuePairs['access']['showToAllUsers'] ?? false;
			$permitAll = $keyValuePairs['access']['permitAllUsers'] ?? false;
			if (!$this->formsService->isFormOwner($form, $currentUserId)) {
				$requested = clone $form;
				$requested->setAccess(['permitAllUsers' => (bool)$permitAll, 'showToAllUsers' => (bool)$showAll]);
				if ($requested->getAccessEnum() !== (int)$form->getAccessEnum()) {
					$this->logger->info('Only the form owner can change the access of the form');
					throw new OCSForbiddenException($this->l10n->t('Only the form owner can change the access of the form'));
				}
			}
			if (($showAll && !$this->configService->getAllowShowToAll())
				|| ($permitAll && !$this->configService->getAllowPermitAll())) {
				$this->logger->info('Not allowed to update showToAllUsers or permitAllUsers');
				throw new OCSForbiddenException();
			}
		}
	}

	/**
	 * Checks a change of the form state and rejects changes to archived forms
	 *
	 * Only the owner can archive a form or change the state of an archived form.
	 * Other than that, an archived form only accepts an owner transfer, a move into or out of a team, a lock change
	 * and linking or unlinking its results file.
	 *
	 * @throws OCSBadRequestException if the state is not a valid form state
	 * @throws OCSForbiddenException if the change is not allowed
	 */
	private function checkArchivePermission(Form $form, string $currentUserId, array $keyValuePairs): void {
		$isArchived = $this->formsService->isFormArchived($form);

		if (!array_key_exists('state', $keyValuePairs)) {
			if ($isArchived && array_diff(array_keys($keyValuePairs), ['ownerId', 'teamId', 'lockedUntil', 'path', 'fileId', 'fileFormat', 'fileTechnicalKeys']) !== []) {
				$this->logger->debug('This form is archived and can not be modified');
				throw new OCSForbiddenException($this->l10n->t('This form is archived and can not be modified'));
			}
			return;
		}

		$isOwner = $this->formsService->isFormOwner($form, $currentUserId);

		// If the request contains 'state' it must be the only key
		if (count($keyValuePairs) !== 1) {
			$this->logger->debug('State may only be changed on its own');
			throw new OCSForbiddenException('State may only be changed on its own');
		}

		$state = $keyValuePairs['state'];
		if (!in_array($state, [Constants::FORM_STATE_ACTIVE, Constants::FORM_STATE_CLOSED, Constants::FORM_STATE_ARCHIVED], true)) {
			$this->logger->debug('Invalid state');
			throw new OCSBadRequestException('Invalid state');
		}

		if ($state === Constants::FORM_STATE_ARCHIVED && !$isArchived && !$isOwner) {
			// Trying to archive
			$this->logger->debug('Only the form owner can archive the form, and only if it is not already archived');
			throw new OCSForbiddenException($this->l10n->t('Only the form owner can archive the form, and only if it is not already archived'));
		} elseif ($isArchived && !$isOwner) {
			// Trying to unarchive
			$this->logger->debug('Only the form owner can unarchive the form, and only if it is currently archived');
			throw new OCSForbiddenException($this->l10n->t('Only the form owner can unarchive the form, and only if it is currently archived'));
		}
	}
	private function isLockingRequest(array $keyValuePairs): bool {
		return count($keyValuePairs) === 1
			&& array_key_exists('lockedUntil', $keyValuePairs)
			&& $keyValuePairs['lockedUntil'] === 0;
	}

	private function isUnlockingRequest(array $keyValuePairs): bool {
		return count($keyValuePairs) === 1
			&& array_key_exists('lockedUntil', $keyValuePairs)
			&& is_null($keyValuePairs['lockedUntil']);
	}

	private function isTeamChangeRequest(array $keyValuePairs): bool {
		return count($keyValuePairs) === 1 && array_key_exists('teamId', $keyValuePairs);
	}

	/**
	 * Move a form into a team, or out of its team to the current user
	 *
	 * @param mixed $teamId id of the team, null for the current user
	 * @param bool $acceptFileLoss whether the form is also moved if it loses its files
	 * @return DataResponse<Http::STATUS_OK, int, array{}>
	 */
	private function handleTeamChange(Form $form, string $currentUserId, mixed $teamId, bool $acceptFileLoss): DataResponse {
		if (!$this->formsService->isFormOwner($form, $currentUserId)) {
			$this->logger->debug('Only the form owner can move the form to or from a team');
			throw new OCSForbiddenException($this->l10n->t('Only the form owner can move the form to or from a team'));
		}
		if ($teamId !== null && !is_string($teamId)) {
			throw new OCSBadRequestException('Invalid teamId');
		}
		if ($teamId === $form->getTeamId()) {
			return new DataResponse($form->getId());
		}
		if ($teamId === null) {
			$this->teamFormsService->moveToUser($form, $currentUserId, $acceptFileLoss);
		} else {
			$this->teamFormsService->moveToTeam($form, $teamId, $currentUserId, $acceptFileLoss);
		}
		return new DataResponse($form->getId());
	}

	/**
	 * @param ?int $sourceFormId id of the form it is a copy of
	 */
	private function logFormCreated(Form $form, string $message, ?int $sourceFormId = null): void {
		$this->auditLogger->log(Operation::FormCreated, $message, [
			'formId' => $form->getId(),
			$form->getTeamId() === null ? 'ownerId' : 'createdBy' => $this->currentUser->getUID(),
			'sourceFormId' => $sourceFormId,
			'teamId' => $form->getTeamId(),
		]);
	}

	private function isOwnerTransferRequest(array $keyValuePairs): bool {
		return count($keyValuePairs) === 1 && array_key_exists('ownerId', $keyValuePairs);
	}

	/**
	 * @return DataResponse<Http::STATUS_OK, int, array{}>
	 */
	private function handleFormLocking(Form $form, string $currentUserId): DataResponse {
		if (!$this->formsService->isFormOwner($form, $currentUserId)) {
			$this->logger->debug('Only the form owner can lock the form permanently');
			throw new OCSForbiddenException($this->l10n->t('Only the form owner can lock the form permanently'));
		}
		if (
			$form->getLockedBy() !== null
			&& $form->getLockedBy() !== $currentUserId
			&& $form->getLockedUntil() >= time()
		) {
			$this->logger->debug('Form is currently locked by another user.');
			throw new OCSForbiddenException($this->l10n->t('Form is currently locked by another user.'));
		}
		if ($form->getLockedUntil() === 0) {
			$this->logger->debug('Form is already locked completely.');
			throw new OCSBadRequestException('Form is already locked completely.');
		}
		$form->setLockedBy($currentUserId);
		$form->setLockedUntil(0);
		$this->formMapper->update($form);
		return new DataResponse($form->getId());
	}

	/**
	 * @return DataResponse<Http::STATUS_OK, int, array{}>
	 */
	private function handleFormUnlocking(Form $form, string $currentUserId): DataResponse {
		if ($form->isMovingFiles()) {
			$this->logger->debug('The files of the form are being moved');
			throw new OCSForbiddenException($this->l10n->t('The files of the form are being moved'));
		}
		if (!$this->formsService->isFormOwner($form, $currentUserId) && ($currentUserId !== $form->getLockedBy() || $form->getLockedUntil() === 0)) {
			$this->logger->debug('Only the form owner or the user who obtained the lock can unlock the form');
			throw new OCSForbiddenException($this->l10n->t('Only the form owner or the user who obtained the lock can unlock the form'));
		}
		$form->setLockedBy(null);
		$form->setLockedUntil(null);
		$this->formMapper->update($form);
		return new DataResponse($form->getId());
	}

	/**
	 * @return DataResponse<Http::STATUS_OK, string, array{}>
	 */
	private function handleOwnerTransfer(Form $form, int $formId, string $currentUserId, array $keyValuePairs): DataResponse {
		if (!$this->formsService->isFormOwner($form, $currentUserId)) {
			$this->logger->debug('Only the form owner can transfer ownership');
			throw new OCSForbiddenException($this->l10n->t('Only the form owner can transfer ownership'));
		}
		if ($form->getTeamId() !== null) {
			$this->logger->debug('The owner of a form that belongs to a team cannot be changed');
			throw new OCSForbiddenException($this->l10n->t('The owner of a form that belongs to a team cannot be changed'));
		}
		$this->logger->debug('Updating owner: formId: {formId}, userId: {uid}', [
			'formId' => $formId,
			'uid' => $keyValuePairs['ownerId']
		]);
		$user = $this->userManager->get($keyValuePairs['ownerId']);
		if ($user == null) {
			$this->logger->debug('Could not find new form owner');
			throw new OCSBadRequestException('Could not find new form owner');
		}
		$this->formsService->transferOwnership($form, $user);
		return new DataResponse($form->getOwnerId());
	}

	/**
	 * The name of a respondent shown with a submission: "Anonymous response" for anonymous submissions, else the
	 * display name of the user, or if the user does not exist any more the user id, or for public results "Anonymous
	 * response"
	 */
	private function getSubmissionDisplayName(string $userId, bool $isPublic = false): string {
		if (str_starts_with($userId, 'anon-user-')) {
			// TRANSLATORS On Results when listing the single Responses to the form, this text is shown as heading of the Response.
			return $this->l10n->t('Anonymous response');
		}
		return $this->userManager->getDisplayName($userId) ?? ($isPublic ? $this->l10n->t('Anonymous response') : $userId);
	}

	/**
	 * The ids of the questions whose answers a public link share does not show: file questions, and without the
	 * `results_responses` permission all questions that have no totals
	 *
	 * @param list<FormsQuestion> $questions the questions of the form
	 * @return array<int, true>
	 */
	private function getPublicResultsHiddenQuestionIds(array $questions, Share $share): array {
		$showsResponses = in_array(Constants::PERMISSION_RESULTS_RESPONSES, $share->getPermissions(), true);
		$hidden = [];
		foreach ($questions as $question) {
			if ($question['type'] === Constants::ANSWER_TYPE_FILE
				|| (!$showsResponses && !in_array($question['type'], Constants::ANSWER_TYPES_PREDEFINED, true))) {
				$hidden[$question['id']] = true;
			}
		}
		return $hidden;
	}

	/**
	 * Mark the header image and the media of the form's questions with whether their share link allows editing, for
	 * users who can edit the form, see {@see MediaService::withEditableShares()}
	 *
	 * @param FormsForm $formData the form
	 * @return FormsForm the form, with `headerImage.editable` and `extraSettings.media.editable` set for editors
	 */
	private function withEditableMedia(array $formData): array {
		if (in_array(Constants::PERMISSION_EDIT, $formData['permissions'], true)) {
			$formData['headerImage'] = $this->mediaService->withEditableHeaderImage($formData['headerImage']);
			$formData['questions'] = $this->mediaService->withEditableShares($formData['questions']);
		}
		return $formData;
	}

	/**
	 * List the questions whose read-only answer is not valid at the shares with read-only answers, and leave out the answers to deleted questions
	 *
	 * @param FormsForm $formData the form
	 * @return FormsForm the form, with `invalidReadOnlyAnswers` set for shares with read-only answers
	 */
	private function withInvalidReadOnlyAnswers(array $formData): array {
		$questionIds = array_flip(array_column($formData['questions'], 'id'));
		foreach ($formData['shares'] as &$share) {
			$share['readOnlyAnswers'] = array_intersect_key($share['readOnlyAnswers'] ?? [], $questionIds) ?: null;
			if ($share['readOnlyAnswers'] !== null) {
				$share['invalidReadOnlyAnswers'] = $this->submissionService->getInvalidReadOnlyAnswers($formData['questions'], $share['readOnlyAnswers'], $formData['id']);
			}
		}
		return $formData;
	}

	/**
	 * The answerable questions of a form for the results, with empty extra settings as an object and with the media
	 * shown to the current user, see {@see FormsService::withMediaShownToUser()}
	 *
	 * @param int $formId the id of the form
	 * @param bool $canEdit whether the current user can edit the form
	 * @return list<FormsQuestion>
	 */
	private function getResultsQuestions(int $formId, bool $canEdit): array {
		$questions = array_filter(
			$this->formsService->withMediaShownToUser($this->formsService->getQuestions($formId), $canEdit),
			static fn (array $question) => !in_array($question['type'], Constants::ANSWER_TYPES_DISPLAY_ONLY, true),
		);
		return array_values(array_map(static function (array $question) {
			if (empty($question['extraSettings'])) {
				$question['extraSettings'] = new \stdClass();
			}
			return $question;
		}, $questions));
	}

	/**
	 * Settings that decide how responses are collected and handled
	 *
	 * @return array<string, mixed>
	 */
	private function getResponseSettings(Form $form): array {
		return [
			'isAnonymous' => $form->getIsAnonymous(),
			'submitMultiple' => $form->getSubmitMultiple(),
			'allowEditSubmissions' => $form->getAllowEditSubmissions(),
			'expires' => $form->getExpires(),
			'opens' => $form->getOpens(),
			'maxSubmissions' => $form->getMaxSubmissions(),
		];
	}

	/**
	 * Only the names of changed settings are logged, never texts like the title,
	 * description or confirmation email
	 *
	 * @param array<string, mixed> $previousSettings
	 */
	private function logFormUpdate(Form $form, array $previousAccess, ?int $previousState, array $previousSettings, bool $fileLinked): void {
		$access = $form->getAccess();
		if ($access !== $previousAccess) {
			$this->auditLogger->log(Operation::FormAccessUpdated, 'Access to form %s was changed', [
				'formId' => $form->getId(),
				'permitAllUsers' => $access['permitAllUsers'],
				'showToAllUsers' => $access['showToAllUsers'],
			]);
		}

		if ($form->getState() !== $previousState) {
			$this->auditLogger->log(Operation::FormStateChanged, 'State of form %s was changed to %s', [
				'formId' => $form->getId(),
				'state' => Constants::FORM_STATE_NAMES[$form->getState()] ?? $form->getState(),
				'previousState' => Constants::FORM_STATE_NAMES[$previousState] ?? $previousState,
			]);
		}

		$changedKeys = array_keys(array_filter(
			$this->getResponseSettings($form),
			static fn (mixed $value, string $key): bool => $value !== $previousSettings[$key],
			ARRAY_FILTER_USE_BOTH,
		));
		if ($changedKeys !== []) {
			$this->auditLogger->log(Operation::FormSettingsUpdated, 'Response settings of form %s were changed', [
				'formId' => $form->getId(),
				'changedKeys' => $changedKeys,
			]);
		}

		if ($fileLinked) {
			$this->auditLogger->log(Operation::ResultsFileLinked, 'Results of form %s were linked to file %s', [
				'formId' => $form->getId(),
				'fileId' => $form->getFileId(),
				'fileFormat' => $form->getFileFormat(),
			]);
		}
	}

	/**
	 * Move the next section up to the place of a deleted section that was the first section, so the questions of the deleted section join the next section; jumps that become backward are removed
	 *
	 * @param list<Question> $questions the remaining questions of the form in their order
	 * @param int $order the order of the deleted section
	 * @return array{0: list<Question>, 1: array{X-Forms-Adjusted?: string, Access-Control-Expose-Headers?: string}} the questions to store, and the header listing the questions whose jumps were removed
	 */
	private function moveNextSectionUp(array $questions, int $order): array {
		$first = FormsService::countQuestionsOutsideSections(array_map(static fn (Question $question) => $question->getType(), $questions));
		if ($first <= $order - 1) {
			return [[], []];
		}
		array_splice($questions, $order - 1, 0, array_splice($questions, $first, 1));
		$moved = [];
		foreach ($questions as $index => $question) {
			if ($question->getOrder() !== $index + 1) {
				$question->setOrder($index + 1);
				$moved[] = $question;
			}
		}
		$changed = JumpHelper::removeDisallowedJumps($questions);
		return [
			array_values(array_filter($questions, static fn (Question $question): bool => in_array($question, $moved, true) || in_array($question, $changed, true))),
			self::getRemovedJumpsHeaders(array_map(static fn (Question $question): int => $question->getId(), $changed)),
		];
	}

	/**
	 * Throw when a sent string is longer than its limit in Constants::MAX_STRING_LENGTHS
	 *
	 * @param string $field the name of the sent field, used in the error message
	 * @param string $limit the key of the limit in Constants::MAX_STRING_LENGTHS
	 * @param mixed $value the sent value; values that are no string are not checked
	 * @throws OCSBadRequestException The string exceeds its maximum length
	 */
	private static function checkStringLength(string $field, string $limit, mixed $value): void {
		if (is_string($value) && mb_strlen($value) > Constants::MAX_STRING_LENGTHS[$limit]) {
			throw new OCSBadRequestException($field . ' exceeds maximum length of ' . Constants::MAX_STRING_LENGTHS[$limit] . ' characters.');
		}
	}

	/**
	 * Throw when a technical name for a question breaks the rule or is used by another question of the form
	 *
	 * @param mixed $name the name sent, empty or null for none
	 * @param Question $question the question to name
	 * @return string the name to store, empty for none
	 * @throws OCSBadRequestException
	 */
	private function checkQuestionName(mixed $name, Question $question): string {
		if ($name === null || $name === '') {
			return '';
		}
		if (!is_string($name)) {
			throw new OCSBadRequestException('name must be a string');
		}
		if (!TechnicalNameHelper::isValid($name)) {
			throw new OCSBadRequestException(TechnicalNameHelper::INVALID_MESSAGE);
		}
		foreach ($this->questionMapper->findByForm($question->getFormId()) as $other) {
			if ($other->getId() !== $question->getId() && $other->getName() === $name) {
				throw new OCSBadRequestException('Another question of this form uses this technical name.');
			}
		}
		return $name;
	}

	/**
	 * Check a technical name for an option: the rule, `other` is reserved, and unique among the options,
	 * rows and columns of the question
	 *
	 * @param mixed $name the name sent, empty or null for none
	 * @param Question $question the question of the option
	 * @param int $optionId the option to name
	 * @return ?string the name to store, null for none
	 * @throws OCSBadRequestException
	 */
	private function checkOptionName(mixed $name, Question $question, int $optionId): ?string {
		if ($name === null || $name === '') {
			return null;
		}
		if (!is_string($name)) {
			throw new OCSBadRequestException('name must be a string');
		}
		if ($question->getType() === Constants::ANSWER_TYPE_DATEPOLL) {
			throw new OCSBadRequestException('Options of a date poll have no technical name.');
		}
		if (!TechnicalNameHelper::isValid($name)) {
			throw new OCSBadRequestException(TechnicalNameHelper::INVALID_MESSAGE);
		}
		if (in_array($name, TechnicalNameHelper::RESERVED_OPTION_NAMES, true)) {
			throw new OCSBadRequestException('The technical name "' . $name . '" is reserved.');
		}
		foreach ($this->optionMapper->findByQuestion($question->getId()) as $other) {
			if ($other->getId() !== $optionId && $other->getName() === $name) {
				throw new OCSBadRequestException('Another option of this question uses this technical name.');
			}
		}
		return $name;
	}

	/**
	 * The questions to copy, checking that the user can edit the forms they belong to
	 *
	 * A question that does not exist and a question of a form the user cannot edit are both not found, so the answer does not tell them apart.
	 *
	 * @param Form $form the form the questions are copied into, which the user can edit
	 * @param list<int> $fromIds ids of the questions to copy
	 * @return list<Question> the questions, in the order of their ids
	 * @throws NoSuchFormException Could not find question
	 * @throws OCSBadRequestException Datetime question type no longer supported, for a question of another form
	 * @throws OCSForbiddenException a team form cannot take a file question without a team folder
	 */
	private function findCopySources(Form $form, array $fromIds): array {
		$formId = $form->getId();
		$found = [];
		foreach ($this->questionMapper->findByIds($fromIds) as $question) {
			$found[$question->getId()] = $question;
		}
		$editableFormIds = [$formId => true];
		$sources = [];
		foreach ($fromIds as $fromId) {
			$source = $found[$fromId] ?? null;
			if ($source !== null && !isset($editableFormIds[$source->getFormId()])) {
				try {
					$this->formsService->getFormIfAllowed($source->getFormId(), Constants::PERMISSION_EDIT);
					$editableFormIds[$source->getFormId()] = true;
				} catch (NoSuchFormException) {
					$source = null;
				}
			}
			if ($source === null) {
				$this->logger->debug('Could not find question');
				throw new NoSuchFormException('Could not find question');
			}
			if ($source->getFormId() !== $formId && $source->getType() === Constants::ANSWER_TYPE_DATETIME) {
				$this->logger->debug('Datetime question type no longer supported');
				throw new OCSBadRequestException('Datetime question type no longer supported');
			}
			$sources[] = $source;
		}
		foreach ($sources as $source) {
			$this->checkQuestionTypeOfTeam($form, $source->getType());
		}
		return $sources;
	}

	/**
	 * Insert copies of questions and their options into a form, see {@see copyQuestions()}
	 *
	 * Writes the lock of the form first, also when it did not change, so that within a transaction a concurrent copy into the same form waits until this one is done.
	 *
	 * @param Form $form the form, locked by the user
	 * @param list<Question> $sources the questions to copy, in the order of the copies
	 * @param ?int $position the 1-based position of the first copy, null to append the copies
	 * @return array{0: list<FormsQuestion>, 1: array{X-Forms-Adjusted?: string, Access-Control-Expose-Headers?: string}} the copies, and the header listing what was adjusted
	 * @throws OCSBadRequestException Every question must be in a section
	 */
	private function insertCopies(Form $form, array $sources, ?int $position): array {
		$this->formMapper->writeLock($form);
		$formId = $form->getId();
		$formQuestions = $this->questionMapper->findByForm($formId, true);
		$questions = array_values(array_filter($formQuestions, static fn (Question $question): bool => (int)$question->getOrder() !== 0));
		self::checkInsertKeepsSections($questions, array_map(static fn (Question $source): string => $source->getType(), $sources), $position);

		if ($position !== null) {
			$order = $this->shiftQuestionsForInsert($questions, $position, count($sources));
		} else {
			$lastQuestion = end($questions);
			$order = $lastQuestion ? $lastQuestion->getOrder() + 1 : 1;
		}

		$usedCorrelationIds = array_fill_keys([
			...array_map(static fn (Question $question): string => (string)$question->getCorrelationId(), $formQuestions),
			...array_map(static fn (Option $option): string => (string)$option->getCorrelationId(), $this->optionMapper->findByQuestions(array_map(static fn (Question $question): int => $question->getId(), $formQuestions))),
		], true);
		unset($usedCorrelationIds['']);
		$usedNames = array_map(static fn (Question $question): string => (string)$question->getName(), $formQuestions);
		$sourceOptions = [];
		foreach ($this->optionMapper->findByQuestions(array_map(static fn (Question $source): int => $source->getId(), $sources)) as $option) {
			$sourceOptions[$option->getQuestionId()][] = $option;
		}

		$copies = [];
		$responses = [];
		$optionMaps = [];
		$copyCorrelationIds = [];
		$removedMediaIds = [];
		$mediaTypeIds = [];
		foreach ($sources as $index => $source) {
			$questionData = $source->read();
			$keepsCorrelationIds = $questionData['correlationId'] !== '' && !isset($usedCorrelationIds[$questionData['correlationId']])
				&& array_filter($sourceOptions[$source->getId()] ?? [], static fn (Option $option): bool => isset($usedCorrelationIds[(string)$option->getCorrelationId()])) === [];
			unset($questionData['id']);
			if (!$keepsCorrelationIds) {
				unset($questionData['correlationId']);
			}
			$questionData['formId'] = $formId;
			$questionData['order'] = $order + $index;
			if ($questionData['name'] !== '') {
				$questionData['name'] = TechnicalNameHelper::freeName($questionData['name'], $usedNames);
			}

			$mediaRemoved = false;
			$mediaTypeChanged = false;
			if (array_key_exists('media', $questionData['extraSettings'])) {
				[$media, $mediaRemoved, $mediaTypeChanged] = $this->checkCopiedMedia($form, $source, $questionData['extraSettings']['media']);
				if ($media === null) {
					unset($questionData['extraSettings']['media']);
				} else {
					$questionData['extraSettings']['media'] = $media;
				}
			}

			$copy = Question::fromParams($questionData);
			$this->questionMapper->insert($copy);
			$usedCorrelationIds[(string)$copy->getCorrelationId()] = true;
			$usedNames[] = (string)$copy->getName();
			$copyCorrelationIds[(string)$source->getCorrelationId()] ??= (string)$copy->getCorrelationId();

			$response = $copy->read();
			$response['options'] = [];
			$optionMaps[$index] = [];
			foreach ($sourceOptions[$source->getId()] ?? [] as $sourceOption) {
				$optionData = $sourceOption->read();
				unset($optionData['id']);
				if (!$keepsCorrelationIds || $optionData['correlationId'] === '') {
					unset($optionData['correlationId']);
				}
				$optionData['questionId'] = $copy->getId();
				if ($optionData['media'] !== null) {
					[$optionData['media'], $optionMediaRemoved, $optionMediaTypeChanged] = $this->checkCopiedMedia($form, $source, $optionData['media']);
					$mediaRemoved = $mediaRemoved || $optionMediaRemoved;
					$mediaTypeChanged = $mediaTypeChanged || $optionMediaTypeChanged;
				}
				$insertedOption = $this->optionMapper->insert(Option::fromParams($optionData));
				$optionMaps[$index][(string)$sourceOption->getCorrelationId()] = (string)$insertedOption->getCorrelationId();
				$usedCorrelationIds[(string)$insertedOption->getCorrelationId()] = true;
				$response['options'][] = $insertedOption->read();
			}

			if ($mediaRemoved) {
				$removedMediaIds[] = $copy->getId();
			}
			if ($mediaTypeChanged) {
				$mediaTypeIds[] = $copy->getId();
			}
			$copies[$index] = $copy;
			$responses[$index] = $response;
		}

		$ordered = [...$questions, ...$copies];
		usort($ordered, static fn (Question $a, Question $b): int => $a->getOrder() <=> $b->getOrder());
		$formCorrelationIds = array_fill_keys(array_map(static fn (Question $question): string => (string)$question->getCorrelationId(), $ordered), true);
		$removedJumpIds = [];
		$copiedSettings = [];
		foreach ($copies as $index => $copy) {
			$extraSettings = $copy->getExtraSettings();
			$copiedSettings[$index] = $extraSettings;
			if (!array_key_exists('goTo', $extraSettings) && !array_key_exists('next', $extraSettings)) {
				continue;
			}
			$mappedSettings = self::mapCopiedJumpTargets(JumpHelper::mapJumps($extraSettings, $optionMaps[$index]), $copyCorrelationIds);
			$keptSettings = self::removeJumpsOutsideForm($mappedSettings, $formCorrelationIds);
			if ($keptSettings !== $mappedSettings) {
				$removedJumpIds[] = $copy->getId();
			}
			$copy->setExtraSettings($keptSettings);
		}
		foreach (JumpHelper::removeDisallowedJumps($ordered) as $changedQuestion) {
			$removedJumpIds[] = $changedQuestion->getId();
			if (!in_array($changedQuestion, $copies, true)) {
				$this->questionMapper->update($changedQuestion);
			}
		}
		foreach ($copies as $index => $copy) {
			if ($copy->getExtraSettings() !== $copiedSettings[$index]) {
				$this->questionMapper->update($copy);
			}
			$responses[$index]['extraSettings'] = $copy->getExtraSettings();
		}

		$responses = array_map(static function (array $response): array {
			$response['accept'] = FormsService::getAccept($response['type'], $response['extraSettings']);
			if (FormsService::requiresOptions($response['type'], $response['extraSettings'])) {
				$response['isRequired'] = true;
			}
			if (empty($response['extraSettings'])) {
				$response['extraSettings'] = new \stdClass();
			}
			return $response;
		}, $this->mediaService->withEditableShares($responses));

		return [$responses, self::getAdjustedHeaders([
			'removed-jumps' => array_values(array_unique($removedJumpIds)),
			'removed-media' => $removedMediaIds,
			'media-type' => $mediaTypeIds,
		])];
	}

	/**
	 * The media of a copied question or option, checked as when it is saved
	 *
	 * @param Form $form the form of the copy
	 * @param Question $source the copied question
	 * @param mixed $media the media of the copied question or option
	 * @return array{0: ?FormsMedia, 1: bool, 2: bool} the media with its type detected again, or null when it is not valid or the form may not show it; whether it was removed; whether its type changed
	 */
	private function checkCopiedMedia(Form $form, Question $source, mixed $media): array {
		if (!is_array($media) || !FormsService::isMediaValid($media)
			|| ($source->getFormId() !== $form->getId() && !$this->mediaService->isAllowedOnForm($form, $media['url'] ?? null))) {
			return [null, true, false];
		}
		$checked = $this->mediaService->withCurrentType($media);
		return [$checked, false, ($checked['type'] ?? null) !== ($media['type'] ?? null)];
	}

	/**
	 * The extra settings of a copied question with its jump targets that were copied as well pointing at their copies
	 *
	 * @param array<string, mixed> $extraSettings the extra settings of the copied question
	 * @param array<string, string> $copyCorrelationIds the correlation IDs of the copies by the correlation IDs of the copied questions
	 * @return array<string, mixed>
	 */
	private static function mapCopiedJumpTargets(array $extraSettings, array $copyCorrelationIds): array {
		if (is_string($extraSettings['next'] ?? null)) {
			$extraSettings['next'] = $copyCorrelationIds[$extraSettings['next']] ?? $extraSettings['next'];
		}
		if (is_array($extraSettings['goTo'] ?? null)) {
			foreach ($extraSettings['goTo'] as $key => $jump) {
				if (is_array($jump) && is_string($jump['target'] ?? null)) {
					$extraSettings['goTo'][$key]['target'] = $copyCorrelationIds[$jump['target']] ?? $jump['target'];
				}
			}
		}
		return $extraSettings;
	}

	/**
	 * The extra settings of a question without its jumps to questions that are not in the form
	 *
	 * @param array<string, mixed> $extraSettings the extra settings of the question
	 * @param array<array-key, true> $formCorrelationIds the correlation IDs of the questions of the form
	 * @return array<string, mixed>
	 */
	private static function removeJumpsOutsideForm(array $extraSettings, array $formCorrelationIds): array {
		$isTargetOfForm = static fn (mixed $target): bool => $target === Constants::JUMP_TARGET_SUBMIT
			|| (is_string($target) && isset($formCorrelationIds[$target]));
		if (array_key_exists('next', $extraSettings) && !$isTargetOfForm($extraSettings['next'])) {
			unset($extraSettings['next']);
		}
		if (is_array($extraSettings['goTo'] ?? null)) {
			$extraSettings['goTo'] = array_values(array_filter(
				$extraSettings['goTo'],
				static fn (mixed $jump): bool => is_array($jump) && $isTargetOfForm($jump['target'] ?? null),
			));
		}
		return $extraSettings;
	}

	/**
	 * Throw when inserting questions would put more questions outside any section
	 *
	 * @param list<Question> $questions the questions of the form in their order
	 * @param list<string> $newTypes the types of the new questions in their order
	 * @param ?int $position the 1-based position of the first new question, null to append them
	 * @throws OCSBadRequestException Every question must be in a section
	 */
	private static function checkInsertKeepsSections(array $questions, array $newTypes, ?int $position): void {
		$types = array_map(static fn (Question $question) => $question->getType(), $questions);
		$after = $types;
		array_splice($after, $position === null ? count($types) : max(0, min($position - 1, count($types))), 0, $newTypes);
		self::checkQuestionsStayInSections($types, $after);
	}

	/**
	 * Throw when a change puts more questions before the first section than before the change
	 *
	 * @param list<string> $before the question types of the form in their order before the change
	 * @param list<string> $after the question types of the form in their order after the change
	 * @throws OCSBadRequestException Every question must be in a section
	 */
	private static function checkQuestionsStayInSections(array $before, array $after): void {
		if (FormsService::countQuestionsOutsideSections($after) > FormsService::countQuestionsOutsideSections($before)) {
			throw new OCSBadRequestException('Every question must be in a section');
		}
	}

	/**
	 * Shift existing question orders to make room for an insertion at $position.
	 * Normalizes the given $position to the valid range and updates all questions
	 * with order >= $position by incrementing their order by $count.
	 *
	 * @param Question[] $questions
	 * @param int $position 1-based desired position
	 * @param int $count the number of questions to make room for
	 * @return int normalized position
	 */
	private function shiftQuestionsForInsert(array $questions, int $position, int $count = 1): int {
		$maxOrder = 0;
		if (count($questions) > 0) {
			$maxOrder = end($questions)->getOrder();
		}
		if ($position < 1) {
			$position = 1;
		}
		if ($position > $maxOrder + 1) {
			$position = $maxOrder + 1;
		}

		for ($i = count($questions) - 1; $i >= 0; $i--) {
			$q = $questions[$i];
			if ($q->getOrder() >= $position) {
				$q->setOrder($q->getOrder() + $count);
				$this->questionMapper->update($q);
			}
		}

		return $position;
	}

	/**
	 * @param list<string> $texts
	 * @throws OCSBadRequestException This date and time is already an option
	 * @throws OCSBadRequestException This date is already an option
	 */
	private function assertDatePollSlotsAreUnique(int $questionId, array $texts, bool $allDay, ?int $exceptOptionId = null): void {
		$existing = [];
		foreach ($this->optionMapper->findByQuestion($questionId) as $option) {
			if ($exceptOptionId !== null && $option->getId() === $exceptOptionId) {
				continue;
			}
			$existing[$option->getText()] = true;
		}

		foreach ($texts as $text) {
			if (isset($existing[$text])) {
				throw new OCSBadRequestException($allDay ? 'This date is already an option' : 'This date and time is already an option');
			}
			$existing[$text] = true;
		}
	}

	/**
	 * Store date poll slots from oldest to newest.
	 */
	private function orderDatePollSlots(int $questionId): void {
		$options = $this->optionMapper->findByQuestion($questionId);
		usort(
			$options,
			fn (Option $left, Option $right): int => $this->formsService->compareDatePollSlots(
				$left->getText(),
				$left->getId(),
				$right->getText(),
				$right->getId(),
			),
		);

		foreach ($options as $index => $option) {
			$order = $index + 1;
			if ($option->getOrder() !== $order) {
				$option->setOrder($order);
				$this->optionMapper->update($option);
			}
		}
	}
}
