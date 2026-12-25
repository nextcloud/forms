<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Listener;

use OCA\Forms\Db\FavoriteMapper;
use OCA\Forms\Db\FormLabelMapper;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Service\FormsService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\UserRemovedEvent;
use OCP\Share\IShare;

/**
 * Removes the favorites and labels a user kept on forms shared with a group, if leaving the group ended their access.
 *
 * @implements IEventListener<UserRemovedEvent>
 */
class UserRemovedFromGroupListener implements IEventListener {
	public function __construct(
		private readonly ShareMapper $shareMapper,
		private readonly FavoriteMapper $favoriteMapper,
		private readonly FormLabelMapper $formLabelMapper,
		private readonly FormsService $formsService,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!($event instanceof UserRemovedEvent)) {
			return;
		}

		$userId = $event->getUser()->getUID();
		$markedFormIds = array_unique([
			...$this->favoriteMapper->findFormIdsByUser($userId),
			...array_keys($this->formLabelMapper->findLabelIdsByUser($userId)),
		]);
		if ($markedFormIds === []) {
			return;
		}

		$groupFormIds = $this->shareMapper->findFormIdsByShareWith(IShare::TYPE_GROUP, $event->getGroup()->getGID());
		$this->formsService->removeFavoritesAndLabelsWithoutAccess(
			array_values(array_intersect($markedFormIds, $groupFormIds)),
			$userId,
		);
	}
}
