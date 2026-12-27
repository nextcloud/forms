<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\AuditLog\AuditLogger;
use OCA\Forms\AuditLog\Operation;
use OCA\Forms\BackgroundJob\MoveFormFilesJob;
use OCA\Forms\BackgroundJob\ReshareTeamFilesJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Option;
use OCA\Forms\Db\OptionMapper;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Db\Share;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Db\UploadedFile;
use OCA\Forms\Db\UploadedFileMapper;
use OCA\Forms\Exception\TeamFolderNotAvailableException;
use OCA\Forms\Helper\FilePathHelper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\FormColorService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\MediaService;
use OCA\Forms\Service\TeamFormsService;
use OCA\Forms\Service\UploadedFilesShareService;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class TeamFormsServiceTest extends TestCase {
	private FormMapper|MockObject $formMapper;
	private ShareMapper|MockObject $shareMapper;
	private QuestionMapper|MockObject $questionMapper;
	private OptionMapper|MockObject $optionMapper;
	private UploadedFileMapper|MockObject $uploadedFileMapper;
	private CirclesService|MockObject $circlesService;
	private FormsService|MockObject $formsService;
	private MediaService|MockObject $mediaService;
	private FormColorService|MockObject $formColorService;
	private UploadedFilesShareService|MockObject $uploadedFilesShareService;
	private FilePathHelper|MockObject $filePathHelper;
	private AuditLogger|MockObject $auditLogger;
	private IJobList|MockObject $jobList;
	private IAppConfig|MockObject $appConfig;
	private TeamFormsService $service;

	private SubmissionMapper|MockObject $submissionMapper;
	private bool $available = true;
	private bool $isUnchanged = true;
	private bool $mayOwn = true;
	private ?bool $exists = true;
	private ?string $highestRanked = null;
	/** @var array<string, array<string, ?int>> level by team and user */
	private array $levels = ['team1' => ['member' => 1, 'other' => 1, 'unknown' => null], 'team2' => ['member' => 1]];
	/** @var list<?string> teams without a team folder */
	private array $withoutStorage = [];
	/** @var list<string> addresses of files outside the team folder */
	private array $foreignUrls = [];

	protected function setUp(): void {
		parent::setUp();
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formMapper->method('writeLockUnchanged')->willReturnCallback(fn (): bool => $this->isUnchanged);
		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->questionMapper = $this->createMock(QuestionMapper::class);
		$this->optionMapper = $this->createMock(OptionMapper::class);
		$this->submissionMapper = $this->createMock(SubmissionMapper::class);
		$this->uploadedFileMapper = $this->createMock(UploadedFileMapper::class);
		$this->circlesService = $this->createMock(CirclesService::class);
		$this->circlesService->method('areTeamFormsAvailable')->willReturnCallback(fn (): bool => $this->available);
		$this->circlesService->method('canOwnForms')->willReturnCallback(fn (): bool => $this->mayOwn);
		$this->circlesService->method('getTeamOwnerId')->willReturnCallback(static fn (string $teamId): string => $teamId . 'Owner');
		$this->circlesService->method('teamExists')->willReturnCallback(fn (): ?bool => $this->exists);
		$this->circlesService->method('getHighestRankedUserId')->willReturnCallback(fn (): ?string => $this->highestRanked);
		$this->circlesService->method('getUserLevel')
			->willReturnCallback(fn (string $teamId, string $userId): ?int => array_key_exists($userId, $this->levels[$teamId]) ? $this->levels[$teamId][$userId] : 0);
		$this->formsService = $this->createMock(FormsService::class);
		$this->formsService->method('isOwningTeam')
			->willReturnCallback(static fn (Form $form, int $type, string $with): bool => $form->getTeamId() !== null && $type === IShare::TYPE_CIRCLE && $with === $form->getTeamId());
		$this->mediaService = $this->createMock(MediaService::class);
		$this->mediaService->method('isAllowedOnForm')
			->willReturnCallback(fn (Form $form, ?string $url): bool => !in_array($url, $this->foreignUrls, true));
		$this->formColorService = $this->createMock(FormColorService::class);
		$this->uploadedFilesShareService = $this->createMock(UploadedFilesShareService::class);
		$this->filePathHelper = $this->createMock(FilePathHelper::class);
		$this->filePathHelper->method('hasStorage')->willReturnCallback(fn (Form $form): bool => !in_array($form->getTeamId(), $this->withoutStorage, true));
		$this->auditLogger = $this->createMock(AuditLogger::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$this->service = new TeamFormsService(
			$this->createMock(IDBConnection::class),
			$this->formMapper,
			$this->shareMapper,
			$this->questionMapper,
			$this->optionMapper,
			$this->submissionMapper,
			$this->uploadedFileMapper,
			$this->circlesService,
			$this->formsService,
			$this->mediaService,
			$this->formColorService,
			$this->uploadedFilesShareService,
			$this->filePathHelper,
			$this->auditLogger,
			$this->jobList,
			$this->appConfig,
			$l10n,
			$this->createMock(LoggerInterface::class),
		);
	}

	private static function createForm(array $values = []): Form {
		return Form::fromParams($values + ['id' => 42, 'ownerId' => 'member', 'title' => 'Form']);
	}

	private static function createShare(int $id, int $type, string $with, ?string $createdBy = null): Share {
		$share = Share::fromParams(['id' => $id, 'formId' => 42, 'shareType' => $type, 'shareWith' => $with, 'createdBy' => $createdBy]);
		$share->setPermissions([Constants::PERMISSION_SUBMIT, Constants::PERMISSION_RESULTS]);
		return $share;
	}

	public function testInsertFormSharesItWithTheTeam(): void {
		$form = Form::fromParams(['ownerId' => 'team1Owner', 'teamId' => 'team1']);
		$this->formMapper->expects($this->once())->method('insert')->with($form)->willReturnCallback(static function (Form $form): Form {
			$form->setId(7);
			return $form;
		});
		$isTeamShare = static fn (Share $share): bool => [$share->getFormId(), $share->getShareType(), $share->getShareWith()] === [7, IShare::TYPE_CIRCLE, 'team1'];
		$this->shareMapper->expects($this->once())->method('insert')->with($this->callback($isTeamShare));
		$this->formsService->expects($this->once())->method('notifyNewShares')->with($form, $this->callback($isTeamShare));

		$this->service->insertForm($form);
	}

	public function testInsertFormNotifiesNobodyIfSharingFails(): void {
		$this->shareMapper->method('insert')->willThrowException(new \RuntimeException());
		$this->formsService->expects($this->never())->method('notifyNewShares');

		$this->expectException(\RuntimeException::class);
		$this->service->insertForm(self::createForm(['teamId' => 'team1']));
	}

	public function testCreateForm(): void {
		$form = Form::fromParams(['ownerId' => 'member', 'title' => '']);
		$this->formsService->expects($this->once())->method('createEmptyForm')->with('member')->willReturn($form);
		$this->formColorService->expects($this->once())->method('updateColor')->with($form);
		$this->formMapper->expects($this->once())->method('insert')->with($form)->willReturnCallback(static function (Form $form): Form {
			$form->setId(7);
			return $form;
		});
		$this->shareMapper->expects($this->once())->method('insert')->with($this->callback(static fn (Share $share): bool => $share->getFormId() === 7 && $share->getShareWith() === 'team1'));
		$this->formsService->expects($this->once())->method('notifyNewShares')->with($form, $this->callback(static fn (Share $share): bool => $share->getShareWith() === 'team1'));
		$this->auditLogger->expects($this->once())->method('log')
			->with(Operation::FormCreated, 'Form %s was created by "%s"', ['formId' => 7, 'createdBy' => 'member', 'sourceFormId' => null, 'teamId' => 'team1']);

		$this->assertSame($form, $this->service->createForm('team1', 'member'));
		$this->assertSame(['team1', 'team1Owner', 'member'], [$form->getTeamId(), $form->getOwnerId(), $form->getCreatedBy()]);
	}

	public function testCreateFormNeedsAMember(): void {
		$this->formsService->method('createEmptyForm')->willReturn(new Form());
		$this->formMapper->expects($this->never())->method('insert');

		$this->expectException(OCSForbiddenException::class);
		$this->service->createForm('team1', 'outsider');
	}

	#[DataProvider('dataRenameForm')]
	public function testRenameForm(?array $headerImage, int $colorUpdates): void {
		$form = self::createForm(['headerImage' => $headerImage]);
		$this->formsService->expects($this->once())->method('checkFormLock')->with($form);
		$this->formsService->expects($this->once())->method('syncFormUploadFolderName')->with($form);
		$this->formColorService->expects($this->exactly($colorUpdates))->method('updateColor');
		$this->formMapper->expects($this->once())->method('update')->with($form);

		$this->service->renameForm($form, 'Summer party');
		$this->assertSame('Summer party', $form->getTitle());
	}

	public function testAnArchivedFormCannotBeRenamed(): void {
		$this->formsService->method('isFormArchived')->willReturn(true);
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException(OCSForbiddenException::class);
		$this->service->renameForm(self::createForm(), 'Summer party');
	}

	public static function dataRenameForm(): array {
		return ['colour of the title' => [null, 1], 'colour of the image' => [['library' => 'sea'], 0]];
	}

	public function testAssignToTeam(): void {
		$form = self::createForm();
		$this->service->assignToTeam($form, 'team1', 'member');

		$this->assertSame(['team1', 'team1Owner', 'member'], [$form->getTeamId(), $form->getOwnerId(), $form->getCreatedBy()]);
	}

	public function testAssignToTeamRefusesTheCopyOfALockedForm(): void {
		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('Form is locked');
		$this->service->assignToTeam(self::createForm(['id' => 43]), 'team1', 'member', self::createForm(['lockedBy' => 'other', 'lockedUntil' => time() + 100]));
	}

	public function testAssignToTeamChecksTheQuestionsOfTheSource(): void {
		$this->withoutStorage = ['team1'];
		$this->questionMapper->expects($this->once())->method('findByForm')->with(42)
			->willReturn([Question::fromParams(['id' => 1, 'formId' => 42, 'type' => Constants::ANSWER_TYPE_FILE])]);

		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('The team needs a team folder');
		$this->service->assignToTeam(self::createForm(['id' => 43]), 'team1', 'member', self::createForm());
	}

	public static function dataRefusedTeams(): array {
		return [
			'not available' => ['member', false, true, OCSForbiddenException::class],
			'no member' => ['stranger', true, true, OCSForbiddenException::class],
			'unknown level' => ['unknown', true, true, OCSForbiddenException::class],
			'team that cannot own forms' => ['member', true, false, OCSBadRequestException::class],
		];
	}

	#[DataProvider('dataRefusedTeams')]
	public function testMoveToTeamIsRefused(string $userId, bool $available, bool $mayOwn, string $exception): void {
		$this->available = $available;
		$this->mayOwn = $mayOwn;
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException($exception);
		$this->service->moveToTeam(self::createForm(['ownerId' => $userId]), 'team1', $userId);
	}

	public static function dataLocks(): array {
		return [
			'other user' => ['other', time() + 100],
			'permanent' => ['member', 0],
		];
	}

	#[DataProvider('dataLocks')]
	public function testLockedFormsAreNotMoved(string $lockedBy, int $lockedUntil): void {
		$form = self::createForm(['lockedBy' => $lockedBy, 'lockedUntil' => $lockedUntil]);
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException(OCSForbiddenException::class);
		$this->service->moveToTeam($form, 'team1', 'member');
	}

	public function testAFormThatWasMovedMeanwhileIsNotMoved(): void {
		$this->isUnchanged = false;
		$this->formMapper->expects($this->never())->method('update');
		$this->shareMapper->expects($this->never())->method('insert');
		$this->jobList->expects($this->never())->method('add');

		$this->expectException(OCSForbiddenException::class);
		$this->service->moveToTeam(self::createForm(), 'team1', 'member');
	}

	public function testMoveToTeam(): void {
		$form = self::createForm(['lockedBy' => 'member', 'lockedUntil' => time() + 100]);
		$userShare = self::createShare(1, IShare::TYPE_USER, 'someone');
		$teamShare = self::createShare(2, IShare::TYPE_CIRCLE, 'team1');
		$this->shareMapper->method('findByForm')->willReturn([$userShare, $teamShare]);
		$this->shareMapper->expects($this->once())->method('delete')->with($teamShare);
		$this->shareMapper->expects($this->once())->method('update')->with($userShare);
		$this->shareMapper->expects($this->once())->method('insert')->with($this->callback(function (Share $share): bool {
			$this->assertSame([42, IShare::TYPE_CIRCLE, 'team1', null], [$share->getFormId(), $share->getShareType(), $share->getShareWith(), $share->getCreatedBy()]);
			$this->assertEqualsCanonicalizing(Constants::PERMISSIONS_TEAM_MEMBER, $share->getPermissions());
			return true;
		}));
		$this->formMapper->expects($this->once())->method('update')->with($form);
		$this->jobList->expects($this->never())->method('add');
		$this->auditLogger->expects($this->once())->method('log')->with(Operation::FormTeamChanged);
		$logged = [];
		$this->auditLogger->method('logShare')->willReturnCallback(function (Operation $operation) use (&$logged): void {
			$logged[] = $operation;
		});
		$this->formsService->expects($this->once())->method('removeFormFavoritesAndLabelsWithoutAccess')->with($form);
		$this->formsService->expects($this->once())->method('notifyNewShares')->with($form, $this->callback(static fn (Share $share): bool => $share->getShareWith() === 'team1'));
		$this->uploadedFilesShareService->expects($this->never())->method('addAllForForm');

		$this->service->moveToTeam($form, 'team1', 'member');

		$this->assertSame(['team1', 'team1Owner', 'member'], [$form->getTeamId(), $form->getOwnerId(), $form->getCreatedBy()]);
		$this->assertSame([null, null], [$form->getLockedBy(), $form->getLockedUntil()]);
		$this->assertSame('member', $userShare->getCreatedBy());
		$this->assertSame([Operation::ShareUpdated, Operation::ShareDeleted, Operation::ShareCreated], $logged);
	}

	public function testMoveBetweenTeamsKeepsOnlyCreatorsWhoAreMembers(): void {
		$form = self::createForm(['teamId' => 'team1', 'ownerId' => 'team1Owner', 'createdBy' => 'other']);
		$oldTeamShare = self::createShare(1, IShare::TYPE_CIRCLE, 'team1');
		$memberShare = self::createShare(2, IShare::TYPE_USER, 'a', 'member');
		$otherShare = self::createShare(3, IShare::TYPE_USER, 'b', 'other');
		$this->shareMapper->method('findByForm')->willReturn([$oldTeamShare, $memberShare, $otherShare]);
		$this->shareMapper->expects($this->once())->method('delete')->with($oldTeamShare);
		$this->shareMapper->expects($this->once())->method('update')->with($otherShare);

		$this->service->moveToTeam($form, 'team2', 'member');

		$this->assertSame(['team2', 'team2Owner', null], [$form->getTeamId(), $form->getOwnerId(), $form->getCreatedBy()]);
		$this->assertSame('member', $memberShare->getCreatedBy());
		$this->assertNull($otherShare->getCreatedBy());
	}

	public function testMoveDeletesLinksThatLoseTheirDisabledCreator(): void {
		$form = self::createForm(['teamId' => 'team1', 'ownerId' => 'team1Owner']);
		$keptLink = self::createShare(1, IShare::TYPE_LINK, 'kept', 'member');
		$link = self::createShare(2, IShare::TYPE_LINK, 'lost', 'other');
		$this->shareMapper->method('findByForm')->willReturn([$keptLink, $link]);
		$this->formsService->method('isLinkOfDisabledCreator')->willReturn(true);
		$this->shareMapper->expects($this->once())->method('delete')->with($link);
		$this->shareMapper->expects($this->never())->method('update');

		$this->service->moveToTeam($form, 'team2', 'member');
	}

	public function testMoveToUser(): void {
		$form = self::createForm(['teamId' => 'team1', 'ownerId' => 'team1Owner', 'createdBy' => 'other', 'fileId' => 5]);
		$teamShare = self::createShare(1, IShare::TYPE_CIRCLE, 'team1');
		$otherShare = self::createShare(2, IShare::TYPE_USER, 'b', 'other');
		$this->shareMapper->method('findByForm')->willReturn([$teamShare, $otherShare]);
		$this->shareMapper->expects($this->once())->method('delete')->with($teamShare);
		$this->shareMapper->expects($this->never())->method('insert');
		$argument = ['formId' => 42, 'sourceOwnerId' => 'team1Owner', 'sourceTeamId' => 'team1', 'attempt' => 1];
		$this->jobList->expects($this->once())->method('add')->with(MoveFormFilesJob::class, $argument);
		$this->appConfig->expects($this->once())->method('setAppValueArray')->with('moveFiles_42', $argument, true);

		$this->service->moveToUser($form, 'admin');

		$this->assertSame([null, 'admin', null], [$form->getTeamId(), $form->getOwnerId(), $form->getCreatedBy()]);
		$this->assertTrue($form->isMovingFiles());
		$this->assertNull($otherShare->getCreatedBy());
	}

	public function testAFormWithoutFilesIsSharedByItsNewOwner(): void {
		$form = self::createForm(['teamId' => 'team1', 'ownerId' => 'team1Owner']);
		$this->jobList->expects($this->never())->method('add');
		$this->formsService->expects($this->never())->method('notifyNewShares');
		$this->uploadedFilesShareService->expects($this->once())->method('addAllForForm')->with($form);

		$this->service->moveToUser($form, 'admin');
	}

	public static function dataUnavailableTeamFolder(): array {
		return [
			'file question' => [false, [42], null, true],
			'linked spreadsheet' => [false, [], 5, true],
			'no files' => [false, [], null, false],
			'the team has no folder, and the form no files' => [true, [42], null, false],
		];
	}

	#[DataProvider('dataUnavailableTeamFolder')]
	public function testFilesInAnUnavailableTeamFolderAreNotLeftBehind(bool $isWithoutFolder, array $formIdsWithFiles, ?int $fileId, bool $refused): void {
		$this->withoutStorage = ['team1'];
		$this->circlesService->method('isWithoutTeamFolder')->with('team1')->willReturn($isWithoutFolder);
		$this->questionMapper->method('findFormIdsWithType')->willReturn($formIdsWithFiles);
		$this->formMapper->expects($refused ? $this->never() : $this->once())->method('update');
		$this->jobList->expects($this->never())->method('add');

		if ($refused) {
			$this->expectException(OCSForbiddenException::class);
		}
		$this->service->moveToUser(self::createForm(['teamId' => 'team1', 'fileId' => $fileId]), 'admin');
	}

	public static function dataFilesLeftBehind(): array {
		return [
			'answers with files' => [true, null, 'moveToUser'],
			'linked spreadsheet' => [false, 5, 'moveToUser'],
			'to another team' => [true, null, 'moveToTeam'],
		];
	}

	private function moveWithoutTeamFolder(bool $hasAnswersWithFiles, ?int $fileId, string $method, bool $acceptFileLoss): Form {
		$this->withoutStorage = ['team1'];
		$this->circlesService->method('isWithoutTeamFolder')->with('team1')->willReturn(true);
		$this->submissionMapper->method('hasAnswersWithFiles')->with(42)->willReturn($hasAnswersWithFiles);
		$this->filePathHelper->method('getStorageFolder')->willReturn($this->createMock(Folder::class));
		$form = self::createForm(['teamId' => 'team1', 'fileId' => $fileId, 'fileFormat' => $fileId === null ? null : 'csv']);
		if ($method === 'moveToUser') {
			$this->service->moveToUser($form, 'member', $acceptFileLoss);
		} else {
			$this->service->moveToTeam($form, 'team2', 'member', $acceptFileLoss);
		}
		return $form;
	}

	#[DataProvider('dataFilesLeftBehind')]
	public function testFilesAreNotLeftBehindWithoutApproval(bool $hasAnswersWithFiles, ?int $fileId, string $method): void {
		$this->formMapper->expects($this->never())->method('update');

		$this->expectException(OCSException::class);
		$this->expectExceptionCode(Http::STATUS_CONFLICT);
		$this->moveWithoutTeamFolder($hasAnswersWithFiles, $fileId, $method, false);
	}

	#[DataProvider('dataFilesLeftBehind')]
	public function testFilesAreLeftBehindWithApproval(bool $hasAnswersWithFiles, ?int $fileId, string $method): void {
		$this->formMapper->expects($this->once())->method('update');
		$this->jobList->expects($this->never())->method('add');

		$form = $this->moveWithoutTeamFolder($hasAnswersWithFiles, $fileId, $method, true);
		$this->assertSame($method === 'moveToUser' ? null : 'team2', $form->getTeamId());
		$this->assertNull($form->getFileId());
		$this->assertNull($form->getFileFormat());
		$this->assertFalse($form->isMovingFiles());
	}

	public function testMoveFilesLeavesOutDeletedAnswers(): void {
		$deletedSubmission = $this->createFolder('/s/Forms/42 - Form/6');
		$deletedSubmission->expects($this->once())->method('delete');
		$deletedQuestion = $this->createFolder('/s/Forms/42 - Form/7/1 - ID card');
		$deletedQuestion->expects($this->once())->method('delete');
		$question = $this->createFolder('/s/Forms/42 - Form/7/2 - Photo');
		$question->expects($this->never())->method('delete');
		$submission = $this->createFolder('/s/Forms/42 - Form/7', ['1 - ID card' => $deletedQuestion, '2 - Photo' => $question]);
		$submission->expects($this->never())->method('delete');
		$submission->expects($this->once())->method('move');
		$other = $this->createFolder('/s/Forms/42 - Form/notes');
		$other->expects($this->never())->method('delete');
		$isListed = false;
		$this->submissionMapper->method('findIdsByForm')->with(42)->willReturnCallback(function () use (&$isListed): array {
			$this->assertTrue($isListed, 'The submissions are loaded before the folders');
			return [7];
		});
		$this->questionMapper->method('findByForm')->with(42)->willReturn([Question::fromParams(['id' => 2, 'formId' => 42])]);
		$formFolder = $this->createMock(Folder::class);
		$formFolder->method('getDirectoryListing')->willReturnCallback(static function () use (&$isListed, $deletedSubmission, $submission, $other): array {
			$isListed = true;
			return [$deletedSubmission, $submission, $other];
		});
		$deletedMeanwhile = $this->createFolder('/t/Forms/42 - Form/8');
		$deletedMeanwhile->expects($this->once())->method('delete');
		$movedFolder = $this->createFolder('/t/Forms/42 - Form', ['8' => $deletedMeanwhile]);
		$this->filePathHelper->method('getAllFormFolders')->willReturnCallback(static fn (Form $of): array => [$of->getTeamId() === null ? $formFolder : $movedFolder]);
		$this->filePathHelper->method('getUploadFolder')->willReturn($this->createFolder('/t/Forms/42 - Form'));
		$form = self::createForm(['teamId' => 'team1']);
		$this->filePathHelper->method('getStorageFolder')->willReturnCallback(function (Form $of) use ($form): Folder {
			$folder = $this->createMock(Folder::class);
			$folder->method('getId')->willReturn($of === $form ? 2 : 1);
			return $folder;
		});

		$this->service->moveFiles($form, self::createForm());
	}

	public function testMoveFilesWithinTheSameStorageChangesNothing(): void {
		$storage = $this->createMock(Folder::class);
		$storage->method('getId')->willReturn(1);
		$this->filePathHelper->method('getStorageFolder')->willReturn($storage);
		$this->filePathHelper->expects($this->never())->method('getAllFormFolders');
		$this->uploadedFilesShareService->expects($this->never())->method('removeAllForForm');
		$form = self::createForm(['teamId' => 'team1', 'fileId' => 5]);

		$this->service->moveFiles($form, self::createForm(['teamId' => 'team1']));

		$this->assertSame(5, $form->getFileId());
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testDeleteFilesWithoutAnswers(bool $isMovingFiles): void {
		$form = self::createForm(['ownerId' => 'other']);
		$storedAs = self::createForm();
		if ($isMovingFiles) {
			$form->lockForMovingFiles();
		}
		$deleted = $this->createFolder('/member/files/Forms/42 - Form/6');
		$deleted->expects($isMovingFiles ? $this->never() : $this->once())->method('delete');
		$kept = $this->createFolder('/member/files/Forms/42 - Form/7');
		$kept->expects($this->never())->method('delete');
		$answers = $this->createFolder('/member/files/Forms/42 - Form/2026/1 - ID card');
		$answers->expects($isMovingFiles ? $this->never() : $this->once())->method('delete');
		$document = $this->createFile('/member/files/Forms/42 - Form/2026/Minutes.md');
		$document->expects($this->never())->method('delete');
		$ownFolder = $this->createFolder('/member/files/Forms/42 - Form/2026', ['1 - ID card' => $answers, 'Minutes.md' => $document]);
		$ownFolder->expects($this->never())->method('delete');
		$this->submissionMapper->method('findIdsByForm')->with(42)->willReturn([7]);
		$this->filePathHelper->method('getAllFormFolders')->with($storedAs)->willReturn([$this->createFolder('/member/files/Forms/42 - Form', ['6' => $deleted, '7' => $kept, '2026' => $ownFolder])]);

		$this->service->deleteFilesWithoutAnswers($form, $storedAs);
	}

	/** @return array<string, array{?int, bool|class-string<\Throwable>, bool}> the linked file, whether it is in the storage or why that is not available, whether it stays linked */
	public static function dataMissingLinkedFile(): array {
		return [
			'no linked file' => [null, NotFoundException::class, false],
			'in the storage' => [5, true, true],
			'not in the storage' => [5, false, false],
			'no storage' => [5, NotFoundException::class, false],
		];
	}

	#[DataProvider('dataMissingLinkedFile')]
	public function testUnlinkMissingFile(?int $fileId, bool|string $storage, bool $isLinked): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('getFirstNodeById')->willReturn($storage === true ? $this->createFile('/team/Results.csv') : null);
		$this->filePathHelper->method('getStorageFolder')->willReturnCallback(static fn (): Folder => is_string($storage) ? throw new $storage() : $folder);
		$form = self::createForm(['teamId' => 'team1', 'fileId' => $fileId, 'fileFormat' => $fileId === null ? null : 'csv', 'fileTechnicalKeys' => $fileId !== null]);

		$this->service->unlinkMissingFile($form);

		$this->assertSame($isLinked ? [5, 'csv', true] : [null, null, false], [$form->getFileId(), $form->getFileFormat(), $form->getFileTechnicalKeys()]);
	}

	public function testUnlinkMissingFileKeepsTheLinkWhileTheTeamFolderIsNotAvailable(): void {
		$this->filePathHelper->method('getStorageFolder')->willThrowException(new TeamFolderNotAvailableException());
		$form = self::createForm(['teamId' => 'team1', 'fileId' => 5]);

		try {
			$this->service->unlinkMissingFile($form);
			$this->fail('The file counts as missing');
		} catch (TeamFolderNotAvailableException) {
			$this->assertSame(5, $form->getFileId());
		}
	}

	public static function dataFormsThatNeedATeamFolder(): array {
		return [
			'file question' => [Constants::ANSWER_TYPE_FILE, null, true],
			'linked spreadsheet' => [Constants::ANSWER_TYPE_SHORT, 5, true],
			'no files' => [Constants::ANSWER_TYPE_SHORT, null, false],
		];
	}

	#[DataProvider('dataFormsThatNeedATeamFolder')]
	public function testFormsWithFilesNeedATeamFolder(string $type, ?int $fileId, bool $refused): void {
		$this->withoutStorage = ['team1'];
		$this->questionMapper->method('findByForm')->willReturn([Question::fromParams(['id' => 1, 'formId' => 42, 'type' => $type])]);
		$form = self::createForm(['fileId' => $fileId]);
		if ($refused) {
			$this->expectException(OCSForbiddenException::class);
		}
		$this->formMapper->expects($refused ? $this->never() : $this->once())->method('update');

		$this->service->moveToTeam($form, 'team1', 'member');
	}

	public function testImagesOutsideTheTeamFolderAreNamed(): void {
		$this->foreignUrls = ['header'];
		$form = self::createForm();
		$form->setHeaderImage(['url' => 'header']);
		$question = Question::fromParams(['id' => 1, 'formId' => 42, 'type' => Constants::ANSWER_TYPE_MULTIPLE, 'text' => 'Which one?']);
		$option = Option::fromParams(['id' => 2, 'questionId' => 1, 'text' => 'This']);
		$this->questionMapper->method('findByForm')->willReturn([$question]);
		$this->optionMapper->method('findByQuestions')->with([1])->willReturn([$option]);
		$this->mediaService->method('findNamesWithForeignMedia')->with($form, [$question], [$option])->willReturn(['Which one?', 'Which one?: This']);

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Header image, Which one?, Which one?: This');
		$this->service->moveToTeam($form, 'team1', 'member');
	}

	private function createFolder(string $path, array $children = []): Folder&MockObject {
		$folder = $this->createMock(Folder::class);
		$folder->method('getPath')->willReturn($path);
		$folder->method('getName')->willReturn(basename($path));
		$folder->method('getDirectoryListing')->willReturn(array_values($children));
		$folder->method('nodeExists')->willReturnCallback(static fn (string $name): bool => isset($children[$name]));
		$folder->method('get')->willReturnCallback(static fn (string $name) => $children[$name]);
		$folder->method('getNonExistingName')->willReturnCallback(static fn (string $name): string => isset($children[$name]) ? $name . ' (2)' : $name);
		return $folder;
	}

	private function createFile(string $path): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getPath')->willReturn($path);
		$file->method('getName')->willReturn(basename($path));
		return $file;
	}

	public static function dataLinkedFile(): array {
		return [
			'of the owner' => [false, false, 'move'],
			'of someone else' => [true, false, 'copy'],
			'in another team folder, form in the trash' => [false, true, 'copy', 1000],
		];
	}

	#[DataProvider('dataLinkedFile')]
	public function testMoveFiles(bool $isShared, bool $isMounted, string $method, ?int $deletedAt = null): void {
		$form = self::createForm(['teamId' => 'team1', 'ownerId' => 'team1Owner', 'fileId' => 5]);
		$this->formMapper->method('findById')->with(42, true)->willReturn(self::createForm(['deletedAt' => $deletedAt]));
		$source = self::createForm();

		$answer = $this->createFile('/member/files/Forms/42 - Form/7/1 - File/a.txt');
		$answer->expects($this->once())->method('move')->with('/team/Forms/42 - Form/7/1 - File/a.txt (2)');
		$submission = $this->createFolder('/member/files/Forms/42 - Form/8');
		$submission->expects($this->once())->method('move')->with('/team/Forms/42 - Form/8');
		$sourceQuestion = $this->createFolder('/member/files/Forms/42 - Form/7/1 - File', ['a.txt' => $answer]);
		$sourceQuestion->expects($this->once())->method('delete');
		$sourceFolder = $this->createFolder('/member/files/Forms/42 - Form', [
			'7' => $this->createFolder('/member/files/Forms/42 - Form/7', ['1 - File' => $sourceQuestion]),
			'8' => $submission,
		]);
		$sourceFolder->expects($this->once())->method('delete');
		$targetFolder = $this->createFolder('/team/Forms/42 - Form', [
			'7' => $this->createFolder('/team/Forms/42 - Form/7', ['1 - File' => $this->createFolder('/team/Forms/42 - Form/7/1 - File', ['a.txt' => $this->createFile('/team/a.txt')])]),
		]);

		$upload = $this->createFile('/member/files/Forms/unsubmitted/1/b.txt');
		$upload->expects($this->once())->method('move')->with('/team/Forms/unsubmitted/1/b.txt');
		$linked = $this->createFile('/member/files/Results.csv');
		$linked->method('isShared')->willReturn($isShared);
		$linked->method('isMounted')->willReturn($isMounted);
		$moved = $this->createFile('/team/Forms/Results.csv');
		$moved->method('getId')->willReturn(6);
		$linked->expects($this->once())->method($method)->with('/team/Forms/Results.csv')->willReturn($moved);

		$this->submissionMapper->method('findIdsByForm')->willReturn([7, 8]);
		$this->questionMapper->method('findByForm')->willReturn([Question::fromParams(['id' => 1, 'formId' => 42])]);
		$sourceStorage = $this->createMock(Folder::class);
		$sourceStorage->method('getId')->willReturn(1);
		$sourceStorage->method('getFirstNodeById')->willReturnMap([[5, $linked], [9, $upload]]);
		$sourceStorage->method('getRelativePath')->willReturnCallback(static fn (string $path): string => substr($path, strlen('/member/files')));
		$targetStorage = $this->createMock(Folder::class);
		$targetStorage->method('getId')->willReturn(2);
		$this->filePathHelper->method('getStorageFolder')->willReturnCallback(static fn (Form $of): Folder => $of === $source ? $sourceStorage : $targetStorage);
		$this->filePathHelper->method('getAllFormFolders')->willReturnCallback(static fn (Form $of): array => $of === $source ? [$sourceFolder] : []);
		$this->filePathHelper->method('getFormUploadedFilesFolderPath')->willReturn('Forms/42 - Form');
		$this->filePathHelper->method('getUploadFolder')
			->willReturnCallback(fn (Form $of, string $path): Folder => $path === 'Forms/42 - Form' ? $targetFolder : $this->createFolder('/team/' . $path));
		$this->uploadedFileMapper->method('findByFormId')->willReturn([UploadedFile::fromParams(['fileId' => 9])]);
		$this->uploadedFilesShareService->expects($this->once())->method('removeAllForForm')->with($source);
		$this->uploadedFilesShareService->expects($deletedAt === null ? $this->once() : $this->never())->method('addAllForForm')->with($form);

		$this->service->moveFiles($form, $source);

		$this->assertSame(6, $form->getFileId());
	}

	/** @return array<string, array{?string, ?string, bool}> the team before and after the move, whether files that are in both storages are moved */
	public static function dataFilesInBothStorages(): array {
		return [
			'into a team, moved already' => [null, 'team1', false],
			'out of a team, not moved yet' => ['team1', null, true],
		];
	}

	#[DataProvider('dataFilesInBothStorages')]
	public function testTheHomeOfAUserIsNotTheFolderOfTheirTeam(?string $oldTeamId, ?string $newTeamId, bool $isMoved): void {
		$form = self::createForm(['teamId' => $newTeamId, 'fileId' => 5]);
		$source = self::createForm(['teamId' => $oldTeamId]);
		$files = [];
		foreach ([5 => 'Results.csv', 9 => 'b.txt'] as $id => $name) {
			$files[$id] = $this->createFile('/source/' . $name);
			$files[$id]->expects($isMoved ? $this->once() : $this->never())->method('move')->willReturnCallback(function () use ($id): File {
				$moved = $this->createFile('/target');
				$moved->method('getId')->willReturn($id);
				return $moved;
			});
		}
		$storages = [];
		foreach ([1, 2] as $id) {
			$storages[$id] = $this->createMock(Folder::class);
			$storages[$id]->method('getId')->willReturn($id);
			$storages[$id]->method('getRelativePath')->willReturn('/b.txt');
			$storages[$id]->method('getFirstNodeById')->willReturnCallback(static fn (int $fileId): File => $files[$fileId]);
		}
		$this->filePathHelper->method('getStorageFolder')->willReturnCallback(static fn (Form $of): Folder => $storages[$of === $source ? 1 : 2]);
		$this->filePathHelper->method('isInStorage')->willReturn(true);
		$this->filePathHelper->method('getUploadFolder')->willReturn($this->createFolder('/target'));
		$this->uploadedFileMapper->method('findByFormId')->willReturn([UploadedFile::fromParams(['fileId' => 9])]);

		$this->service->moveFiles($form, $source);

		$this->assertSame(5, $form->getFileId());
	}

	public function testMoveFilesOfADeletedTeamUnlinksTheFile(): void {
		$this->exists = false;
		$form = self::createForm(['fileId' => 5, 'fileFormat' => 'csv']);
		$this->filePathHelper->expects($this->once())->method('getStorageFolder')->with($form)->willReturn($this->createMock(Folder::class));
		$this->uploadedFilesShareService->expects($this->once())->method('addAllForForm')->with($form);

		$this->service->moveFiles($form, self::createForm(['teamId' => 'team1']));

		$this->assertNull($form->getFileId());
		$this->assertNull($form->getFileFormat());
	}

	public static function dataNewOwner(): array {
		return [
			'user' => ['alice', null, 'alice'],
			'no user of this server' => [null, 'bob', 'bob'],
		];
	}

	#[DataProvider('dataNewOwner')]
	public function testUpdateTeamOwner(?string $ownerId, ?string $highestRanked, string $expected): void {
		$this->highestRanked = $highestRanked;
		$form = self::createForm(['teamId' => 'team1', 'ownerId' => 'previous']);
		$trashed = self::createForm(['id' => 43, 'teamId' => 'team1', 'ownerId' => 'previous', 'deletedAt' => 1000]);
		$this->formMapper->method('findByTeam')->with('team1', $expected)->willReturn([$form, $trashed]);
		$this->formMapper->expects($this->once())->method('updateOwnerOfTeam')->with('team1', $expected);
		$this->jobList->expects($this->once())->method('add')->with(ReshareTeamFilesJob::class, ['teamId' => 'team1', 'previousOwnerIds' => ['previous'], 'attempt' => 1]);
		$this->auditLogger->expects($this->exactly(2))->method('log')->with(Operation::FormOwnerTransferred);

		$this->service->updateTeamOwner('team1', $ownerId);
	}

	public function testFormsKeepTheirOwnerWithoutANewOne(): void {
		$this->formMapper->expects($this->never())->method('updateOwnerOfTeam');
		$this->jobList->expects($this->never())->method('add');

		$this->service->updateTeamOwner('team1', null);
	}

	public static function dataFinishMoves(): array {
		return [
			'team' => ['team1', null, true, false, [0], true],
			'team whose members are gone' => ['team1', null, false, false, [0], false],
			'move that fails' => ['team1', null, true, true, [0], false],
			'team without moves' => ['team3', null, false, false, [], true],
			'user' => [null, 'alice', false, false, [2], true],
			'user who owns a team' => [null, 'team2Owner', false, false, [1], true],
		];
	}

	#[DataProvider('dataFinishMoves')]
	public function testFinishMoves(?string $teamId, ?string $userId, bool $exists, bool $fails, array $started, bool $isFinished): void {
		$this->exists = $exists;
		$sources = [['alice', 'team1'], ['alice', 'team2'], ['alice', null], ['bob', null]];
		$current = 0;
		$job = $this->createMock(IJob::class);
		$job->method('getId')->willReturnCallback(static function () use (&$current): string {
			return (string)$current;
		});
		$job->method('getArgument')->willReturnCallback(static function () use (&$current, $sources): array {
			return ['formId' => $current, 'sourceOwnerId' => $sources[$current][0], 'sourceTeamId' => $sources[$current][1], 'attempt' => 1];
		});
		$startedIds = [];
		$job->method('start')->willReturnCallback(static function () use (&$startedIds, &$current): void {
			$startedIds[] = $current;
		});
		$load = static function (int $index) use (&$current, $job): IJob {
			$current = $index;
			return $job;
		};
		$this->jobList->method('getJobsIterator')->willReturnCallback(static function () use ($sources, $load, $fails, &$startedIds): \Generator {
			foreach (array_keys($sources) as $index) {
				if ($fails || !in_array($index, $startedIds, true)) {
					yield $load($index);
				}
			}
		});
		$this->jobList->method('getById')->willReturnCallback(static fn (string $id): IJob => $load((int)$id));

		$this->assertSame($isFinished, $this->service->finishMoves($teamId, $userId));
		$this->assertSame($started, $startedIds);
	}

	public function testUpdateTeamOwnerWithoutACandidate(): void {
		$this->formMapper->expects($this->never())->method('updateOwnerOfTeam');
		$this->service->updateTeamOwner('team1', null);
	}

	public function testDeleteFormsOfTeamKeepsFormsThatWereMovedMeanwhile(): void {
		$form = self::createForm(['id' => 45]);
		$this->formMapper->method('findByTeam')->willReturn([self::createForm(), self::createForm(['id' => 43]), self::createForm(['id' => 44]), $form]);
		$this->formMapper->method('findTeamIds')->willReturnCallback(static fn (array $ids): array => [[43 => 'team2'], [45 => 'team1']][(int)($ids === [45])]);
		$this->formsService->expects($this->once())->method('deleteForm')->with($form);

		$this->service->deleteFormsOfTeam('team1');
	}

	public function testDeleteFormsOfTeamContinuesAfterAFailure(): void {
		$this->formMapper->method('findByTeam')->with('team1')->willReturn([self::createForm(), self::createForm(['id' => 43])]);
		$this->formMapper->method('findTeamIds')->willReturn([42 => 'team1', 43 => 'team1']);
		$this->formsService->expects($this->exactly(2))->method('deleteForm')
			->with($this->anything(), Constants::FORM_DELETE_CAUSE_TEAM_DELETED)->willThrowException(new \RuntimeException());

		$this->service->deleteFormsOfTeam('team1');
	}

	public static function dataReconcile(): array {
		return [
			'team exists' => [true, false, true],
			'team is gone' => [false, true, false],
			'not known' => [null, false, false],
		];
	}

	#[DataProvider('dataReconcile')]
	public function testReconcileTeam(?bool $exists, bool $isDeleted, bool $isUpdated): void {
		$this->exists = $exists;
		$this->formMapper->method('findByTeam')->willReturn([self::createForm(['teamId' => 'team1', 'ownerId' => 'previous'])]);
		$this->formMapper->method('findTeamIds')->willReturn([42 => 'team1']);
		$this->formsService->expects($isDeleted ? $this->once() : $this->never())->method('deleteForm');
		$this->formMapper->expects($isUpdated ? $this->once() : $this->never())->method('updateOwnerOfTeam')->with('team1', 'team1Owner');

		$this->service->reconcileTeam('team1');
	}

	#[TestWith([null])]
	#[TestWith(['team2'])]
	public function testMoveFilesFailsWhileTheTeamFolderIsNotAvailable(?string $sourceTeamId): void {
		$this->exists = false;
		$form = self::createForm(['teamId' => 'team1', 'fileId' => 5]);
		$this->filePathHelper->method('getStorageFolder')
			->willReturnCallback(fn (Form $of): Folder => $of !== $form ? $this->createMock(Folder::class) : throw new TeamFolderNotAvailableException());

		try {
			$this->service->moveFiles($form, self::createForm(['teamId' => $sourceTeamId]));
			$this->fail('The move counts as done');
		} catch (TeamFolderNotAvailableException) {
			$this->assertSame(5, $form->getFileId());
		}
	}

	public function testMoveFilesFailsIfTheResultsFileHasNoTarget(): void {
		$this->filePathHelper->method('getStorageFolder')
			->willReturnCallback(fn (Form $form): Folder => $form->getTeamId() === null ? $this->createMock(Folder::class) : throw new NotFoundException());

		$this->expectException(NotFoundException::class);
		$this->service->moveFiles(self::createForm(['teamId' => 'team1', 'fileId' => 5]), self::createForm());
	}

	public function testMoveFilesKeepsFilesThatHaveNoTarget(): void {
		$this->withoutStorage = ['team1'];
		$folder = $this->createFolder('/member/files/Forms/42 - Form');
		$folder->method('getSize')->willReturn(10);
		$folder->expects($this->never())->method('delete');
		$this->filePathHelper->method('getAllFormFolders')->willReturn([$folder]);
		$this->filePathHelper->method('getStorageFolder')
			->willReturnCallback(fn (Form $form): Folder => $form->getTeamId() === null ? $this->createMock(Folder::class) : throw new NotFoundException());

		$this->expectException(NotFoundException::class);
		$this->service->moveFiles(self::createForm(['teamId' => 'team1']), self::createForm());
	}

	#[TestWith([NotFoundException::class])]
	#[TestWith([TeamFolderNotAvailableException::class])]
	public function testMoveFilesDeletesFoldersWithoutFilesOfAnswers(string $exception): void {
		$size = 10;
		$deleted = $this->createFolder('/member/files/Forms/42 - Form/7/1 - ID card');
		$deleted->expects($this->once())->method('delete')->willReturnCallback(static function () use (&$size): void {
			$size = 0;
		});
		$folder = $this->createFolder('/member/files/Forms/42 - Form', ['7' => $this->createFolder('/member/files/Forms/42 - Form/7', ['1 - ID card' => $deleted])]);
		$folder->method('getSize')->willReturnCallback(static function () use (&$size): int {
			return $size;
		});
		$folder->expects($this->once())->method('delete');
		$this->submissionMapper->method('findIdsByForm')->willReturn([7]);
		$this->filePathHelper->method('getAllFormFolders')->willReturn([$folder]);
		$this->filePathHelper->method('getStorageFolder')
			->willReturnCallback(fn (Form $form): Folder => $form->getTeamId() === null ? $this->createMock(Folder::class) : throw new $exception());

		$this->service->moveFiles(self::createForm(['teamId' => 'team1']), self::createForm());
	}

	public function testFoldersOfAFormAreMovedToATeamWithoutATeamFolder(): void {
		$this->withoutStorage = ['team1'];
		$this->filePathHelper->method('getAllFormFolders')->willReturn([$this->createFolder('/member/files/Forms/42 - Form')]);
		$this->filePathHelper->expects($this->never())->method('getStorageFolder');
		$this->jobList->expects($this->once())->method('add')->with(MoveFormFilesJob::class);
		$form = self::createForm();

		$this->service->moveToTeam($form, 'team1', 'member');

		$this->assertTrue($form->isMovingFiles());
	}

	public function testMoveFilesOfATeamWithoutItsFolderFails(): void {
		$form = self::createForm(['fileId' => 5, 'fileFormat' => 'csv']);
		$this->filePathHelper->method('getStorageFolder')
			->willReturnCallback(fn (Form $of): Folder => $of === $form ? $this->createMock(Folder::class) : throw new NotFoundException());

		try {
			$this->service->moveFiles($form, self::createForm(['teamId' => 'team1']));
			$this->fail('The files count as moved');
		} catch (NotFoundException) {
			$this->assertSame(5, $form->getFileId());
		}
	}

	public function testQueueLostMoves(): void {
		$queued = ['formId' => 1, 'sourceOwnerId' => 'alice', 'sourceTeamId' => null, 'attempt' => 1];
		$lost = ['formId' => 2] + $queued;
		$job = $this->createMock(MoveFormFilesJob::class);
		$job->method('getArgument')->willReturn(['attempt' => 4] + $queued);
		$this->jobList->method('getJobsIterator')->with(MoveFormFilesJob::class, null, 0)->willReturn([$job]);
		$this->appConfig->method('getAllAppValues')->with('moveFiles_')->willReturn(['moveFiles_1' => $queued, 'moveFiles_2' => $lost]);
		$this->jobList->expects($this->once())->method('add')->with(MoveFormFilesJob::class, $lost);

		$this->service->queueLostMoves();
	}

	#[TestWith([30, false])]
	#[TestWith([29, true])]
	#[TestWith([-2, false])]
	public function testFilesMustFitIntoTheNewStorage(int $freeSpace, bool $refused): void {
		$folder = $this->createFolder('/member/files/Forms/42 - Form');
		$folder->method('getSize')->willReturn(10);
		$file = $this->createFile('/member/files/results.csv');
		$file->method('getSize')->willReturn(20);
		$storage = $this->createMock(Folder::class);
		$storage->method('getFirstNodeById')->with(5)->willReturn($file);
		$storage->method('getFreeSpace')->willReturn($freeSpace);
		$this->filePathHelper->method('getAllFormFolders')->willReturn([$folder]);
		$this->filePathHelper->method('getStorageFolder')->willReturn($storage);
		$this->formMapper->expects($refused ? $this->never() : $this->once())->method('update');

		if ($refused) {
			$this->expectException(OCSForbiddenException::class);
		}
		$this->service->moveToTeam(self::createForm(['fileId' => 5]), 'team1', 'member');
	}
}
