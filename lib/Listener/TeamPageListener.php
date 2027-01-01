<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Listener;

use OCA\Forms\AppInfo\Application;
use OCA\Forms\Constants;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\HeaderImageService;
use OCP\AppFramework\Http\EmptyContentSecurityPolicy;
use OCP\AppFramework\Services\IInitialState;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IRequest;
use OCP\Security\IContentSecurityPolicyManager;
use OCP\Util;

/**
 * Loads the embedded editor of team forms on the pages of the Teams app
 *
 * @implements IEventListener<Event>
 */
class TeamPageListener implements IEventListener {
	private const TEAMS_PAGE = '/apps/circles/teams';

	public function __construct(
		private readonly CirclesService $circlesService,
		private readonly HeaderImageService $headerImageService,
		private readonly IContentSecurityPolicyManager $contentSecurityPolicyManager,
		private readonly IInitialState $initialState,
		private readonly IRequest $request,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof RenderReferenceEvent || !$this->isTeamsPage() || !$this->circlesService->areTeamFormsAvailable()) {
			return;
		}

		$this->initialState->provideInitialState('maxStringLengths', Constants::MAX_STRING_LENGTHS);
		$this->initialState->provideInitialState('headerImageVersions', $this->headerImageService->getVersions(true));

		$policy = new EmptyContentSecurityPolicy();
		foreach (Constants::VIDEO_PLAYER_ORIGINS as $origin) {
			$policy->addAllowedFrameDomain($origin);
		}
		$this->contentSecurityPolicyManager->addDefaultPolicy($policy);

		Util::addScript(Application::APP_ID, 'forms-teamPage');
		Util::addStyle(Application::APP_ID, 'forms');
		Util::addStyle(Application::APP_ID, 'forms-style');
	}

	private function isTeamsPage(): bool {
		$path = $this->request->getPathInfo();
		return $path === self::TEAMS_PAGE || str_starts_with((string)$path, self::TEAMS_PAGE . '/');
	}
}
