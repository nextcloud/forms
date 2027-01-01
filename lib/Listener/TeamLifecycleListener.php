<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Listener;

use OCA\Circles\Events\ChangingCircleOwnerEvent;
use OCA\Circles\Events\DestroyingCircleEvent;
use OCA\Circles\Events\MembershipsRemovedEvent;
use OCA\Circles\Model\Member;
use OCA\Forms\BackgroundJob\ReconcileTeamJob;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\TeamFormsService;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Keeps forms in line with their teams: the owner of a team is the stored owner of its forms, the forms of a deleted
 * team and the shares with it are deleted, and members who leave a team lose their favorites and labels on forms they
 * cannot access any more. The stored owner is checked in the background after members left.
 *
 * Errors are logged and not thrown. The team still has its previous owner while the
 * Teams app changes it, so a new owner who is no user of this server is dealt with in the background.
 *
 * @template-implements IEventListener<Event>
 */
class TeamLifecycleListener implements IEventListener {
	public function __construct(
		private readonly TeamFormsService $teamFormsService,
		private readonly CirclesService $circlesService,
		private readonly FormsService $formsService,
		private readonly FormMapper $formMapper,
		private readonly ShareMapper $shareMapper,
		private readonly IJobList $jobList,
		private readonly LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		try {
			if ($event instanceof ChangingCircleOwnerEvent) {
				$owner = $event->getNewOwner();
				$teamId = $event->getCircle()->getSingleId();
				if ($owner->getUserType() === Member::TYPE_USER && $owner->isLocal()) {
					$this->teamFormsService->updateTeamOwner($teamId, $owner->getUserId());
				} else {
					$this->jobList->add(ReconcileTeamJob::class, ['teamId' => $teamId]);
				}
			} elseif ($event instanceof DestroyingCircleEvent) {
				$teamId = $event->getCircle()->getSingleId();
				$isMoved = false;
				try {
					$this->teamFormsService->deleteFormsOfTeam($teamId);
					$isMoved = $this->teamFormsService->finishMoves($teamId);
					$this->formsService->removeFavoritesAndLabelsWithoutAccess($this->formsService->deleteSharesWith(IShare::TYPE_CIRCLE, $teamId));
				} finally {
					if (!$isMoved) {
						$this->circlesService->keepTeamFolder($teamId);
					}
				}
			} elseif ($event instanceof MembershipsRemovedEvent) {
				$formIdsByTeam = [];
				foreach ($event->getMemberships() as $membership) {
					$teamId = $membership->getCircleId();
					$formIdsByTeam[$teamId] ??= $this->shareMapper->findFormIdsByShareWith(IShare::TYPE_CIRCLE, $teamId);
					if ($formIdsByTeam[$teamId] !== []) {
						$this->formsService->removeFavoritesAndLabelsWithoutAccess($formIdsByTeam[$teamId], $this->circlesService->getUserIdOfMember($membership->getSingleId()));
					}
				}
				foreach (array_intersect(array_map(strval(...), array_keys($formIdsByTeam)), $this->formMapper->findOwningTeamIds()) as $teamId) {
					$this->jobList->add(ReconcileTeamJob::class, ['teamId' => $teamId]);
				}
			}
		} catch (Throwable $e) {
			$this->logger->error('Could not update the forms after a change of a team', ['exception' => $e]);
		}
	}
}
