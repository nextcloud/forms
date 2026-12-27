<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Listener;

use OCA\Forms\Listener\BeforeUserDeletedListener;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\TeamFormsService;
use OCP\IUser;
use OCP\User\Events\BeforeUserDeletedEvent;
use Test\TestCase;

class BeforeUserDeletedListenerTest extends TestCase {
	public function testFinishesTheMovesOutOfTheHomeAndDeletesLinks(): void {
		$teamFormsService = $this->createMock(TeamFormsService::class);
		$teamFormsService->expects($this->once())->method('finishMoves')->with(null, 'alice');

		$formsService = $this->createMock(FormsService::class);
		$formsService->expects($this->once())->method('deleteLinksOfDisabledCreator')->with('alice');

		(new BeforeUserDeletedListener($teamFormsService, $formsService))->handle(new BeforeUserDeletedEvent($this->createConfiguredMock(IUser::class, ['getUID' => 'alice'])));
	}
}
