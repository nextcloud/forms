<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Controller;

use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Share;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\ResponseDefinitions;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\SubmissionService;
use OCA\Forms\Service\UploadedFilesShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\IMapperException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\CORS;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type FormsShare from ResponseDefinitions
 */
class ShareApiController extends OCSController {

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly FormMapper $formMapper,
		private readonly ShareMapper $shareMapper,
		private readonly ConfigService $configService,
		private readonly FormsService $formsService,
		private readonly IGroupManager $groupManager,
		private readonly LoggerInterface $logger,
		private readonly IUserManager $userManager,
		private readonly ISecureRandom $secureRandom,
		private readonly CirclesService $circlesService,
		private readonly UploadedFilesShareService $uploadedFilesShareService,
		private readonly AuditLogger $auditLogger,
		private readonly SubmissionService $submissionService,
		private readonly ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Add a new share
	 *
	 * @param int $formId The form to share
	 * @param int $shareType Nextcloud-ShareType
	 * @param string $shareWith ID of user/group/... to share with. For Empty shareWith and shareType Link, this will be set as RandomID.
	 * @param list<string> $permissions the permissions granted on the share, defaults to `submit`
	 *                                  Possible values:
	 *                                  - `submit` user can submit
	 *                                  - `results` user can see the results
	 *                                  - `results_delete` user can see and delete results
	 * @param ?array<string, mixed> $readOnlyAnswers the answers respondents cannot change, by question id and in the format of a submission, only for link shares
	 * @return DataResponse<Http::STATUS_CREATED, FormsShare, array{}>
	 * @throws OCSBadRequestException Invalid shareType
	 * @throws OCSBadRequestException Invalid permission given
	 * @throws OCSBadRequestException Invalid user to share with
	 * @throws OCSBadRequestException Invalid group to share with
	 * @throws OCSBadRequestException Invalid team to share with
	 * @throws OCSBadRequestException Unknown shareType
	 * @throws OCSBadRequestException Invalid read-only answers
	 * @throws OCSBadRequestException Share hash exists, please try again
	 * @throws OCSBadRequestException Teams app is disabled
	 * @throws OCSBadRequestException The team owns the form
	 * @throws OCSForbiddenException Link share not allowed
	 * @throws OCSForbiddenException This form is not owned by the current user
	 * @throws OCSForbiddenException Not allowed to grant this permission, or to change this share
	 * @throws OCSNotFoundException Could not find form
	 *
	 * 201: the created share
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[ApiRoute(verb: 'POST', url: '/api/v3/forms/{formId}/shares')]
	public function newShare(int $formId, int $shareType, string $shareWith = '', array $permissions = [Constants::PERMISSION_SUBMIT], ?array $readOnlyAnswers = null): DataResponse {
		$this->logger->debug('Adding new share: formId: {formId}, shareType: {shareType}, shareWith: {shareWith}, permissions: {permissions}', [
			'formId' => $formId,
			'shareType' => $shareType,
			'shareWith' => $shareWith,
			'permissions' => $permissions,
		]);

		$form = $this->formsService->getFormIfAllowed($formId, Constants::FORM_ACTION_SHARE);
		if ($this->formsService->isFormArchived($form)) {
			$this->logger->debug('This form is archived and can not be modified');
			throw new OCSForbiddenException('This form is archived and can not be modified');
		}

		// Only accept usable shareTypes
		if (array_search($shareType, Constants::SHARE_TYPES_USED) === false) {
			$this->logger->debug('Invalid shareType');
			throw new OCSBadRequestException('Invalid shareType');
		}

		// Block LinkShares if not allowed
		if ($shareType === IShare::TYPE_LINK && !$this->configService->getAllowPublicLink()) {
			$this->logger->debug('Link Share not allowed.');
			throw new OCSForbiddenException('Link share not allowed.');
		}

		if (!$this->validatePermissions($permissions, $shareType)) {
			throw new OCSBadRequestException('Invalid permission given');
		}

		$this->checkGrantablePermissions($form, $permissions);
		if ($this->formsService->isOwningTeam($form, $shareType, $shareWith)) {
			$this->logger->debug('The team that owns the form has access to it already');
			throw new OCSBadRequestException('The team that owns the form has access to it already');
		}
		if ($form->getTeamId() !== null && $shareType === IShare::TYPE_USER && $shareWith === $this->userId) {
			$this->logger->debug('Forms of a team cannot be shared with oneself');
			throw new OCSBadRequestException('Forms of a team cannot be shared with oneself');
		}

		$this->validateReadOnlyAnswers($readOnlyAnswers, $formId, $shareType);

		// Create public-share hash, if necessary.
		if ($shareType === IShare::TYPE_LINK) {
			$shareWith = $this->secureRandom->generate(
				24,
				ISecureRandom::CHAR_HUMAN_READABLE
			);
		}

		// Check for valid shareWith, needs to be done separately per shareType
		switch ($shareType) {
			case IShare::TYPE_USER:
				if (!($this->userManager->get($shareWith) instanceof IUser)) {
					$this->logger->debug('Invalid user to share with.');
					throw new OCSBadRequestException('Invalid user to share with.');
				}
				break;

			case IShare::TYPE_GROUP:
				if (!($this->groupManager->get($shareWith) instanceof IGroup)) {
					$this->logger->debug('Invalid group to share with.');
					throw new OCSBadRequestException('Invalid group to share with.');
				}
				break;

			case IShare::TYPE_LINK:
				// Check if hash already exists. (Unfortunately not possible here by unique index on db.)
				try {
					// Try loading a share to the hash.
					$this->shareMapper->findPublicShareByHash($shareWith);

					// If we come here, a share has been found --> The share hash already exists, thus aborting.
					$this->logger->debug('Share hash already exists.');
					throw new OCSBadRequestException('Share hash exists, please retry.');
				} catch (DoesNotExistException) {
					// Just continue, this is what we expect to happen (share hash not existing yet).
				}
				break;

			case IShare::TYPE_CIRCLE:
				if (!$this->circlesService->isCirclesEnabled()) {
					$this->logger->debug('Teams app is disabled, sharing to teams not possible.');
					throw new OCSBadRequestException('Teams app is disabled.');
				}
				$circle = $this->circlesService->getVisibleCircle($shareWith);
				if (is_null($circle)) {
					$this->logger->debug('Invalid team to share with.');
					throw new OCSBadRequestException('Invalid team to share with.');
				}
				break;

			default:
				// This passed the check for used shareTypes, but has not been found here.
				$this->logger->warning('Unknown, but used shareType: {shareType}. Please file an issue on GitHub.', [ 'shareType' => $shareType ]);
				throw new OCSBadRequestException('Unknown shareType.');
		}

		$this->formsService->obtainFormLock($form);

		$share = new Share();
		$share->setFormId($formId);
		$share->setShareType($shareType);
		$share->setShareWith($shareWith);
		$share->setPermissions($permissions);
		$share->setReadOnlyAnswers($readOnlyAnswers ?? []);
		$share->setCreatedBy($form->getTeamId() === null ? null : $this->userId);

		/** @var Share */
		$share = $this->shareMapper->insert($share);
		$this->formMapper->update($form);
		if (in_array(Constants::PERMISSION_RESULTS, $permissions, true)) {
			$this->uploadedFilesShareService->addForCollaborator($form, $share);
		}
		$this->auditLogger->logShare(Operation::ShareCreated, 'Share %s of form %s was created', $share, ['teamId' => $form->getTeamId()]);

		// Create share-notifications (activity)
		$this->formsService->notifyNewShares($form, $share);

		// Append displayName for Frontend
		$shareData = $share->read();
		$shareData['displayName'] = $this->formsService->getShareDisplayName($shareData);
		$shareData['canEdit'] = $this->formsService->canEditShare($form, $share);

		return new DataResponse($shareData, Http::STATUS_CREATED);
	}

