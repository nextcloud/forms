<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\BackgroundJob;

use OCA\Forms\BackgroundJob\DeleteQuestionFoldersJob;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\CirclesService;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class DeleteQuestionFoldersJobTest extends TestCase {
	public function testDeletesTheFilesLaterWhileTheTeamFolderIsNotAvailable(): void {
		$form = Form::fromParams(['id' => 42, 'ownerId' => 'owner', 'teamId' => 'team1']);
		$formMapper = $this->createMock(FormMapper::class);
		$formMapper->method('findById')->with(42, true)->willReturn($form);
		$filePathHelper = $this->createMock(FilePathHelper::class);
		$filePathHelper->method('getAllFormFolders')->willThrowException(new TeamFolderNotAvailableException());
		$filePathHelper->expects($this->once())->method('deleteFilesLater')->with($form);
		$circlesService = $this->createMock(CirclesService::class);
		$circlesService->expects($this->once())->method('clearCache');

		$job = new DeleteQuestionFoldersJob($this->createMock(ITimeFactory::class), $formMapper, $filePathHelper, $circlesService, $this->createMock(LoggerInterface::class));
		$job->run(['formId' => 42, 'questionId' => 1]);
	}
}
