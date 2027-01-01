<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Listener;

use OCA\Forms\Constants;
use OCA\Forms\Listener\TeamPageListener;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\HeaderImageService;
use OCP\AppFramework\Http\EmptyContentSecurityPolicy;
use OCP\AppFramework\Services\IInitialState;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\EventDispatcher\Event;
use OCP\IRequest;
use OCP\Security\IContentSecurityPolicyManager;
use OCP\Util;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class TeamPageListenerTest extends TestCase {
	public static function dataPages(): array {
		return [
			'list of teams' => [new RenderReferenceEvent(), '/apps/circles/teams', true, true],
			'page of a team' => [new RenderReferenceEvent(), '/apps/circles/teams/team/abc/app/forms/7', true, true],
			'team forms not available' => [new RenderReferenceEvent(), '/apps/circles/teams', false, false],
			'similar address' => [new RenderReferenceEvent(), '/apps/circles/teamsettings', true, false],
			'other app' => [new RenderReferenceEvent(), '/apps/spreed', true, false],
			'no address' => [new RenderReferenceEvent(), false, true, false],
			'other event' => [new Event(), '/apps/circles/teams', true, false],
		];
	}

	#[DataProvider('dataPages')]
	public function testLoadsOnlyOnTeamPages(Event $event, string|false $path, bool $available, bool $loaded): void {
		$circlesService = $this->createMock(CirclesService::class);
		$circlesService->method('areTeamFormsAvailable')->willReturn($available);
		$request = $this->createMock(IRequest::class);
		$request->method('getPathInfo')->willReturn($path);
		$initialState = $this->createMock(IInitialState::class);
		$states = [];
		$initialState->method('provideInitialState')->willReturnCallback(static function (string $key, array $data) use (&$states): void {
			$states[$key] = $data;
		});
		$headerImageService = $this->createMock(HeaderImageService::class);
		$headerImageService->method('getVersions')->with(true)->willReturn(['hidden.webp' => '1']);
		$policyManager = $this->createMock(IContentSecurityPolicyManager::class);
		$policyManager->expects($loaded ? $this->once() : $this->never())->method('addDefaultPolicy')
			->with($this->callback(static function (EmptyContentSecurityPolicy $policy): bool {
				foreach (Constants::VIDEO_PLAYER_ORIGINS as $origin) {
					if (!str_contains($policy->buildPolicy(), $origin)) {
						return false;
					}
				}
				return true;
			}));

		(new TeamPageListener($circlesService, $headerImageService, $policyManager, $initialState, $request))->handle($event);

		if ($loaded) {
			$this->assertContains('forms/js/forms-teamPage', Util::getScripts());
		}
		$this->assertSame($loaded ? ['maxStringLengths' => Constants::MAX_STRING_LENGTHS, 'headerImageVersions' => ['hidden.webp' => '1']] : [], $states);
	}
}
