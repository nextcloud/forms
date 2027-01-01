<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\BackgroundJob;

use Exception;
use OCA\Forms\BackgroundJob\SyncSubmissionsWithLinkedFileJob;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\SubmissionService;
use OCA\Forms\Tests\Unit\UserFolderMockTrait;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class SyncSubmissionsWithLinkedFileJobTest extends TestCase {
	use UserFolderMockTrait;

	private SyncSubmissionsWithLinkedFileJob $job;

	private FormMapper|MockObject $formMapper;
	private IRootFolder|MockObject $rootFolder;
	private CirclesService|MockObject $circlesService;
	private SubmissionService|MockObject $submissionService;
	private ITimeFactory|MockObject $timeFactory;
	private LoggerInterface|MockObject $logger;
	private IUserManager|MockObject $userManager;
	private IUserSession|MockObject $userSession;
	private IJobList|MockObject $jobList;

	protected function setUp(): void {
		parent::setUp();

		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->circlesService = $this->createMock(CirclesService::class);
		$this->submissionService = $this->createMock(SubmissionService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->jobList = $this->createMock(IJobList::class);

		$this->job = new SyncSubmissionsWithLinkedFileJob(
			$this->timeFactory,
			$this->formMapper,
			new FilePathHelper($this->rootFolder, $this->createMock(\OCP\Files\IFilenameValidator::class), $this->circlesService, $this->createMock(\OCP\BackgroundJob\IJobList::class)),
			$this->circlesService,
			$this->submissionService,
			$this->logger,
			$this->userManager,
			$this->userSession,
			$this->jobList
		);
	}

	protected function tearDown(): void {
		$this->setRunningFormId(null);
		parent::tearDown();
	}

	public function testLogFatalErrorNamesTheRunningForm(): void {
		$this->setRunningFormId(7);

		$this->logger->expects($this->once())
			->method('error')
			->with($this->anything(), [
				'formId' => 7,
				'message' => 'Allowed memory size exhausted',
			]);

		self::invokePrivate($this->job, 'logFatalError', [['type' => E_ERROR, 'message' => 'Allowed memory size exhausted', 'file' => 'Worksheet.php', 'line' => 1]]);
	}

	public function testLogFatalErrorIgnoresOtherErrors(): void {
		$this->setRunningFormId(7);

		$this->logger->expects($this->never())
			->method('error');

		self::invokePrivate($this->job, 'logFatalError', [['type' => E_WARNING, 'message' => 'warning', 'file' => 'Worksheet.php', 'line' => 1]]);
		self::invokePrivate($this->job, 'logFatalError', [null]);
	}

	public function testLogFatalErrorIgnoresFinishedSync(): void {
		$this->formMapper->method('findById')
			->willThrowException(new NotFoundException());

		$this->logger->expects($this->never())
			->method('error');

		$this->job->run(['form_id' => 7]);
		self::invokePrivate($this->job, 'logFatalError', [['type' => E_ERROR, 'message' => 'Allowed memory size exhausted', 'file' => 'Worksheet.php', 'line' => 1]]);
	}

	public function testOnShutdownReleasesReservedMemory(): void {
		$reservedMemory = new \ReflectionProperty(SyncSubmissionsWithLinkedFileJob::class, 'reservedMemory');
		$reservedMemory->setValue(null, 'reserve');
		error_clear_last();

		$this->logger->expects($this->never())
			->method('error');

		self::invokePrivate($this->job, 'onShutdown');

		$this->assertNull($reservedMemory->getValue());
	}

	private function setRunningFormId(?int $formId): void {
		(new \ReflectionProperty(SyncSubmissionsWithLinkedFileJob::class, 'runningFormId'))->setValue(null, $formId);
	}

	public static function dataRunSuccessfulSync(): array {
		return [
			'texts' => [false],
			'technical keys' => [true],
		];
	}

	/**
	 * @dataProvider dataRunSuccessfulSync
	 */
	public function testRunSuccessfulSync(bool $technicalKeys): void {
		$formId = 1;
		$argument = ['form_id' => $formId, 'attempt' => 1];
		$form = $this->getForm($formId);
		$form->setFileTechnicalKeys($technicalKeys);

		$this->formMapper->expects($this->once())
			->method('findById')
			->with($formId)
			->willReturn($form);

		$user = $this->createMock(IUser::class);
		$this->userManager->expects($this->once())
			->method('get')
			->with('owner_name')
			->willReturn($user);

		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn(null);

		$file = $this->createMock(File::class);
		$file->method('getExtension')->willReturn('csv');
		$this->mockLinkedNode($file);

		$this->submissionService->expects($this->once())
			->method('getSubmissionsData')
			->with($form, 'csv', $file, $technicalKeys)
			->willReturn('submissions');
		$file->expects($this->once())
			->method('putContent')
			->with('submissions');

		$this->job->run($argument);
	}

	public static function dataRunSkipsNodeNotMatchingTheFileFormat(): array {
		return [
			'file of another format' => [File::class, 'txt'],
			'folder' => [Folder::class, ''],
		];
	}

	/**
	 * @dataProvider dataRunSkipsNodeNotMatchingTheFileFormat
	 */
	public function testRunSkipsNodeNotMatchingTheFileFormat(string $nodeClass, string $extension): void {
		$formId = 1;
		$form = $this->getForm($formId);

		$this->formMapper->method('findById')->willReturn($form);

		$node = $this->createMock($nodeClass);
		$node->method('getExtension')->willReturn($extension);
		$this->mockLinkedNode($node);

		$this->submissionService->expects($this->never())->method('writeFileToCloud');
		$this->submissionService->expects($this->never())->method('getSubmissionsData');
		$this->jobList->expects($this->never())->method('scheduleAfter');
		$this->logger->expects($this->once())
			->method('notice')
			->with('Form {formId} is linked to a node that is not a {fileFormat} file anymore, skipping synchronization', [
				'formId' => $formId,
				'fileFormat' => 'csv',
			]);

		$this->job->run(['form_id' => $formId, 'attempt' => 1]);
	}

	public function testRunLinkedFileNotFound(): void {
		$formId = 1;
		$this->formMapper->method('findById')->willReturn($this->getForm($formId));
		$this->mockLinkedNode(null);

		$this->submissionService->expects($this->never())->method('getSubmissionsData');
		$this->logger->expects($this->once())
			->method('notice')
			->with('Form {formId} linked to a file that doesn\'t exist anymore', ['formId' => $formId]);

		$this->job->run(['form_id' => $formId, 'attempt' => 1]);
	}

	public function testRunNotFoundException(): void {
		$formId = 1;
		$argument = ['form_id' => $formId, 'attempt' => 1];

		$this->formMapper->expects($this->once())
			->method('findById')
			->with($formId)
			->willThrowException(new NotFoundException('Test exception'));

		$this->logger->expects($this->once())
			->method('notice')
			->with('Form {formId} linked to a file that doesn\'t exist anymore', ['formId' => $formId]);

		$this->job->run($argument);
	}

	public function testRunDeletedFormIsNotRetried(): void {
		$formId = 1;

		$this->formMapper->expects($this->once())
			->method('findById')
			->with($formId)
			->willThrowException(new DoesNotExistException('Test exception'));

		$this->logger->expects($this->once())
			->method('info')
			->with('Form {formId} does not exist anymore, skipping synchronization', ['formId' => $formId]);
		$this->logger->expects($this->never())->method('warning');
		$this->jobList->expects($this->never())->method('scheduleAfter');

		$this->job->run(['form_id' => $formId, 'attempt' => 1]);
	}

	public function testRunIsRepeatedWhileTheTeamFolderIsNotAvailable(): void {
		$this->formMapper->method('findById')->willReturn(Form::fromParams(['id' => 1, 'ownerId' => 'owner', 'teamId' => 'team1', 'fileId' => 5, 'fileFormat' => 'csv']));
		$this->jobList->expects($this->once())->method('scheduleAfter')
			->with(SyncSubmissionsWithLinkedFileJob::class, $this->anything(), ['form_id' => 1, 'attempt' => 2]);

		$this->job->run(['form_id' => 1]);
	}

	public function testRunThrowableException(): void {
		$formId = 1;
		$argument = ['form_id' => $formId, 'attempt' => 1];
		$form = $this->getForm($formId);

		$this->formMapper->expects($this->once())
			->method('findById')
			->with($formId)
			->willReturn($form);

		$file = $this->createMock(File::class);
		$file->method('getExtension')->willReturn('csv');
		$this->mockLinkedNode($file);

		$this->submissionService->expects($this->once())
			->method('getSubmissionsData')
			->willThrowException(new Exception('Test exception'));

		$this->logger->expects($this->once())
			->method('warning')
			->with(
				'Failed to synchronize form {formId} with the file (attempt {attempt} of {maxAttempts}), reason: {message}',
				[
					'formId' => $formId,
					'message' => 'Test exception',
					'attempt' => 1,
					'maxAttempts' => SyncSubmissionsWithLinkedFileJob::MAX_ATTEMPTS
				]
			);

		$this->jobList->expects($this->once())
			->method('scheduleAfter')
			->with(
				SyncSubmissionsWithLinkedFileJob::class,
				$this->anything(),
				['form_id' => $formId, 'attempt' => 2]
			);

		$this->job->run($argument);
	}

	public function testMaxAttemptsReached(): void {
		$formId = 1;
		$argument = ['form_id' => $formId, 'attempt' => SyncSubmissionsWithLinkedFileJob::MAX_ATTEMPTS];
		$form = $this->getForm($formId);

		$this->formMapper->expects($this->once())
			->method('findById')
			->with($formId)
			->willReturn($form);

		$file = $this->createMock(File::class);
		$file->method('getExtension')->willReturn('csv');
		$this->mockLinkedNode($file);

		$this->submissionService->expects($this->once())
			->method('getSubmissionsData')
			->willThrowException(new Exception('Test exception'));

		$this->jobList->expects($this->never())->method('scheduleAfter');

		$this->job->run($argument);
	}

	private function mockLinkedNode(?Node $node): void {
		$userFolder = $this->createUserFolderMock();
		$userFolder->expects($this->once())
			->method('getFirstNodeById')
			->with(42)
			->willReturn($node);
		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('owner_name')
			->willReturn($userFolder);
	}

	private function getForm(int $formId): Form {
		$form = new Form();
		$form->setId($formId);
		$form->setFileFormat('csv');
		$form->setOwnerId('owner_name');
		$form->setFileId(42);

		return $form;
	}
}
