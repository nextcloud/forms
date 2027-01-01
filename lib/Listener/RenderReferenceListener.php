<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Listener;

use OCA\Forms\AppInfo\Application;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/**
 * Loads the script that shows the previews of links to forms.
 *
 * @implements IEventListener<RenderReferenceEvent>
 */
class RenderReferenceListener implements IEventListener {
	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof RenderReferenceEvent) {
			Util::addInitScript(Application::APP_ID, 'forms-reference');
		}
	}
}
