<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Teams;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Exception\NoSuchFormException;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\TeamFormsService;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\Common\Exception\NotPermittedException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\TeamFolder;
use OCP\Teams\TeamResource;

/**
 * Lets members of a team create and manage its forms on the page of the team, on servers with team-owned resources
 */
class TeamOwnedResourceProvider extends TeamResourceProvider implements ITeamOwnedResourceProvider {
	private const ACTION_FORM = 'form';

	public function __construct(
		FormMapper $formMapper,
		ShareMapper $shareMapper,
		IURLGenerator $urlGenerator,
		IL10N $l10n,
		private readonly CirclesService $circlesService,
		private readonly ConfigService $configService,
		private readonly FormsService $formsService,
		private readonly TeamFormsService $teamFormsService,
		private readonly IUserSession $userSession,
	) {
		parent::__construct($formMapper, $shareMapper, $urlGenerator, $l10n);
	}

	#[\Override]
	public function getOwnedByTeam(string $teamId, array $resourceIds): array {
		if ($resourceIds === []) {
			return [];
		}
		$resources = [];
		foreach ($this->formMapper->findByTeam($teamId) as $form) {
			if ($form->getDeletedAt() === null && in_array((string)$form->getId(), $resourceIds, true)) {
				$resources[] = $this->toResource($form, $teamId);
			}
		}
		return $resources;
	}

	#[\Override]
	public function getCreateActions(string $teamId, string $userId, ?TeamFolder $folder): array {
		if (!$this->canCreate($teamId, $userId)) {
			return [];
		}
		return [['id' => self::ACTION_FORM, 'label' => $this->l10n->t('Create form')]];
	}

	#[\Override]
	public function createResourceForAction(string $actionId, string $teamId, string $teamName, string $userId, ?TeamFolder $folder): TeamResource {
		if ($actionId !== self::ACTION_FORM) {
			throw new \InvalidArgumentException('Invalid action');
		}
		if (!$this->canCreate($teamId, $userId)) {
			throw new NotPermittedException('This user is not allowed to create forms for the team');
		}
		return $this->toResource($this->convertErrors(fn (): Form => $this->teamFormsService->createForm($teamId, $userId)), $teamId);
	}

	#[\Override]
	public function renameResource(string $teamId, string $resourceId, string $userId, string $name): TeamResource {
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > Constants::MAX_STRING_LENGTHS['formTitle']) {
			throw new \InvalidArgumentException('Invalid title');
		}
		return $this->toResource($this->convertErrors(function () use ($teamId, $resourceId, $userId, $name): Form {
			$form = $this->getOwnedForm($teamId, $resourceId, $userId, Constants::PERMISSION_EDIT);
			$this->teamFormsService->renameForm($form, $name);
			return $form;
		}), $teamId);
	}

	#[\Override]
	public function deleteResource(string $teamId, string $resourceId, string $userId): void {
		$this->convertErrors(function () use ($teamId, $resourceId, $userId): Form {
			if ($this->configService->getAllowTrash()) {
				$form = $this->getOwnedForm($teamId, $resourceId, $userId, Constants::FORM_ACTION_TRASH);
				$this->formsService->moveFormToTrash($form);
			} else {
				$form = $this->getOwnedForm($teamId, $resourceId, $userId, 'all');
				$this->formsService->checkFormLock($form);
				$this->formsService->deleteForm($form);
			}
			return $form;
		});
	}

	#[\Override]
	public function getOwningTeamId(string $objectType, string $objectId): ?string {
		if ($objectType !== 'form') {
			return null;
		}
		return $this->formMapper->findTeamIds([(int)$objectId])[(int)$objectId] ?? null;
	}

	#[\Override]
	protected function toResource(Form $form, string $teamId): TeamResource {
		if ($form->getTeamId() !== $teamId) {
			return parent::toResource($form, $teamId);
		}
		$editUrl = $this->getUrl($form, 'edit');
		return new TeamResource(
			$this,
			(string)$form->getId(),
			$this->getLabel($form),
			$editUrl,
			$this->getIconSvg(),
			referenceUrl: TeamFormReferenceProvider::getReferenceUrl($editUrl),
			canRename: !$this->formsService->isFormArchived($form),
			canDelete: $this->configService->getAllowTrash() ? $this->formsService->canTrashForm($form) : $this->formsService->isFormOwner($form),
		);
	}

	/**
	 * Whether the user is signed in, may create forms and can put them into the team
	 */
	private function canCreate(string $teamId, string $userId): bool {
		return $this->isCurrentUser($userId)
			&& $this->configService->canCreateForms()
			&& in_array($teamId, array_column($this->circlesService->getTeamsForForms($userId), 'id'), true);
	}

	private function isCurrentUser(string $userId): bool {
		return $this->userSession->getUser()?->getUID() === $userId;
	}

	/**
	 * Get a form of the team that is not in the trash, if the user may do something with it
	 *
	 * @param string $permission the permission the user needs, see {@see FormsService::getFormIfAllowed()}
	 * @throws \InvalidArgumentException if the team has no such form
	 * @throws NotPermittedException if the user is not signed in
	 * @throws NoSuchFormException if the form does not exist or the user lacks the permission
	 */
	private function getOwnedForm(string $teamId, string $resourceId, string $userId, string $permission): Form {
		if (!$this->isCurrentUser($userId)) {
			throw new NotPermittedException('The user is not signed in');
		}
		if ($this->getOwningTeamId('form', $resourceId) !== $teamId) {
			throw new \InvalidArgumentException('The team has no such form');
		}
		return $this->formsService->getFormIfAllowed((int)$resourceId, $permission);
	}

	/**
	 * Run an operation on a form and report its errors the way the page of the team expects them
	 *
	 * @param \Closure(): Form $operation
	 * @throws \InvalidArgumentException if the form does not exist or the team cannot own forms
	 * @throws NotPermittedException if the user is not allowed to do this or the form is locked
	 */
	private function convertErrors(\Closure $operation): Form {
		try {
			return $operation();
		} catch (OCSForbiddenException $e) {
			throw new NotPermittedException($e->getMessage(), 0, $e);
		} catch (OCSBadRequestException $e) {
			throw new \InvalidArgumentException($e->getMessage(), 0, $e);
		} catch (NoSuchFormException $e) {
			throw $e->getCode() === Http::STATUS_FORBIDDEN
				? new NotPermittedException($e->getMessage(), 0, $e)
				: new \InvalidArgumentException($e->getMessage(), 0, $e);
		}
	}
}
