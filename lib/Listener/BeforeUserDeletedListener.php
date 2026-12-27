<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Listener;

use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\TeamFormsService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\BeforeUserDeletedEvent;

/**
 * Moves the files of forms that a user gave to a team out of their home before it is deleted, and deletes the public
 * links they created that do not work as they are disabled
 *
 * @implements IEventListener<BeforeUserDeletedEvent>
 */
class BeforeUserDeletedListener implements IEventListener {
	public function __construct(
		private readonly TeamFormsService $teamFormsService,
		private readonly FormsService $formsService,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof BeforeUserDeletedEvent) {
			$userId = $event->getUser()->getUID();
			$this->teamFormsService->finishMoves(null, $userId);
			$this->formsService->deleteLinksOfDisabledCreator($userId);
		}
	}
}
