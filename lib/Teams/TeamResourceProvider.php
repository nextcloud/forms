<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Teams;

use OCA\Forms\AppInfo\Application;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\ShareMapper;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Share\IShare;
use OCP\Teams\ITeamResourceProvider;
use OCP\Teams\TeamResource;

/**
 * Lists the forms that are shared with a team on the page of the team
 */
class TeamResourceProvider implements ITeamResourceProvider {
	public function __construct(
		protected readonly FormMapper $formMapper,
		private readonly ShareMapper $shareMapper,
		private readonly IURLGenerator $urlGenerator,
		protected readonly IL10N $l10n,
	) {
	}

	#[\Override]
	public function getId(): string {
		return Application::APP_ID;
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Forms');
	}

	#[\Override]
	public function getIconSvg(): string {
		return (string)file_get_contents(__DIR__ . '/../../img/forms-dark.svg');
	}

	#[\Override]
	public function getSharedWith(string $teamId): array {
		return array_map(fn (Form $form): TeamResource => $this->toResource($form, $teamId), $this->formMapper->findSharedWithTeam($teamId));
	}

	#[\Override]
	public function isSharedWithTeam(string $teamId, string $resourceId): bool {
		return in_array((int)$resourceId, $this->shareMapper->findFormIdsByShareWith(IShare::TYPE_CIRCLE, $teamId), true);
	}

	#[\Override]
	public function getTeamsForResource(string $resourceId): array {
		$teamIds = [];
		foreach ($this->shareMapper->findByForm((int)$resourceId) as $share) {
			if ($share->getShareType() === IShare::TYPE_CIRCLE) {
				$teamIds[] = $share->getShareWith();
			}
		}
		return $teamIds;
	}

	/**
	 * @param string $teamId the team that the form is shown to
	 */
	protected function toResource(Form $form, string $teamId): TeamResource {
		return new TeamResource($this, (string)$form->getId(), $this->getLabel($form), $this->getUrl($form, 'submit'), $this->getIconSvg());
	}

	protected function getLabel(Form $form): string {
		return $form->getTitle() ?: $this->l10n->t('New form');
	}

	protected function getUrl(Form $form, string $view): string {
		return $this->urlGenerator->linkToRouteAbsolute('forms.page.views', ['hash' => $form->getHash(), 'view' => $view]);
	}
}
