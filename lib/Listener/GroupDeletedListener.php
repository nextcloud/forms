<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Listener;

use OCA\Forms\Service\FormsService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Share\IShare;

/**
 * Removes form shares to a deleted group, and the favorites and labels of users who lost access to a form with it.
 *
 * @implements IEventListener<GroupDeletedEvent>
 */
class GroupDeletedListener implements IEventListener {
	public function __construct(
		private readonly FormsService $formsService,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!($event instanceof GroupDeletedEvent)) {
			return;
		}

		$formIds = $this->formsService->deleteSharesWith(IShare::TYPE_GROUP, $event->getGroup()->getGID());
		$this->formsService->removeFavoritesAndLabelsWithoutAccess($formIds);
	}
}
