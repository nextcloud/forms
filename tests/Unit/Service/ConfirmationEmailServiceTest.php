<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\BackgroundJob\SendConfirmationMailJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\Answer;
use OCA\Forms\Db\AnswerMapper;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Db\Submission;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\ConfirmationEmailService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\BackgroundJob\IJobList;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IL10N;
use OCP\IMemcache;
use OCP\Mail\IEmailValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ConfirmationEmailServiceTest extends TestCase {
	/** @var ConfirmationEmailService */
	private $service;

	/** @var ConfigService|MockObject */
	private $configService;

	/** @var AnswerMapper|MockObject */
	private $answerMapper;

	/** @var QuestionMapper|MockObject */
	private $questionMapper;

	/** @var IEmailValidator|MockObject */
	private $emailValidator;

	/** @var IJobList|MockObject */
	private $jobList;

	/** @var ICacheFactory|MockObject */
	private $cacheFactory;

	/** @var IMemcache|MockObject */
	private $cache;

	/** @var IL10N|MockObject */
	private $l10n;

	/** @var LoggerInterface|MockObject */
	private $logger;

	public function setUp(): void {
		parent::setUp();

		$this->configService = $this->createMock(ConfigService::class);
		$this->answerMapper = $this->createMock(AnswerMapper::class);
		$this->questionMapper = $this->createMock(QuestionMapper::class);
		$this->emailValidator = $this->createMock(IEmailValidator::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->cache = $this->createMock(IMemcache::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->l10n->method('t')->willReturnCallback(
			fn (string $text, array $params = []) => $params ? vsprintf($text, $params) : $text
		);

		$this->cacheFactory->method('createDistributed')
			->with('forms_confirmation_email')
			->willReturn($this->cache);

		$this->service = new ConfirmationEmailService(
			$this->configService,
			$this->answerMapper,
			$this->questionMapper,
			$this->emailValidator,
			$this->jobList,
			$this->cacheFactory,
			$this->l10n,
			$this->logger,
		);
	}

	private function createQuestionEntity(array $data): MockObject {
		$entity = $this->createMock(Question::class);
		$entity->method('read')->willReturn($data);
		return $entity;
	}

	private function makeEmailAnswer(int $submissionId, int $questionId, string $email): Answer {
		$answer = new Answer();
		$answer->setSubmissionId($submissionId);
		$answer->setQuestionId($questionId);
		$answer->setText($email);
		return $answer;
	}

	public function testSendDoesNothingIfConfirmationEmailDisabled(): void {
		$form = Form::fromParams(['id' => 1, 'confirmationEmailEnabled' => false]);
		$submission = new Submission();
		$submission->setId(10);

		$this->jobList->expects($this->never())->method('add');

		$this->service->send($form, $submission);
	}

	public function testSendDoesNothingIfAdminDisabled(): void {
		$form = Form::fromParams(['id' => 1, 'confirmationEmailEnabled' => true]);
		$submission = new Submission();
		$submission->setId(10);

		$this->configService->method('getAllowConfirmationEmail')->willReturn(false);
		$this->jobList->expects($this->never())->method('add');

		$this->service->send($form, $submission);
	}

	public function testSendDoesNothingIfNoRecipientQuestion(): void {
		$form = Form::fromParams([
			'id' => 1,
			'confirmationEmailEnabled' => true,
			'confirmationEmailQuestionId' => null,
		]);
		$submission = new Submission();
		$submission->setId(10);

		$this->configService->method('getAllowConfirmationEmail')->willReturn(true);
		$this->questionMapper->method('findByForm')->willReturn([]);
		$this->jobList->expects($this->never())->method('add');

		$this->service->send($form, $submission);
	}

	public function testSendDoesNothingIfRecipientQuestionChangedType(): void {
		$form = Form::fromParams([
			'id' => 1,
			'confirmationEmailEnabled' => true,
			'confirmationEmailQuestionId' => 5,
		]);
		$submission = new Submission();
		$submission->setId(10);

		$this->configService->method('getAllowConfirmationEmail')->willReturn(true);
		$this->questionMapper->method('findByForm')->willReturn([
			$this->createQuestionEntity(['id' => 5, 'type' => Constants::ANSWER_TYPE_LONG]),
		]);
		$this->jobList->expects($this->never())->method('add');

		$this->service->send($form, $submission);
	}

	public function testSendDoesNothingIfNoEmailAnswer(): void {
		$form = Form::fromParams([
			'id' => 1,
			'confirmationEmailEnabled' => true,
			'confirmationEmailQuestionId' => 5,
		]);
		$submission = new Submission();
		$submission->setId(10);

		$this->configService->method('getAllowConfirmationEmail')->willReturn(true);
		$this->questionMapper->method('findByForm')->willReturn([
			$this->createQuestionEntity([
				'id' => 5,
				'type' => Constants::ANSWER_TYPE_SHORT,
				'extraSettings' => ['validationType' => 'email'],
			]),
		]);
		$this->answerMapper->method('findBySubmission')->willReturn([]);
		$this->jobList->expects($this->never())->method('add');

		$this->service->send($form, $submission);
	}

	public function testSendDoesNothingIfEmailAnswerIsInvalid(): void {
		$form = Form::fromParams([
			'id' => 1,
			'confirmationEmailEnabled' => true,
			'confirmationEmailQuestionId' => 5,
		]);
		$submission = new Submission();
		$submission->setId(10);

		$this->configService->method('getAllowConfirmationEmail')->willReturn(true);
		$this->questionMapper->method('findByForm')->willReturn([
			$this->createQuestionEntity([
				'id' => 5,
				'type' => Constants::ANSWER_TYPE_SHORT,
				'extraSettings' => ['validationType' => 'email'],
			]),
		]);
		$this->answerMapper->method('findBySubmission')->willReturn([
			$this->makeEmailAnswer(10, 5, 'not-an-email'),
		]);
		$this->emailValidator->method('isValid')->with('not-an-email')->willReturn(false);
		$this->jobList->expects($this->never())->method('add');

		$this->service->send($form, $submission);
	}

	public function testSendQueuesJobWithDefaultSubjectAndBody(): void {
		$form = Form::fromParams([
			'id' => 1,
			'title' => 'My Form',
			'confirmationEmailEnabled' => true,
			'confirmationEmailQuestionId' => 5,
		]);
		$submission = new Submission();
		$submission->setId(10);

		$this->configService->method('getAllowConfirmationEmail')->willReturn(true);
		$this->configService->method('getConfirmationEmailRateLimit')->willReturn(3);
		$this->questionMapper->method('findByForm')->willReturn([
			$this->createQuestionEntity([
				'id' => 5,
				'type' => Constants::ANSWER_TYPE_SHORT,
				'extraSettings' => ['validationType' => 'email'],
			]),
		]);
		$this->answerMapper->method('findBySubmission')->willReturn([
			$this->makeEmailAnswer(10, 5, 'user@example.com'),
		]);
		$this->emailValidator->method('isValid')->with('user@example.com')->willReturn(true);

		$this->cache->expects($this->once())
			->method('add')
			->with($this->anything(), 1, 3600)
			->willReturn(true);

		$this->jobList->expects($this->once())
			->method('add')
			->with(
				SendConfirmationMailJob::class,
				$this->callback(function (array $payload): bool {
					$this->assertSame('user@example.com', $payload['recipient']);
					$this->assertSame('Thank you for your submission', $payload['subject']);
					$this->assertStringContainsString('My Form', $payload['body']);
					$this->assertSame(1, $payload['formId']);
					$this->assertSame(10, $payload['submissionId']);
					return true;
				})
			);

		$this->service->send($form, $submission);
	}

	public function testSendQueuesJobWithCustomSubjectAndBodyAndPlaceholders(): void {
		$form = Form::fromParams([
			'id' => 1,
			'title' => 'Survey',
			'confirmationEmailEnabled' => true,
			'confirmationEmailQuestionId' => 5,
			'confirmationEmailSubject' => 'Hi {name}',
			'confirmationEmailBody' => 'Your answer: {email}',
		]);
		$submission = new Submission();
		$submission->setId(10);

		$this->configService->method('getAllowConfirmationEmail')->willReturn(true);
		$this->configService->method('getConfirmationEmailRateLimit')->willReturn(3);
		$this->questionMapper->method('findByForm')->willReturn([
			$this->createQuestionEntity([
				'id' => 3,
				'type' => Constants::ANSWER_TYPE_SHORT,
				'text' => 'Name',
				'name' => 'name',
			]),
			$this->createQuestionEntity([
				'id' => 5,
				'type' => Constants::ANSWER_TYPE_SHORT,
				'text' => 'Email',
				'name' => 'email',
				'extraSettings' => ['validationType' => 'email'],
			]),
		]);

		$nameAnswer = new Answer();
		$nameAnswer->setSubmissionId(10);
		$nameAnswer->setQuestionId(3);
		$nameAnswer->setText('Alice');

		$emailAnswer = $this->makeEmailAnswer(10, 5, 'alice@example.com');

		$this->answerMapper->method('findBySubmission')->willReturn([$nameAnswer, $emailAnswer]);
		$this->emailValidator->method('isValid')->willReturn(true);

		$this->cache->method('add')->willReturn(true);

		$this->jobList->expects($this->once())
			->method('add')
			->with(
				SendConfirmationMailJob::class,
				$this->callback(function (array $payload): bool {
					$this->assertSame('Hi Alice', $payload['subject']);
					$this->assertSame('Your answer: alice@example.com', $payload['body']);
					return true;
				})
			);

		$this->service->send($form, $submission);
	}

	public function testSendDoesNothingWhenRateLimitExceeded(): void {
		$form = Form::fromParams([
			'id' => 1,
			'confirmationEmailEnabled' => true,
			'confirmationEmailQuestionId' => 5,
		]);
		$submission = new Submission();
		$submission->setId(10);

		$this->configService->method('getAllowConfirmationEmail')->willReturn(true);
		$this->configService->method('getConfirmationEmailRateLimit')->willReturn(3);
		$this->questionMapper->method('findByForm')->willReturn([
			$this->createQuestionEntity([
				'id' => 5,
				'type' => Constants::ANSWER_TYPE_SHORT,
				'extraSettings' => ['validationType' => 'email'],
			]),
		]);
		$this->answerMapper->method('findBySubmission')->willReturn([
			$this->makeEmailAnswer(10, 5, 'user@example.com'),
		]);
		$this->emailValidator->method('isValid')->willReturn(true);

		$this->cache->method('add')->willReturn(false);
		$this->cache->method('inc')->willReturn(4); // exceeds limit of 3

		$this->jobList->expects($this->never())->method('add');

		$this->service->send($form, $submission);
	}

	public static function dataRateLimitSharedRecipients(): array {
		return [
			'same address' => [1, 'user@example.com'],
			'other form' => [2, 'user@example.com'],
			'upper case' => [1, 'User@Example.COM'],
			'subaddress' => [1, 'user+1@example.com'],
			'subaddress on other form' => [3, 'USER+news+2@example.com'],
		];
	}

	#[DataProvider('dataRateLimitSharedRecipients')]
	public function testRateLimitCountsPerRecipientMailbox(int $formId, string $email): void {
		$cacheKeys = [];
		$this->cache->method('add')->willReturnCallback(function (string $key) use (&$cacheKeys): bool {
			$cacheKeys[] = $key;
			return true;
		});

		$this->configService->method('getAllowConfirmationEmail')->willReturn(true);
		$this->configService->method('getConfirmationEmailRateLimit')->willReturn(3);
		$this->questionMapper->method('findByForm')->willReturn([
			$this->createQuestionEntity([
				'id' => 5,
				'type' => Constants::ANSWER_TYPE_SHORT,
				'extraSettings' => ['validationType' => 'email'],
			]),
		]);
		$this->answerMapper->method('findBySubmission')->willReturnCallback(
			fn (int $submissionId) => [$this->makeEmailAnswer($submissionId, 5, $submissionId === 10 ? 'user@example.com' : $email)]
		);
		$this->emailValidator->method('isValid')->willReturn(true);

		foreach ([[1, 10], [$formId, 11]] as [$id, $submissionId]) {
			$submission = new Submission();
			$submission->setId($submissionId);
			$this->service->send(Form::fromParams([
				'id' => $id,
				'confirmationEmailEnabled' => true,
				'confirmationEmailQuestionId' => 5,
			]), $submission);
		}

		$this->assertCount(2, $cacheKeys);
		$this->assertSame($cacheKeys[0], $cacheKeys[1]);
	}

	public function testRateLimitKeepsDistinctMailboxesApart(): void {
		$cacheKeys = [];
		$this->cache->method('add')->willReturnCallback(function (string $key) use (&$cacheKeys): bool {
			$cacheKeys[] = $key;
			return true;
		});

		$this->configService->method('getAllowConfirmationEmail')->willReturn(true);
		$this->configService->method('getConfirmationEmailRateLimit')->willReturn(3);
		$this->questionMapper->method('findByForm')->willReturn([
			$this->createQuestionEntity([
				'id' => 5,
				'type' => Constants::ANSWER_TYPE_SHORT,
				'extraSettings' => ['validationType' => 'email'],
			]),
		]);
		$this->answerMapper->method('findBySubmission')->willReturnCallback(
			fn (int $submissionId) => [$this->makeEmailAnswer($submissionId, 5, $submissionId === 10 ? 'user@example.com' : 'user@example.org')]
		);
		$this->emailValidator->method('isValid')->willReturn(true);

		foreach ([10, 11] as $submissionId) {
			$submission = new Submission();
			$submission->setId($submissionId);
			$this->service->send(Form::fromParams([
				'id' => 1,
				'confirmationEmailEnabled' => true,
				'confirmationEmailQuestionId' => 5,
			]), $submission);
		}

		$this->assertCount(2, $cacheKeys);
		$this->assertNotSame($cacheKeys[0], $cacheKeys[1]);
	}

	public function testSendSkipsRateLimitWhenCacheIsNotIMemcache(): void {
		$plainCache = $this->createMock(ICache::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->cacheFactory->method('createDistributed')->willReturn($plainCache);

		$service = new ConfirmationEmailService(
			$this->configService,
			$this->answerMapper,
			$this->questionMapper,
			$this->emailValidator,
			$this->jobList,
			$this->cacheFactory,
			$this->l10n,
			$this->logger,
		);

		$form = Form::fromParams([
			'id' => 1,
			'title' => 'Test',
			'confirmationEmailEnabled' => true,
			'confirmationEmailQuestionId' => 5,
		]);
		$submission = new Submission();
		$submission->setId(10);

		$this->configService->method('getAllowConfirmationEmail')->willReturn(true);
		$this->questionMapper->method('findByForm')->willReturn([
			$this->createQuestionEntity([
				'id' => 5,
				'type' => Constants::ANSWER_TYPE_SHORT,
				'extraSettings' => ['validationType' => 'email'],
			]),
		]);
		$this->answerMapper->method('findBySubmission')->willReturn([
			$this->makeEmailAnswer(10, 5, 'user@example.com'),
		]);
		$this->emailValidator->method('isValid')->willReturn(true);

		$this->jobList->expects($this->once())->method('add');

		$service->send($form, $submission);
	}

	public function testValidateRecipientQuestionIdAllowsNull(): void {
		$form = new Form();
		$this->service->validateRecipientQuestionId($form, null);
		$this->assertTrue(true);
	}

	public function testValidateRecipientQuestionIdRejectsNonInt(): void {
		$form = new Form();
		$this->expectException(\InvalidArgumentException::class);
		$this->service->validateRecipientQuestionId($form, '7');
	}

	public function testValidateRecipientQuestionIdRejectsNotFoundQuestion(): void {
		$form = new Form();
		$this->questionMapper->method('findById')
			->willThrowException(new DoesNotExistException(''));
		$this->expectException(\InvalidArgumentException::class);
		$this->service->validateRecipientQuestionId($form, 7);
	}

	public function testValidateRecipientQuestionIdRejectsMismatchedForm(): void {
		$form = new Form();
		$form->setId(1);

		$question = new Question();
		$question->setFormId(2);
		$question->setOrder(1);
		$question->setType(Constants::ANSWER_TYPE_SHORT);
		$question->setExtraSettings(['validationType' => 'email']);

		$this->questionMapper->method('findById')->willReturn($question);
		$this->expectException(\InvalidArgumentException::class);
		$this->service->validateRecipientQuestionId($form, 7);
	}

	public function testValidateRecipientQuestionIdRejectsDeletedQuestion(): void {
		$form = new Form();
		$form->setId(1);

		$this->questionMapper->method('findById')->willThrowException(new DoesNotExistException('Question not found'));
		$this->expectException(\InvalidArgumentException::class);
		$this->service->validateRecipientQuestionId($form, 7);
	}

	public function testValidateRecipientQuestionIdRejectsNonEmailQuestion(): void {
		$form = new Form();
		$form->setId(1);

		$question = new Question();
		$question->setFormId(1);
		$question->setOrder(1);
		$question->setType(Constants::ANSWER_TYPE_LONG);

		$this->questionMapper->method('findById')->willReturn($question);
		$this->expectException(\InvalidArgumentException::class);
		$this->service->validateRecipientQuestionId($form, 7);
	}

	public function testValidateRecipientQuestionIdAllowsValidQuestion(): void {
		$form = new Form();
		$form->setId(1);

		$question = new Question();
		$question->setFormId(1);
		$question->setOrder(1);
		$question->setType(Constants::ANSWER_TYPE_SHORT);
		$question->setExtraSettings(['validationType' => 'email']);

		$this->questionMapper->method('findById')->willReturn($question);
		$this->service->validateRecipientQuestionId($form, 7);
		$this->assertTrue(true);
	}
}
