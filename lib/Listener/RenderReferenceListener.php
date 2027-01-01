<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Listener;

use OCA\Forms\AppInfo\Application;
use OCA\Forms\Service\ConfigService;
use OCP\AppFramework\Services\IInitialState;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/**
 * Loads the script that shows the previews of links to forms and picks a form in the Smart Picker.
 *
 * @implements IEventListener<RenderReferenceEvent>
 */
class RenderReferenceListener implements IEventListener {
	public function __construct(
		private readonly IInitialState $initialState,
		private readonly ConfigService $configService,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof RenderReferenceEvent) {
			$this->initialState->provideInitialState('pickerAllowPublicLink', $this->configService->getAllowPublicLink());
			$this->initialState->provideInitialState('pickerAllowPermitAll', $this->configService->getAllowPermitAll());
			Util::addInitScript(Application::APP_ID, 'forms-reference');
		}
	}
}
