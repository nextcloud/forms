<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Listener;

use OCA\Circles\Events\MembershipsRemovedEvent;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\FormsService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\BeforeGroupDeletedEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\Share\IShare;

/**
 * Updates the linked results files of forms shared with a group or team when users are no longer members of it.
 *
 * @template-implements IEventListener<Event>
 */
class LinkedFileMembershipListener implements IEventListener {
	/** @var array<string, list<string>> users to check when their group is deleted, by group ID */
	private array $membersOfDeletedGroups = [];

	public function __construct(
		private readonly FormsService $formsService,
		private readonly CirclesService $circlesService,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof UserRemovedEvent) {
			$this->formsService->unlinkFilesOfFormerMember(IShare::TYPE_GROUP, [$event->getGroup()->getGID()], $event->getUser()->getUID());
		} elseif ($event instanceof BeforeGroupDeletedEvent) {
			$groupId = $event->getGroup()->getGID();
			$this->membersOfDeletedGroups[$groupId] = $this->formsService->getGroupMembersWithLinkedFile($groupId);
		} elseif ($event instanceof GroupDeletedEvent) {
			$groupId = $event->getGroup()->getGID();
			foreach ($this->membersOfDeletedGroups[$groupId] ?? [] as $userId) {
				$this->formsService->unlinkFilesOfFormerMember(IShare::TYPE_GROUP, [$groupId], $userId);
			}
			unset($this->membersOfDeletedGroups[$groupId]);
		} elseif ($event instanceof MembershipsRemovedEvent) {
			$this->circlesService->clearMembershipCache();
			$teamIds = [];
			foreach ($event->getMemberships() as $membership) {
				$teamIds[$membership->getSingleId()][] = $membership->getCircleId();
			}
			foreach ($teamIds as $memberId => $formerTeamIds) {
				$userId = $this->circlesService->getUserIdOfMember((string)$memberId);
				if ($userId !== null) {
					$this->formsService->unlinkFilesOfFormerMember(IShare::TYPE_CIRCLE, $formerTeamIds, $userId);
				}
			}
		}
	}
}
