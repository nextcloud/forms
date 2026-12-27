<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\BackgroundJob;

use OCA\Forms\BackgroundJob\CleanUpFormAccessJob;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Share;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\FormsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class CleanUpFormAccessJobTest extends TestCase {
	private FormMapper&MockObject $formMapper;
	private FormsService&MockObject $formsService;
	private CirclesService&MockObject $circlesService;
	private CleanUpFormAccessJob $job;

	protected function setUp(): void {
		parent::setUp();
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->circlesService = $this->createMock(CirclesService::class);
		$this->circlesService->expects($this->once())->method('clearCache');
		$this->job = new CleanUpFormAccessJob($this->createMock(ITimeFactory::class), $this->formMapper, $this->formsService, $this->circlesService);
	}

	public function testRunChecksEveryUserOfTheRemovedShare(): void {
		$form = new Form();
		$this->formMapper->method('findById')->with(42)->willReturn($form);
		$this->formsService->expects($this->once())
			->method('removeFormFavoritesAndLabelsWithoutAccess')
			->with($form, $this->callback(fn (Share $share) => $share->getShareType() === IShare::TYPE_GROUP && $share->getShareWith() === 'group'), null, true);

		$this->job->run(['formId' => 42, 'shareType' => IShare::TYPE_GROUP, 'shareWith' => 'group', 'userId' => null]);
	}

	public function testRunWithoutRemovedShare(): void {
		$form = new Form();
		$this->formMapper->method('findById')->willReturn($form);
		$this->formsService->expects($this->once())
			->method('removeFormFavoritesAndLabelsWithoutAccess')
			->with($form, null, 'former', true);

		$this->job->run(['formId' => 42, 'shareType' => null, 'shareWith' => null, 'userId' => 'former']);
	}

	public function testRunSkipsDeletedForm(): void {
		$this->formMapper->method('findById')->willThrowException(new DoesNotExistException('gone'));
		$this->formsService->expects($this->never())->method('removeFormFavoritesAndLabelsWithoutAccess');

		$this->job->run(['formId' => 42, 'shareType' => null, 'shareWith' => null, 'userId' => null]);
	}
}