	/**
	 * Update properties of a share
	 *
	 * @param int $formId of the form
	 * @param int $shareId of the share to update
	 * @param array<string, mixed> $keyValuePairs Array of key=>value pairs to update: `permissions`, `token` and `readOnlyAnswers`
	 * @return DataResponse<Http::STATUS_OK, int, array{}>
	 * @throws OCSBadRequestException Share doesn't belong to given Form
	 * @throws OCSBadRequestException Invalid permission given
	 * @throws OCSBadRequestException Invalid share token or read-only answers
	 * @throws OCSForbiddenException Custom public share tokens are not allowed
	 * @throws OCSForbiddenException This form is not owned by the current user
	 * @throws OCSForbiddenException Not allowed to grant this permission, or to change this share
	 * @throws OCSForbiddenException Empty keyValuePairs, will not update
	 * @throws OCSForbiddenException Not allowed to update token on non-link share
	 * @throws OCSForbiddenException Not allowed to update unknown properties
	 * @throws OCSNotFoundException Could not find share
	 *
	 * 200: the id of the updated share
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[BruteForceProtection(action: 'share')]
	#[ApiRoute(verb: 'PATCH', url: '/api/v3/forms/{formId}/shares/{shareId}')]
	public function updateShare(int $formId, int $shareId, array $keyValuePairs): DataResponse {
		$this->logger->debug('Updating share: {shareId} of form {formId}, values: {keyValuePairs}', [
			'formId' => $formId,
			'shareId' => $shareId,
			'keyValuePairs' => $keyValuePairs
		]);

		$form = $this->formsService->getFormIfAllowed($formId, Constants::FORM_ACTION_SHARE);
		if ($this->formsService->isFormArchived($form)) {
			$this->logger->debug('This form is archived and can not be modified');
			throw new OCSForbiddenException('This form is archived and can not be modified');
		}

		try {
			$formShare = $this->shareMapper->findById($shareId);
		} catch (IMapperException $e) {
			$this->logger->debug('Could not find share', ['exception' => $e]);
			throw new OCSNotFoundException('Could not find share');
		}

		if ($formId !== $formShare->getFormId()) {
			$this->logger->debug('This share doesn\'t belong to the given Form');
			throw new OCSBadRequestException('Share doesn\'t belong to given Form');
		}
		$this->checkShareIsEditable($form, $formShare);

		// Don't allow empty array
		if (count($keyValuePairs) === 0) {
			$this->logger->info('Empty keyValuePairs, will not update.');
			throw new OCSForbiddenException('Empty keyValuePairs, will not update');
		}

		$allowedKeys = ['permissions', 'token', 'readOnlyAnswers'];
		foreach (array_keys($keyValuePairs) as $key) {
			if (!in_array($key, $allowedKeys, true)) {
				$this->logger->debug('Not allowed to update other properties than permissions, token or read-only answers');
				throw new OCSForbiddenException('Not allowed to update other properties than permissions, token or read-only answers');
			}
		}

		if (array_key_exists('permissions', $keyValuePairs) && !$this->validatePermissions($keyValuePairs['permissions'], $formShare->getShareType())) {
			throw new OCSBadRequestException('Invalid permission given');
		}
		if (array_key_exists('permissions', $keyValuePairs)) {
			$this->checkGrantablePermissions($form, $keyValuePairs['permissions'], $formShare->getPermissions());
		}

		if (array_key_exists('readOnlyAnswers', $keyValuePairs)) {
			$this->validateReadOnlyAnswers($keyValuePairs['readOnlyAnswers'], $formId, $formShare->getShareType());
		}

		$previousShareWith = $formShare->getShareWith();
		if (array_key_exists('token', $keyValuePairs)) {
			if (!$this->configService->getAllowCustomPublicToken()) {
				$this->logger->debug('Custom public share tokens are not allowed.');
				throw new OCSForbiddenException('Custom public share tokens are not allowed.');
			}

			if ($formShare->getShareType() !== IShare::TYPE_LINK) {
				$this->logger->debug('Not allowed to update token on non-link share');
				throw new OCSForbiddenException('Not allowed to update token on non-link share');
			}

			if (!is_string($keyValuePairs['token'])) {
				throw new OCSBadRequestException('Invalid share token');
			}

			$token = $keyValuePairs['token'];
			if (count($keyValuePairs) === 1 && $token === $formShare->getShareWith()) {
				return new DataResponse($formShare->getId());
			}

			if ($token !== $formShare->getShareWith()) {
				$this->validatePublicShareToken($token);

				try {
					$existingShare = $this->shareMapper->findPublicShareByHash($token);
					if ($existingShare->getId() !== $formShare->getId()) {
						$this->logger->debug('Share hash already exists.');
						throw new OCSBadRequestException('Invalid share token');
					}
				} catch (DoesNotExistException) {
					// Just continue, this is what we expect to happen (share hash not existing yet).
				}

				$formShare->setShareWith($token);
			}
		}

		if (array_keys($keyValuePairs) === ['permissions'] && array_diff($keyValuePairs['permissions'], $formShare->getPermissions()) === []) {
			$this->formsService->obtainFormLockToRemoveAccess($form);
		} else {
			$this->formsService->obtainFormLock($form);
		}

		$previousReadOnlyAnswers = $formShare->getReadOnlyAnswers();
		if (array_key_exists('permissions', $keyValuePairs)) {
			$formShare->setPermissions($keyValuePairs['permissions']);
		}
		if (array_key_exists('readOnlyAnswers', $keyValuePairs)) {
			$formShare->setReadOnlyAnswers($keyValuePairs['readOnlyAnswers'] ?? []);
		}
		$formShare = $this->shareMapper->update($formShare);

		if (array_key_exists('permissions', $keyValuePairs)
			&& in_array($formShare->getShareType(), [IShare::TYPE_USER, IShare::TYPE_GROUP, IShare::TYPE_USERGROUP, IShare::TYPE_CIRCLE], true)) {
			if (in_array(Constants::PERMISSION_RESULTS, $keyValuePairs['permissions'], true)) {
				if (!$form->isMovingFiles()) {
					$this->uploadedFilesShareService->addForCollaborator($form, $formShare);
				}
			} else {
				$this->uploadedFilesShareService->removeForCollaborator($form, $formShare);
				$this->formsService->unlinkFileOfRevokedShare($form, $formShare);
			}
		}

		$this->formMapper->update($form);
		$tokenChanged = $formShare->getShareType() === IShare::TYPE_LINK && $formShare->getShareWith() !== $previousShareWith;
		$this->auditLogger->logShare(Operation::ShareUpdated, 'Share %s of form %s was updated', $formShare, [
			'tokenChanged' => $tokenChanged,
			'readOnlyAnswersChanged' => $formShare->getReadOnlyAnswers() !== $previousReadOnlyAnswers,
			'teamId' => $form->getTeamId(),
		]);

		$response = new DataResponse($formShare->getId());
		if ($tokenChanged) {
			$response->throttle();
		}
		return $response;
	}

	/**
	 * Delete a share
	 *
	 * @param int $formId of the form
	 * @param int $shareId of the share to delete
	 * @return DataResponse<Http::STATUS_OK, int, array{}>
	 * @throws OCSBadRequestException Share doesn't belong to given Form
	 * @throws OCSForbiddenException This form is not owned by the current user
	 * @throws OCSForbiddenException Not allowed to grant this permission, or to change this share
	 * @throws OCSNotFoundException Could not find share
	 *
	 * 200: the id of the deleted share
	 */
	#[CORS()]
	#[NoAdminRequired()]
	#[ApiRoute(verb: 'DELETE', url: '/api/v3/forms/{formId}/shares/{shareId}')]
	public function deleteShare(int $formId, int $shareId): DataResponse {
		$this->logger->debug('Deleting share: {shareId} of form {formId}', [
			'formId' => $formId,
			'shareId' => $shareId,
		]);

		$form = $this->formsService->getFormIfAllowed($formId, Constants::FORM_ACTION_SHARE);
		if ($this->formsService->isFormArchived($form)) {
			$this->logger->debug('This form is archived and can not be modified');
			throw new OCSForbiddenException('This form is archived and can not be modified');
		}

		try {
			$share = $this->shareMapper->findById($shareId);
		} catch (IMapperException $e) {
			$this->logger->debug('Could not find share', ['exception' => $e]);
			throw new OCSNotFoundException('Could not find share');
		}

		if ($formId !== $share->getFormId()) {
			$this->logger->debug('This share doesn\'t belong to the given Form');
			throw new OCSBadRequestException('Share doesn\'t belong to given Form');
		}
		$this->checkShareIsEditable($form, $share);

		$this->formsService->obtainFormLockToRemoveAccess($form);

		// Revoke any linked Files share before deleting the Forms share
		if (in_array(Constants::PERMISSION_RESULTS, $share->getPermissions(), true)) {
			$this->uploadedFilesShareService->removeForCollaborator($form, $share);
		}

		$this->shareMapper->delete($share);
		$this->formsService->unlinkFileOfRevokedShare($form, $share);
		$this->formMapper->update($form);
		$this->auditLogger->logShare(Operation::ShareDeleted, 'Share %s of form %s was deleted', $share, ['teamId' => $form->getTeamId()]);
		$this->formsService->removeFormFavoritesAndLabelsWithoutAccess($form, $share);

		return new DataResponse($shareId);
	}

