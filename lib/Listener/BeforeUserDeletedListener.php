<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Listener;

use OCA\Forms\Service\TeamFormsService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\BeforeUserDeletedEvent;

/**
 * Moves the files of forms that a user gave to a team out of their home before it is deleted
 *
 * @implements IEventListener<BeforeUserDeletedEvent>
 */
class BeforeUserDeletedListener implements IEventListener {
	public function __construct(
		private readonly TeamFormsService $teamFormsService,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof BeforeUserDeletedEvent) {
			$this->teamFormsService->finishMoves(null, $event->getUser()->getUID());
		}
	}
}
