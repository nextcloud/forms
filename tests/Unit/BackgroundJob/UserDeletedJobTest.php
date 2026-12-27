<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\BackgroundJob;

use OCA\Forms\BackgroundJob\UserDeletedJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\TeamFormsService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class UserDeletedJobTest extends TestCase {
	private UserDeletedJob $userDeletedJob;
	private FormMapper|MockObject $formMapper;
	private FormsService|MockObject $formsService;
	private TeamFormsService|MockObject $teamFormsService;
	private LoggerInterface|MockObject $logger;

	public function setUp(): void {
		parent::setUp();
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->teamFormsService = $this->createMock(TeamFormsService::class);
		$time = $this->createMock(ITimeFactory::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->userDeletedJob = new UserDeletedJob($this->formMapper, $this->formsService, $this->teamFormsService, $time, $this->logger);
	}

	public function testHandle() {
		$form = $this->createMock(Form::class);
		$this->formMapper->expects($this->once())
			->method('findAllByOwnerId')
			->with('someUser', null, true)
			->willReturn([$form, $form, $form]);
		$this->formMapper->expects($this->never())
			->method('deleteForm');
		$this->formsService->expects($this->exactly(3))
			->method('deleteForm')
			->with($form, Constants::FORM_DELETE_CAUSE_OWNER_DELETED);

		$this->userDeletedJob->run(['owner_id' => 'someUser']);
	}

	public function testKeepsFormsOfTeams(): void {
		$personal = Form::fromParams(['id' => 1, 'ownerId' => 'someUser']);
		$this->formMapper->method('findAllByOwnerId')->willReturn([
			$personal,
			Form::fromParams(['id' => 2, 'ownerId' => 'someUser', 'teamId' => 'team1']),
			Form::fromParams(['id' => 3, 'ownerId' => 'someUser', 'teamId' => 'team1']),
		]);
		$this->formsService->expects($this->once())->method('deleteForm')->with($personal);
		$this->teamFormsService->expects($this->once())->method('reconcileTeam')->with('team1');

		$this->userDeletedJob->run(['owner_id' => 'someUser']);
	}
}