	/**
	 * Get a unique share token
	 *
	 * @throws OCSForbiddenException Custom public share tokens are not allowed
	 *
	 * @return DataResponse<Http::STATUS_OK, array{token: string}, array{}>
	 *
	 * 200: Token generated successfully
	 */
	#[ApiRoute(verb: 'GET', url: '/api/v3/token')]
	#[NoAdminRequired]
	public function generateToken(): DataResponse {
		if (!$this->configService->getAllowCustomPublicToken()) {
			$this->logger->debug('Custom public share tokens are not allowed.');
			throw new OCSForbiddenException('Custom public share tokens are not allowed.');
		}

		$token = $this->secureRandom->generate(
			24,
			ISecureRandom::CHAR_HUMAN_READABLE
		);
		return new DataResponse([
			'token' => $token,
		]);
	}

	/**
	 * @throws OCSForbiddenException if the current user may not change or delete the share
	 */
	private function checkShareIsEditable(Form $form, Share $share): void {
		if (!$this->formsService->canEditShare($form, $share)) {
			$this->logger->debug('The current user is not allowed to change this share');
			$this->auditLogger->logShare(Operation::ShareRefused, 'Changing share %s of form %s was refused', $share, ['teamId' => $form->getTeamId()]);
			throw new OCSForbiddenException('Not allowed to change this share');
		}
	}

