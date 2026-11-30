<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\BackgroundJob;

use OCA\Forms\BackgroundJob\ResultWebhookFallbackJob;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Submission;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\ResultWebhookService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ResultWebhookFallbackJobTest extends TestCase {
	private ResultWebhookFallbackJob $job;
	private SubmissionMapper&MockObject $submissionMapper;
	private FormMapper&MockObject $formMapper;
	private FormsService&MockObject $formsService;
	private ResultWebhookService&MockObject $resultWebhookService;
	private IJobList&MockObject $jobList;
	private Form $form;
	private Submission $submission;

	public function setUp(): void {
		parent::setUp();

		$this->submissionMapper = $this->createMock(SubmissionMapper::class);
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->resultWebhookService = $this->createMock(ResultWebhookService::class);
		$this->jobList = $this->createMock(IJobList::class);

		$this->form = new Form();
		$this->form->setId(1);
		$this->submission = new Submission();
		$this->submission->setId(42);
		$this->submission->setFormId(1);
		$this->submission->setResultToken('hash');

		$this->job = new ResultWebhookFallbackJob(
			$this->createMock(ITimeFactory::class),
			$this->submissionMapper,
			$this->formMapper,
			$this->formsService,
			$this->resultWebhookService,
			$this->jobList,
		);
	}

	private function mockLoad(): void {
		$this->submissionMapper->method('findById')->with(42)->willReturn($this->submission);
		$this->formMapper->method('findById')->with(1)->willReturn($this->form);
	}

	public function testSendsExpiredUnredeemedSubmission(): void {
		$this->mockLoad();
		$this->resultWebhookService->method('isResultTokenExpired')->willReturn(true);
		$this->formsService->method('getQuestions')->with(1)->willReturn([['id' => 3]]);
		$this->resultWebhookService->expects($this->once())
			->method('sendUnredeemed')
			->with($this->form, $this->submission, [['id' => 3]]);
		$this->jobList->expects($this->never())->method('add');

		$this->job->run(['submissionId' => 42]);
	}

	public function testRequeuesWhileRespondentMayStillFetch(): void {
		$this->mockLoad();
		$this->resultWebhookService->method('isResultTokenExpired')->willReturn(false);
		$this->resultWebhookService->expects($this->never())->method('sendUnredeemed');
		$this->jobList->expects($this->once())->method('add')->with(ResultWebhookFallbackJob::class, ['submissionId' => 42]);

		$this->job->run(['submissionId' => 42]);
	}

	public function testSkipsRedeemedSubmission(): void {
		$this->submission->setResultToken(null);
		$this->mockLoad();
		$this->resultWebhookService->expects($this->never())->method('sendUnredeemed');
		$this->jobList->expects($this->never())->method('add');

		$this->job->run(['submissionId' => 42]);
	}

	public function testSkipsDeletedSubmission(): void {
		$this->submissionMapper->method('findById')->willThrowException(new DoesNotExistException('deleted'));
		$this->resultWebhookService->expects($this->never())->method('sendUnredeemed');
		$this->jobList->expects($this->never())->method('add');

		$this->job->run(['submissionId' => 42]);
	}
}
