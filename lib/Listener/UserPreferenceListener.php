<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Listener;

use OCA\Forms\Constants;
use OCP\Config\BeforePreferenceSetEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Lets users store whether they see forms lists as a grid and templates in the overview and of which form the dashboard
 * shows the responses, through the preferences API of the server
 *
 * @template-implements IEventListener<BeforePreferenceSetEvent>
 */
class UserPreferenceListener implements IEventListener {
	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof BeforePreferenceSetEvent
			&& $event->getAppId() === 'forms'
			&& match ($event->getConfigKey()) {
				Constants::USER_CONFIG_GRID_VIEW, Constants::USER_CONFIG_HIDE_TEMPLATES => in_array($event->getConfigValue(), ['0', '1'], true),
				Constants::USER_CONFIG_DASHBOARD_FORM => ctype_digit($event->getConfigValue()) && (int)$event->getConfigValue() <= 2147483647,
				default => false,
			}) {
			$event->setValid(true);
		}
	}
}