	/**
	 * @param list<string> $permissions
	 * @param list<string> $grantedPermissions permissions the share has already, which can be kept
	 * @throws OCSForbiddenException if a permission is given that the current user does not have
	 */
	private function checkGrantablePermissions(Form $form, array $permissions, array $grantedPermissions = []): void {
		if (array_diff($permissions, $grantedPermissions, $this->formsService->getPermissions($form)) !== []) {
			$this->logger->debug('Not allowed to grant a permission the current user does not have');
			$this->auditLogger->log(Operation::ShareRefused, 'Sharing form %s with permissions the user does not have was refused', [
				'formId' => $form->getId(),
				'permissions' => $permissions,
				'teamId' => $form->getTeamId(),
			]);
			throw new OCSForbiddenException('Not allowed to grant a permission you do not have');
		}
	}

	/**
	 * Validate the read-only answers of a share
	 *
	 * @param mixed $readOnlyAnswers the answers by question id, null or empty for none
	 * @throws OCSBadRequestException If the share is no link share, or a question does not exist or its answer is not valid
	 */
	private function validateReadOnlyAnswers(mixed $readOnlyAnswers, int $formId, int $shareType): void {
		if ($readOnlyAnswers === null || $readOnlyAnswers === []) {
			return;
		}
		if (!is_array($readOnlyAnswers) || $shareType !== IShare::TYPE_LINK) {
			throw new OCSBadRequestException('Invalid read-only answers');
		}

		$questions = $this->formsService->getQuestions($formId);
		$unknown = array_diff(array_keys($readOnlyAnswers), array_column($questions, 'id'));
		$invalid = [...$unknown, ...$this->submissionService->getInvalidReadOnlyAnswers($questions, $readOnlyAnswers, $formId)];
		if ($invalid !== []) {
			throw new OCSBadRequestException('Invalid read-only answers for the questions with ID ' . implode(', ', $invalid));
		}
	}

	/**
	 * Validate user given permission array
	 *
	 * @param array $permissions User given permissions
	 * @return bool True if permissions are valid, False otherwise
	 * @throws OCSBadRequestException If invalid permission was given
	 */
	private function validatePermissions(array $permissions, int $shareType): bool {
		if (count($permissions) === 0 || !array_is_list($permissions)) {
			return false;
		}

		$sanitizedPermissions = array_intersect(Constants::PERMISSION_ALL, $permissions);
		if (count($sanitizedPermissions) < count($permissions)) {
			$this->logger->debug('Invalid permission given', ['invalid_permissions' => array_diff($permissions, $sanitizedPermissions)]);
			return false;
		}

		if (!in_array(Constants::PERMISSION_SUBMIT, $sanitizedPermissions)) {
			$this->logger->debug('Submit permission must always be granted');
			return false;
		}

		if (in_array(Constants::PERMISSION_RESULTS_DELETE, $sanitizedPermissions) && !in_array(Constants::PERMISSION_RESULTS, $sanitizedPermissions)) {
			$this->logger->debug('Permission results_delete is only allowed when permission results is also set');
			return false;
		}

		if (in_array(Constants::PERMISSION_RESULTS_RESPONSES, $sanitizedPermissions, true) && !in_array(Constants::PERMISSION_RESULTS_SUMMARY, $sanitizedPermissions, true)) {
			$this->logger->debug('Permission results_responses is only allowed when permission results_summary is also set');
			return false;
		}

		// Make sure only users can have special permissions
		if (count($sanitizedPermissions) > 1) {
			switch ($shareType) {
				case IShare::TYPE_USER:
				case IShare::TYPE_GROUP:
				case IShare::TYPE_CIRCLE:
					if (in_array(Constants::PERMISSION_RESULTS_SUMMARY, $sanitizedPermissions, true)) {
						$this->logger->debug('Permissions results_summary and results_responses are only allowed on link shares');
						return false;
					}
					break;
				case IShare::TYPE_LINK:
					if (array_diff($sanitizedPermissions, [Constants::PERMISSION_SUBMIT, Constants::PERMISSION_EMBED, Constants::PERMISSION_RESULTS_SUMMARY, Constants::PERMISSION_RESULTS_RESPONSES]) !== []) {
						return false;
					}
					break;
				default:
					// e.g. link shares ...
					return false;
			}
		}
		return true;
	}

	/**
	 * @throws OCSBadRequestException If token does not satisfy basic safety checks
	 */
	private function validatePublicShareToken(string $token): void {
		if ($token !== trim($token)) {
			throw new OCSBadRequestException('Invalid share token');
		}

		$tokenLength = strlen($token);
		if ($tokenLength < Constants::PUBLIC_SHARE_TOKEN_MIN_LENGTH || $tokenLength > Constants::PUBLIC_SHARE_TOKEN_MAX_LENGTH) {
			throw new OCSBadRequestException('Invalid share token');
		}

		if (preg_match('/^[a-zA-Z0-9]+$/', $token) !== 1) {
			throw new OCSBadRequestException('Invalid share token');
		}
	}
}
