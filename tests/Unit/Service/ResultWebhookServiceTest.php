<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\BackgroundJob\ResultWebhookFallbackJob;
use OCA\Forms\Db\Answer;
use OCA\Forms\Db\AnswerMapper;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\Submission;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Exception\ResultPendingException;
use OCA\Forms\Exception\ResultWebhookException;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\ResultWebhookService;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Http\Client\LocalServerException;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IL10N;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ResultWebhookServiceTest extends TestCase {
	private const SECRET = 's3cr3t';
	private const URL = 'https://hooks.example.com/result';

	private ResultWebhookService $service;
	private ConfigService&MockObject $configService;
	private IClient&MockObject $client;
	private IClientService&MockObject $clientService;
	private ICrypto&MockObject $crypto;
	private AnswerMapper&MockObject $answerMapper;
	private IRootFolder&MockObject $rootFolder;
	private LoggerInterface&MockObject $logger;
	private SubmissionMapper&MockObject $submissionMapper;
	private ISecureRandom&MockObject $secureRandom;
	private IJobList&MockObject $jobList;
	private ITimeFactory&MockObject $timeFactory;

	/** @var list<array{string, array<string, mixed>}> url and options of each request */
	private array $requests = [];

	/** @var array<string, array{mixed, int}> value and TTL of each cache entry */
	private array $cached = [];

	public function setUp(): void {
		parent::setUp();

		$this->configService = $this->createMock(ConfigService::class);
		$this->configService->method('getAllowResultWebhook')->willReturn(true);
		$this->configService->method('getResultWebhookTimeout')->willReturn(5);

		$this->client = $this->createMock(IClient::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->clientService->method('newClient')->willReturn($this->client);

		$this->crypto = $this->createMock(ICrypto::class);
		$this->crypto->method('encrypt')->willReturnCallback(fn (string $plain): string => 'encrypted:' . $plain);
		$this->crypto->method('decrypt')->willReturnCallback(function (string $cipher): string {
			if (!str_starts_with($cipher, 'encrypted:')) {
				throw new \Exception('HMAC does not match.');
			}
			return substr($cipher, strlen('encrypted:'));
		});

		$this->answerMapper = $this->createMock(AnswerMapper::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->submissionMapper = $this->createMock(SubmissionMapper::class);
		$this->secureRandom = $this->createMock(ISecureRandom::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->timeFactory->method('getTime')->willReturn(1764160030);

		$this->service = $this->createService($this->createArrayCache());
	}

	private static function processed(?string $message): array {
		return ['resultStatus' => 'processed', 'resultMessage' => $message];
	}

	private static function failed(): array {
		return ['resultStatus' => 'failed', 'resultMessage' => null];
	}

	private function createArrayCache(): ICache {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key): mixed => $this->cached[$key][0] ?? null);
		$cache->method('set')->willReturnCallback(function (string $key, mixed $value, int $ttl): bool {
			$this->cached[$key] = [$value, $ttl];
			return true;
		});
		return $cache;
	}

	private function createService(ICache $cache, ?ConfigService $configService = null): ResultWebhookService {
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->with('forms_result_webhook')->willReturn($cache);

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->with('forms')->willReturn('5.5.0');

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn (string $text, array $params = []): string => vsprintf($text, $params));
		$l10n->method('n')->willReturnCallback(fn (string $singular, string $plural, int $count): string => str_replace('%n', (string)$count, $count === 1 ? $singular : $plural));
		$l10n->method('getLanguageCode')->willReturn('de');

		return new ResultWebhookService(
			$configService ?? $this->configService,
			$this->clientService,
			$this->crypto,
			$this->answerMapper,
			$this->submissionMapper,
			$this->secureRandom,
			$this->jobList,
			$this->timeFactory,
			$this->rootFolder,
			$appManager,
			$l10n,
			$this->logger,
			$cacheFactory,
		);
	}

	private function createForm(?string $url = self::URL, ?string $secret = self::SECRET, bool $anonymous = false): Form {
		$form = new Form();
		$form->setId(1);
		$form->setHash('abcdefg');
		$form->setTitle('Receipts');
		$form->setOwnerId('owner');
		$form->setIsAnonymous($anonymous);
		$form->setResultWebhookUrl($url);
		$form->setResultWebhookSecret($secret === null ? null : 'encrypted:' . $secret);
		return $form;
	}

	private function createSubmission(): Submission {
		$submission = new Submission();
		$submission->setId(42);
		$submission->setFormId(1);
		$submission->setUserId('alice');
		$submission->setTimestamp(1764160000);
		return $submission;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function createQuestions(): array {
		return [
			['id' => 3, 'text' => 'Amount', 'type' => 'short', 'options' => [], 'extraSettings' => []],
			['id' => 4, 'text' => 'Receipt', 'type' => 'file', 'options' => [], 'extraSettings' => []],
			['id' => 5, 'text' => 'Unanswered', 'type' => 'long', 'options' => [], 'extraSettings' => []],
		];
	}

	private function mockAnswers(): void {
		$amount = new Answer();
		$amount->setQuestionId(3);
		$amount->setText('120.50');
		$receipt = new Answer();
		$receipt->setQuestionId(4);
		$receipt->setText('receipt.pdf');
		$receipt->setFileId(123);
		$this->answerMapper->method('findBySubmission')->with(42)->willReturn([$amount, $receipt]);

		$file = $this->createMock(File::class);
		$file->method('getPath')->willReturn('/owner/files/Forms/Receipts/receipt.pdf');
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getFirstNodeById')->with(123)->willReturn($file);
		$userFolder->method('getRelativePath')->with('/owner/files/Forms/Receipts/receipt.pdf')->willReturn('/Forms/Receipts/receipt.pdf');
		$this->rootFolder->method('getUserFolder')->with('owner')->willReturn($userFolder);
	}

	private function mockResponse(int $status, string $body): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);
		$this->client->method('post')->willReturnCallback(function (string $url, array $options) use ($response): IResponse {
			$this->requests[] = [$url, $options];
			return $response;
		});
	}

	private function expectWarningWithoutAnswers(): void {
		$this->logger->expects($this->once())
			->method('warning')
			->with(
				$this->stringContains('Result webhook'),
				$this->callback(function (array $context): bool {
					$this->assertSame(1, $context['formId']);
					$this->assertStringNotContainsString('120.50', json_encode($context));
					$this->assertStringNotContainsString('receipt.pdf', json_encode($context));
					return true;
				}),
			);
	}

	public function testReturnsMarkdownAndSendsSignedPayload(): void {
		$this->mockAnswers();
		$this->mockResponse(200, '{"markdown":"Saved. **$1,800** left for Q4."}');

		$result = $this->service->getResult($this->createForm(), $this->createSubmission(), $this->createQuestions());

		$this->assertSame(self::processed('Saved. **$1,800** left for Q4.'), $result);
		$this->assertCount(1, $this->requests);
		[$url, $options] = $this->requests[0];
		$this->assertSame(self::URL, $url);

		$this->assertSame([
			'version' => 1,
			'form' => ['id' => 1, 'hash' => 'abcdefg', 'title' => 'Receipts'],
			'submission' => ['id' => 42, 'userId' => 'alice', 'timestamp' => 1764160000],
			'language' => 'de',
			'sentAt' => 1764160030,
			'answers' => [
				['questionId' => 3, 'text' => 'Amount', 'type' => 'short', 'values' => ['120.50']],
				[
					'questionId' => 4, 'text' => 'Receipt', 'type' => 'file', 'values' => ['receipt.pdf'],
					'files' => [['fileId' => 123, 'name' => 'receipt.pdf', 'path' => '/Forms/Receipts/receipt.pdf']],
				],
				['questionId' => 5, 'text' => 'Unanswered', 'type' => 'long', 'values' => []],
			],
		], json_decode($options['body'], true));

		$headers = $options['headers'];
		$this->assertSame('application/json', $headers['Content-Type']);
		$this->assertSame('Nextcloud-Forms/5.5.0', $headers['User-Agent']);
		$this->assertSame('submission.result', $headers['X-Nextcloud-Forms-Event']);
		$this->assertSame('sha256=' . hash_hmac('sha256', $options['body'], self::SECRET), $headers['X-Nextcloud-Forms-Signature']);

		$this->assertSame(5, $options['timeout']);
		$this->assertSame(5, $options['connect_timeout']);
		$this->assertFalse($options['allow_redirects']);
		$this->assertFalse($options['http_errors']);
	}

	public function testNoSignatureWithoutSecret(): void {
		$this->mockAnswers();
		$this->mockResponse(200, '{"markdown":"ok"}');

		$this->assertSame(self::processed('ok'), $this->service->getResult($this->createForm(secret: null), $this->createSubmission(), $this->createQuestions()));
		$this->assertArrayNotHasKey('X-Nextcloud-Forms-Signature', $this->requests[0][1]['headers']);
	}

	public function testAnonymousFormSendsNoUserId(): void {
		$this->mockAnswers();
		$this->mockResponse(200, '{"markdown":"ok"}');

		$this->service->getResult($this->createForm(anonymous: true), $this->createSubmission(), $this->createQuestions());

		$payload = json_decode($this->requests[0][1]['body'], true);
		$this->assertArrayHasKey('userId', $payload['submission']);
		$this->assertNull($payload['submission']['userId']);
	}

	public function testDisabledByAdmin(): void {
		$configService = $this->createMock(ConfigService::class);
		$configService->method('getAllowResultWebhook')->willReturn(false);
		$service = $this->createService($this->createArrayCache(), $configService);
		$this->client->expects($this->never())->method('post');

		$this->assertSame(self::failed(), $service->getResult($this->createForm(), $this->createSubmission(), $this->createQuestions()));
	}

	public function testNoUrl(): void {
		$this->client->expects($this->never())->method('post');
		$this->assertSame(self::failed(), $this->service->getResult($this->createForm(url: null), $this->createSubmission(), $this->createQuestions()));
	}

	public function testTimeout(): void {
		$this->mockAnswers();
		$this->configService->method('getResultWebhookAllowedHosts')->willReturn([]);
		$this->client->method('post')->willThrowException(new \RuntimeException('cURL error 28: Operation timed out after 5001 milliseconds'));
		$this->expectWarningWithoutAnswers();

		$this->assertSame(self::failed(), $this->service->getResult($this->createForm(), $this->createSubmission(), $this->createQuestions()));
	}

	public function testLocalAddressRejected(): void {
		$this->mockAnswers();
		$this->client->method('post')->willThrowException(new LocalServerException('Host "localhost" violates local access rules'));
		$this->expectWarningWithoutAnswers();

		$this->assertSame(self::failed(), $this->service->getResult($this->createForm(), $this->createSubmission(), $this->createQuestions()));
	}

	public static function dataInvalidResponses(): array {
		return [
			'serverError' => [500, '{"markdown":"boom"}'],
			'notFound' => [404, ''],
			'redirect' => [302, ''],
			'informational' => [100, ''],
			'invalidJson' => [200, 'not json'],
			'markdownNotString' => [200, '{"markdown":42}'],
			'jsonString' => [200, '"markdown"'],
			'jsonList' => [200, '["markdown"]'],
			'markdownTooLong' => [200, json_encode(['markdown' => str_repeat('a', 8193)])],
			'bodyTooLarge' => [200, json_encode(['markdown' => 'ok', 'padding' => str_repeat('a', 70000)])],
		];
	}

	#[DataProvider('dataInvalidResponses')]
	public function testInvalidResponseIsNoResult(int $status, string $body): void {
		$this->mockAnswers();
		$this->mockResponse($status, $body);
		$this->expectWarningWithoutAnswers();

		$this->assertSame(self::failed(), $this->service->getResult($this->createForm(), $this->createSubmission(), $this->createQuestions()));
	}

	public function testMarkdownAtLimitIsAccepted(): void {
		$this->mockAnswers();
		$this->mockResponse(200, json_encode(['markdown' => str_repeat('a', 8192)]));

		$this->assertSame(self::processed(str_repeat('a', 8192)), $this->service->getResult($this->createForm(), $this->createSubmission(), $this->createQuestions()));
	}

	public function testUndecryptableSecretIsNoResult(): void {
		$this->mockAnswers();
		$form = $this->createForm();
		$form->setResultWebhookSecret('garbage');
		$this->client->expects($this->never())->method('post');
		$this->expectWarningWithoutAnswers();

		$this->assertSame(self::failed(), $this->service->getResult($form, $this->createSubmission(), $this->createQuestions()));
	}

	public function testHostNotInAllowlistIsNotCalled(): void {
		$this->mockAnswers();
		$this->configService->method('getResultWebhookAllowedHosts')->willReturn(['n8n']);
		$this->client->expects($this->never())->method('post');
		$this->expectWarningWithoutAnswers();

		$this->assertSame(self::failed(), $this->service->getResult($this->createForm(), $this->createSubmission(), $this->createQuestions()));
	}

	public function testHostInAllowlistIsCalled(): void {
		$this->mockAnswers();
		$this->configService->method('getResultWebhookAllowedHosts')->willReturn(['n8n', 'hooks.example.com']);
		$this->mockResponse(200, '{"markdown":"ok"}');

		$this->assertSame(self::processed('ok'), $this->service->getResult($this->createForm(), $this->createSubmission(), $this->createQuestions()));
	}

	public static function dataValidateUrl(): array {
		return [
			'https' => ['https://hooks.example.com/x', [], true],
			'httpsAnyHost' => ['https://n8n:5678/webhook/forms-result', [], true],
			'httpAnyHost' => ['http://n8n:5678/webhook/forms-result', [], false],
			'httpsAllowedHost' => ['https://N8N:5678/webhook', ['n8n'], true],
			'httpHostAllowedForHttpsOnly' => ['http://n8n:5678/webhook', ['n8n'], false],
			'httpAllowedHost' => ['http://N8N:5678/webhook', ['http://n8n'], true],
			'httpsHostAllowedForHttp' => ['https://n8n/webhook', ['http://n8n'], true],
			'httpOtherHost' => ['http://evil.example/x', ['http://n8n'], false],
			'otherHost' => ['https://evil.example.com/x', ['n8n'], false],
			'subdomainNotAllowed' => ['https://a.n8n/x', ['n8n'], false],
			'ftp' => ['ftp://hooks.example.com/x', [], false],
			'javascript' => ['javascript:alert(1)', [], false],
			'noHost' => ['https:///x', [], false],
			'relative' => ['/webhook', [], false],
			'credentials' => ['https://user:pass@hooks.example.com/x', [], false],
			'backslashBeforeAt' => ['https://hooks.example.com\\@evil.example/x', [], false],
			'fragmentAt' => ['https://evil.example#@hooks.example.com/x', ['hooks.example.com'], false],
			'whitespaceInHost' => ["https://hooks.example.com\t.evil.example/x", [], false],
			'spaceInPath' => ['https://hooks.example.com/a b', [], false],
			'invalidHost' => ['https://-bad-.example/x', [], false],
			'ipv4' => ['https://192.0.2.10:8080/x', [], true],
			'ipv6' => ['https://[2001:db8::1]/x', [], true],
			'ipv6AllowedForHttp' => ['http://[2001:db8::1]/x', ['http://[2001:db8::1]'], true],
			'trailingDotNotAllowed' => ['https://hooks.example.com./x', ['hooks.example.com'], false],
			'tooLong' => ['https://hooks.example.com/' . str_repeat('a', 2048), [], false],
		];
	}

	#[DataProvider('dataValidateUrl')]
	public function testValidateUrl(string $url, array $allowedHosts, bool $valid): void {
		$this->configService->method('getResultWebhookAllowedHosts')->willReturn($allowedHosts);
		if (!$valid) {
			$this->expectException(\InvalidArgumentException::class);
		}
		$this->service->validateUrl($url);
		$this->addToAssertionCount(1);
	}

	public function testPrepareFormUpdateEncryptsSecretAndNormalizes(): void {
		$this->configService->method('getResultWebhookAllowedHosts')->willReturn([]);

		$this->assertSame(
			['resultWebhookUrl' => self::URL, 'resultWebhookSecret' => 'encrypted:' . self::SECRET, 'title' => 'x'],
			$this->service->prepareFormUpdate($this->createForm(url: null, secret: null), ['resultWebhookUrl' => ' ' . self::URL . ' ', 'resultWebhookSecret' => self::SECRET, 'title' => 'x']),
		);
		$this->assertSame(
			['resultWebhookUrl' => null, 'resultWebhookSecret' => null],
			$this->service->prepareFormUpdate($this->createForm(url: null, secret: null), ['resultWebhookUrl' => '', 'resultWebhookSecret' => '']),
		);
		$this->assertSame(['title' => 'x'], $this->service->prepareFormUpdate($this->createForm(url: null, secret: null), ['title' => 'x']));
	}

	public static function dataPrepareFormUpdateInvalid(): array {
		return [
			'urlNotString' => [['resultWebhookUrl' => ['https://x']]],
			'urlInvalid' => [['resultWebhookUrl' => 'file:///etc/passwd']],
			'secretNotString' => [['resultWebhookSecret' => 123]],
			'secretTooLong' => [['resultWebhookSecret' => str_repeat('a', 256)]],
		];
	}

	#[DataProvider('dataPrepareFormUpdateInvalid')]
	public function testPrepareFormUpdateInvalid(array $keyValuePairs): void {
		$this->configService->method('getResultWebhookAllowedHosts')->willReturn([]);
		$this->expectException(\InvalidArgumentException::class);
		$this->service->prepareFormUpdate($this->createForm(), $keyValuePairs);
	}

	public function testSendTestRequest(): void {
		$this->mockResponse(200, '{"markdown":"Test **ok**"}');
		$questions = [
			['id' => 3, 'text' => 'Amount', 'type' => 'short', 'options' => [], 'extraSettings' => []],
			['id' => 4, 'text' => 'Receipt', 'type' => 'file', 'options' => [], 'extraSettings' => []],
			['id' => 6, 'text' => 'Category', 'type' => 'dropdown', 'options' => [['id' => 1, 'text' => 'Travel']], 'extraSettings' => []],
		];

		$this->assertSame(self::processed('Test **ok**'), $this->service->sendTestRequest($this->createForm(), $questions, 'alice'));

		$payload = json_decode($this->requests[0][1]['body'], true);
		$this->assertTrue($payload['test']);
		$this->assertSame(0, $payload['submission']['id']);
		$this->assertSame('alice', $payload['submission']['userId']);
		$this->assertSame(['Test answer'], $payload['answers'][0]['values']);
		$this->assertSame([['fileId' => 0, 'name' => 'test.pdf', 'path' => null]], $payload['answers'][1]['files']);
		$this->assertSame(['Travel'], $payload['answers'][2]['values']);
		$this->assertArrayHasKey('X-Nextcloud-Forms-Signature', $this->requests[0][1]['headers']);
	}

	public function testSendTestRequestReportsReason(): void {
		$this->mockResponse(500, '{"error":"boom"}');

		$this->expectException(ResultWebhookException::class);
		$this->expectExceptionMessage('HTTP status 500');
		$this->service->sendTestRequest($this->createForm(), [], 'alice');
	}

	public function testSendTestRequestReportsTimeout(): void {
		$this->client->method('post')->willThrowException(new \RuntimeException('cURL error 28: Operation timed out'));

		$this->expectException(ResultWebhookException::class);
		$this->expectExceptionMessage('within 5 seconds');
		$this->service->sendTestRequest($this->createForm(), [], 'alice');
	}

	public function testSendTestRequestWithoutUrl(): void {
		$this->expectException(ResultWebhookException::class);
		$this->service->sendTestRequest($this->createForm(url: null), [], 'alice');
	}

	public function testIssueResultToken(): void {
		$submission = $this->createSubmission();
		$this->secureRandom->method('generate')->with(32, ISecureRandom::CHAR_ALPHANUMERIC)->willReturn('token');
		$this->submissionMapper->expects($this->once())->method('update')->with($submission);
		$this->jobList->expects($this->once())->method('add')->with(ResultWebhookFallbackJob::class, ['submissionId' => 42]);

		$this->assertSame('token', $this->service->issueResultToken($this->createForm(), $submission));
		$this->assertSame(hash('sha256', 'token'), $submission->getResultToken());
	}

	public function testIssueResultTokenWithoutWebhook(): void {
		$this->submissionMapper->expects($this->never())->method('update');
		$this->jobList->expects($this->never())->method('add');

		$this->assertNull($this->service->issueResultToken($this->createForm(url: null), $this->createSubmission()));
	}

	public function testRedeemResultToken(): void {
		$this->mockAnswers();
		$this->mockResponse(200, '{"markdown":"ok"}');
		$this->submissionMapper->expects($this->once())
			->method('consumeResultToken')
			->with(42, hash('sha256', 'token'))
			->willReturn(true);

		$this->assertSame(self::processed('ok'), $this->service->redeemResultToken($this->createForm(), $this->createSubmission(), 'token', $this->createQuestions()));
	}

	public function testRedeemResultTokenReturnsNullWhenWebhookFails(): void {
		$this->mockAnswers();
		$this->mockResponse(500, '');
		$this->submissionMapper->method('consumeResultToken')->willReturn(true);

		$this->assertSame(self::failed(), $this->service->redeemResultToken($this->createForm(), $this->createSubmission(), 'token', $this->createQuestions()));
	}

	public function testRedeemResultTokenOnlyOnce(): void {
		$this->submissionMapper->method('consumeResultToken')->willReturn(false);
		$this->client->expects($this->never())->method('post');

		$this->expectException(\InvalidArgumentException::class);
		$this->service->redeemResultToken($this->createForm(), $this->createSubmission(), 'token', $this->createQuestions());
	}

	public function testRedeemResultTokenExpired(): void {
		$submission = $this->createSubmission();
		$submission->setTimestamp(1764160030 - 120);
		$this->submissionMapper->expects($this->never())->method('consumeResultToken');
		$this->client->expects($this->never())->method('post');

		$this->expectException(\InvalidArgumentException::class);
		$this->service->redeemResultToken($this->createForm(), $submission, 'token', $this->createQuestions());
	}

	public function testRedeemResultTokenOfOtherForm(): void {
		$submission = $this->createSubmission();
		$submission->setFormId(2);
		$this->submissionMapper->expects($this->never())->method('consumeResultToken');

		$this->expectException(\InvalidArgumentException::class);
		$this->service->redeemResultToken($this->createForm(), $submission, 'token', $this->createQuestions());
	}

	public function testSendUnredeemed(): void {
		$this->mockAnswers();
		$this->mockResponse(200, '{"markdown":"ok"}');
		$submission = $this->createSubmission();
		$submission->setResultToken('hash');
		$this->submissionMapper->expects($this->once())->method('consumeResultToken')->with(42, 'hash')->willReturn(true);

		$this->service->sendUnredeemed($this->createForm(), $submission, $this->createQuestions());
		$this->assertCount(1, $this->requests);
	}

	public function testSendUnredeemedSkipsRedeemedToken(): void {
		$submission = $this->createSubmission();
		$submission->setResultToken('hash');
		$this->submissionMapper->method('consumeResultToken')->willReturn(false);
		$this->client->expects($this->never())->method('post');

		$this->service->sendUnredeemed($this->createForm(), $submission, $this->createQuestions());
	}

	public function testRedeemResultTokenCachesResultForTheTokenLifetime(): void {
		$this->mockAnswers();
		$this->mockResponse(200, '{"markdown":"ok"}');
		$this->submissionMapper->method('consumeResultToken')->willReturn(true);

		$this->service->redeemResultToken($this->createForm(), $this->createSubmission(), 'token', $this->createQuestions());

		// Submitted at 1764160000, now 1764160030: 90 of 120 seconds left
		$this->assertSame([['status' => 'done', 'result' => self::processed('ok')], 90], $this->cached[hash('sha256', 'token')]);
	}

	public function testRedeemResultTokenAgainReturnsCachedResultWithoutCallingWebhook(): void {
		$this->mockAnswers();
		$this->mockResponse(200, '{"markdown":"ok"}');
		$this->submissionMapper->method('consumeResultToken')->willReturnOnConsecutiveCalls(true, false);

		$first = $this->service->redeemResultToken($this->createForm(), $this->createSubmission(), 'token', $this->createQuestions());
		$second = $this->service->redeemResultToken($this->createForm(), $this->createSubmission(), 'token', $this->createQuestions());

		$this->assertSame(self::processed('ok'), $first);
		$this->assertSame(self::processed('ok'), $second);
		$this->assertCount(1, $this->requests);
	}

	public function testRedeemResultTokenAgainReturnsCachedFailure(): void {
		$this->mockAnswers();
		$this->mockResponse(500, '');
		$this->submissionMapper->method('consumeResultToken')->willReturnOnConsecutiveCalls(true, false);

		$this->assertSame(self::failed(), $this->service->redeemResultToken($this->createForm(), $this->createSubmission(), 'token', $this->createQuestions()));
		$this->assertSame(self::failed(), $this->service->redeemResultToken($this->createForm(), $this->createSubmission(), 'token', $this->createQuestions()));
		$this->assertCount(1, $this->requests);
	}

	public function testRedeemResultTokenWhileWebhookIsPending(): void {
		$this->cached[hash('sha256', 'token')] = [['status' => 'pending'], 90];
		$this->submissionMapper->method('consumeResultToken')->willReturn(false);
		$this->client->expects($this->never())->method('post');

		$this->expectException(ResultPendingException::class);
		$this->service->redeemResultToken($this->createForm(), $this->createSubmission(), 'token', $this->createQuestions());
	}

	public function testRedeemResultTokenMarksPendingWhileCallingWebhook(): void {
		$this->mockAnswers();
		$this->submissionMapper->method('consumeResultToken')->willReturn(true);
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn('{"markdown":"ok"}');
		$this->client->method('post')->willReturnCallback(function () use ($response): IResponse {
			$this->assertSame(['status' => 'pending'], $this->cached[hash('sha256', 'token')][0]);
			return $response;
		});

		$this->assertSame(self::processed('ok'), $this->service->redeemResultToken($this->createForm(), $this->createSubmission(), 'token', $this->createQuestions()));
	}

	public function testRedeemResultTokenAgainWithoutMemoryCacheIsRefused(): void {
		$nullCache = $this->createMock(ICache::class);
		$nullCache->method('get')->willReturn(null);
		$nullCache->method('set')->willReturn(true);
		$service = $this->createService($nullCache);
		$this->mockAnswers();
		$this->mockResponse(200, '{"markdown":"ok"}');
		$this->submissionMapper->method('consumeResultToken')->willReturnOnConsecutiveCalls(true, false);

		$this->assertSame(self::processed('ok'), $service->redeemResultToken($this->createForm(), $this->createSubmission(), 'token', $this->createQuestions()));
		$this->expectException(\InvalidArgumentException::class);
		$service->redeemResultToken($this->createForm(), $this->createSubmission(), 'token', $this->createQuestions());
	}

	public function testRedeemWrongTokenDoesNotReadOtherResults(): void {
		$this->cached[hash('sha256', 'token')] = [['status' => 'done', 'result' => self::processed('secret result')], 90];
		$this->submissionMapper->method('consumeResultToken')->willReturn(false);

		$this->expectException(\InvalidArgumentException::class);
		$this->service->redeemResultToken($this->createForm(), $this->createSubmission(), 'other-token', $this->createQuestions());
	}

	public function testFailureLogHasHostAndCauseButNoTokenOrAnswers(): void {
		$this->mockAnswers();
		$form = $this->createForm(url: 'https://hooks.example.com/webhook/s3cr3t-path?token=abc');
		$this->client->method('post')->willThrowException(new \RuntimeException(
			'cURL error 7: Failed to connect to hooks.example.com port 443 (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://hooks.example.com/webhook/s3cr3t-path?token=abc'
		));
		$this->logger->expects($this->once())
			->method('warning')
			->with('Result webhook of form {formId} failed: {reason}', $this->callback(function (array $context): bool {
				$this->assertSame('hooks.example.com', $context['host']);
				$this->assertSame('Could not connect to the webhook.', $context['reason']);
				$this->assertStringContainsString('cURL error 7: Failed to connect', $context['detail']);
				$json = json_encode($context);
				$this->assertStringNotContainsString('s3cr3t-path', $json);
				$this->assertStringNotContainsString('token=abc', $json);
				$this->assertStringNotContainsString('120.50', $json);
				return true;
			}));

		$this->assertSame(self::failed(), $this->service->getResult($form, $this->createSubmission(), $this->createQuestions()));
	}

	public function testSuccessIsLoggedAtDebugWithoutUrlPath(): void {
		$this->mockAnswers();
		$this->mockResponse(200, '{"markdown":"ok"}');
		$form = $this->createForm(url: 'https://hooks.example.com/webhook/s3cr3t-path');
		$logged = [];
		$this->logger->method('debug')->willReturnCallback(function (string $message, array $context) use (&$logged): void {
			$logged[] = [$message, $context];
		});

		$this->service->getResult($form, $this->createSubmission(), $this->createQuestions());

		$this->assertCount(1, $logged);
		[$message, $context] = $logged[0];
		$this->assertSame('Result webhook of form {formId} answered with HTTP status {status} in {durationMs} ms', $message);
		$this->assertSame(['formId' => 1, 'submissionId' => 42, 'host' => 'hooks.example.com', 'status' => 200], array_diff_key($context, ['durationMs' => true]));
		$this->assertIsInt($context['durationMs']);
	}

	public function testTimeoutOfOneSecondUsesSingular(): void {
		$configService = $this->createMock(ConfigService::class);
		$configService->method('getAllowResultWebhook')->willReturn(true);
		$configService->method('getResultWebhookTimeout')->willReturn(1);
		$service = $this->createService($this->createArrayCache(), $configService);
		$this->client->method('post')->willThrowException(new \RuntimeException('cURL error 28: Operation timed out'));

		$this->expectExceptionMessage('The webhook did not answer within 1 second.');
		$service->sendTestRequest($this->createForm(), [], 'alice');
	}

	public static function dataSecretOnUrlChange(): array {
		return [
			'otherHost' => [['resultWebhookUrl' => 'https://attacker.example/x'], null],
			'removed' => [['resultWebhookUrl' => ''], null],
			'sameHostOtherPath' => [['resultWebhookUrl' => 'https://hooks.example.com/other'], 'unchanged'],
			'otherHostWithNewSecret' => [['resultWebhookUrl' => 'https://attacker.example/x', 'resultWebhookSecret' => 'new'], 'encrypted:new'],
		];
	}

	#[DataProvider('dataSecretOnUrlChange')]
	public function testSecretIsRemovedWhenTheHostChanges(array $keyValuePairs, ?string $expectedSecret): void {
		$this->configService->method('getResultWebhookAllowedHosts')->willReturn([]);
		$result = $this->service->prepareFormUpdate($this->createForm(), $keyValuePairs);

		if ($expectedSecret === 'unchanged') {
			$this->assertArrayNotHasKey('resultWebhookSecret', $result);
		} else {
			$this->assertSame($expectedSecret, $result['resultWebhookSecret']);
		}
	}

	public function testInvalidUtf8InAnswersDoesNotFailTheCall(): void {
		$answer = new Answer();
		$answer->setQuestionId(3);
		$answer->setText("12\xC3\x28");
		$this->answerMapper->method('findBySubmission')->willReturn([$answer]);
		$this->mockResponse(200, '{"markdown":"ok"}');

		$this->assertSame(self::processed('ok'), $this->service->getResult($this->createForm(), $this->createSubmission(), $this->createQuestions()));
		$this->assertStringContainsString('"values":["12', $this->requests[0][1]['body']);
	}

	public static function dataHttpMessages(): array {
		return [
			'anyHost' => [[], 'The webhook URL must use https. The administrator can allow http for single internal hosts.'],
			'httpsOnlyHost' => [['n8n'], 'The administrator only allows https for this host.'],
		];
	}

	#[DataProvider('dataHttpMessages')]
	public function testHttpIsRefusedWithReason(array $allowedHosts, string $message): void {
		$this->configService->method('getResultWebhookAllowedHosts')->willReturn($allowedHosts);
		$this->expectExceptionMessage($message);
		$this->service->validateUrl('http://n8n:5678/webhook');
	}

	public function testHttpWebhookStopsWhenAdminRemovesHttp(): void {
		$this->mockAnswers();
		$this->configService->method('getResultWebhookAllowedHosts')->willReturn(['hooks.example.com']);
		$this->client->expects($this->never())->method('post');
		$this->expectWarningWithoutAnswers();

		$this->assertSame(self::failed(), $this->service->getResult($this->createForm(url: 'http://hooks.example.com/x'), $this->createSubmission(), $this->createQuestions()));
	}

	/**
	 * @return list<array<string, mixed>> one question of each kind with options, as FormsService::getQuestions() returns them
	 */
	private static function questionsOfAllTypes(): array {
		$choice = static fn (int $id, string $text, string $type = 'choice'): array => ['id' => $id, 'text' => $text, 'optionType' => $type];
		$gridOptions = [$choice(81, 'Monday', 'row'), $choice(82, 'Tuesday', 'row'), $choice(91, 'Morning', 'column'), $choice(92, 'Evening', 'column')];
		return [
			['id' => 1, 'text' => 'Payment', 'type' => 'multiple_unique', 'options' => [$choice(11, 'Card'), $choice(12, 'Cash')], 'extraSettings' => []],
			['id' => 2, 'text' => 'Categories', 'type' => 'multiple', 'options' => [$choice(21, 'Travel'), $choice(22, 'Food')], 'extraSettings' => ['allowOtherAnswer' => true]],
			['id' => 3, 'text' => 'Currency', 'type' => 'dropdown', 'options' => [$choice(31, 'USD'), $choice(32, 'EUR')], 'extraSettings' => []],
			['id' => 4, 'text' => 'Priorities', 'type' => 'ranking', 'options' => [$choice(41, 'Price'), $choice(42, 'Speed'), $choice(43, 'Quality')], 'extraSettings' => []],
			['id' => 5, 'text' => 'Availability', 'type' => 'grid', 'options' => $gridOptions, 'extraSettings' => ['questionType' => 'radio']],
			['id' => 6, 'text' => 'Meals', 'type' => 'grid', 'options' => $gridOptions, 'extraSettings' => ['questionType' => 'checkbox']],
			['id' => 7, 'text' => 'Guests', 'type' => 'grid', 'options' => $gridOptions, 'extraSettings' => ['questionType' => 'number']],
			['id' => 8, 'text' => 'Satisfaction', 'type' => 'linearscale', 'options' => [], 'extraSettings' => ['optionsLowest' => 1, 'optionsHighest' => 5]],
			['id' => 9, 'text' => 'Receipt', 'type' => 'file', 'options' => [], 'extraSettings' => []],
		];
	}

	public function testPayloadOfAllQuestionTypes(): void {
		$stored = [
			[1, 'Card'],
			[2, 'Travel'], [2, 'Parking fees'],
			[3, 'EUR'],
			[4, '[43,41,42]'],
			[5, '{"81":91,"82":92}'],
			[6, '{"81":[91,92]}'],
			[7, '{"81":{"91":"2","92":""},"82":{"92":"4"}}'],
			[8, '4'],
		];
		$this->answerMapper->method('findBySubmission')->willReturn(array_map(static function (array $row): Answer {
			$answer = new Answer();
			$answer->setQuestionId($row[0]);
			$answer->setText($row[1]);
			return $answer;
		}, $stored));
		$this->mockResponse(200, '{"markdown":"ok"}');

		$this->service->getResult($this->createForm(), $this->createSubmission(), self::questionsOfAllTypes());

		$answers = json_decode($this->requests[0][1]['body'], true)['answers'];
		$this->assertSame(['Card'], $answers[0]['values']);
		$this->assertSame(['Travel', 'Parking fees'], $answers[1]['values']);
		$this->assertSame(['EUR'], $answers[2]['values']);
		$this->assertSame(['Quality', 'Price', 'Speed'], $answers[3]['values']);
		$this->assertSame(['Monday: Morning', 'Tuesday: Evening'], $answers[4]['values']);
		$this->assertSame([['row' => 'Monday', 'values' => ['Morning']], ['row' => 'Tuesday', 'values' => ['Evening']]], $answers[4]['grid']);
		$this->assertSame(['Monday: Morning; Evening'], $answers[5]['values']);
		$this->assertSame([['row' => 'Monday', 'values' => ['Morning', 'Evening']], ['row' => 'Tuesday', 'values' => []]], $answers[5]['grid']);
		$this->assertSame(['Monday: Morning 2', 'Tuesday: Evening 4'], $answers[6]['values']);
		$this->assertSame([['row' => 'Monday', 'numbers' => ['Morning' => '2']], ['row' => 'Tuesday', 'numbers' => ['Evening' => '4']]], $answers[6]['grid']);
		$this->assertSame(['4'], $answers[7]['values']);
		$this->assertSame(['questionId' => 9, 'text' => 'Receipt', 'type' => 'file', 'values' => [], 'files' => []], $answers[8]);

		// What could be answered, next to what was answered
		$this->assertSame(['Card', 'Cash'], $answers[0]['options']);
		$this->assertSame(['Travel', 'Food'], $answers[1]['options']);
		$this->assertSame(['Parking fees'], array_values(array_diff($answers[1]['values'], $answers[1]['options'])), 'other answers are values not in options');
		$this->assertSame(['USD', 'EUR'], $answers[2]['options']);
		$this->assertSame(['Price', 'Speed', 'Quality'], $answers[3]['options']);
		$this->assertSame(['rows' => ['Monday', 'Tuesday'], 'columns' => ['Morning', 'Evening']], $answers[4]['options']);
		$this->assertSame(['from' => 1, 'to' => 5, 'fromLabel' => null, 'toLabel' => null], $answers[7]['options']);
		$this->assertArrayNotHasKey('options', $answers[8]);
	}

	public function testLinearScaleOptionsWithLabels(): void {
		$this->answerMapper->method('findBySubmission')->willReturn([]);
		$this->mockResponse(200, '{"markdown":"ok"}');
		$question = ['id' => 1, 'text' => 'Mood', 'type' => 'linearscale', 'options' => [],
			'extraSettings' => ['optionsLowest' => 0, 'optionsHighest' => 10, 'optionsLabelLowest' => 'Bad', 'optionsLabelHighest' => 'Great']];

		$this->service->getResult($this->createForm(), $this->createSubmission(), [$question]);

		$answers = json_decode($this->requests[0][1]['body'], true)['answers'];
		$this->assertSame(['from' => 0, 'to' => 10, 'fromLabel' => 'Bad', 'toLabel' => 'Great'], $answers[0]['options']);
	}

	public function testUnansweredGridAndRanking(): void {
		$this->answerMapper->method('findBySubmission')->willReturn([]);
		$this->mockResponse(200, '{"markdown":"ok"}');

		$this->service->getResult($this->createForm(), $this->createSubmission(), self::questionsOfAllTypes());

		$body = $this->requests[0][1]['body'];
		$answers = json_decode($body, true)['answers'];
		$this->assertCount(9, $answers);
		foreach ($answers as $answer) {
			$this->assertSame([], $answer['values'], $answer['text']);
		}
		$this->assertSame([['row' => 'Monday', 'values' => []], ['row' => 'Tuesday', 'values' => []]], $answers[4]['grid']);
		$this->assertStringContainsString('{"row":"Monday","numbers":{}}', $body);
	}

	public function testTestRequestCoversAllQuestionTypes(): void {
		$this->mockResponse(200, '{"markdown":"ok"}');

		$this->service->sendTestRequest($this->createForm(), self::questionsOfAllTypes(), 'alice');

		$answers = json_decode($this->requests[0][1]['body'], true)['answers'];
		$this->assertCount(9, $answers);
		$this->assertSame(['Card'], $answers[0]['values']);
		$this->assertSame(['Price', 'Speed', 'Quality'], $answers[3]['values']);
		$this->assertSame(['Monday: Morning', 'Tuesday: Morning'], $answers[4]['values']);
		$this->assertSame(['Monday: Morning', 'Tuesday: Morning'], $answers[5]['values']);
		$this->assertSame(['Monday: Morning 1', 'Tuesday: Morning 1'], $answers[6]['values']);
		$this->assertSame(['1'], $answers[7]['values']);
		$this->assertSame([['fileId' => 0, 'name' => 'test.pdf', 'path' => null]], $answers[8]['files']);
	}

	public static function dataSuccessfulResponses(): array {
		return [
			'markdown' => [200, '{"markdown":"Saved."}', 'processed', 'Saved.'],
			'createdWithMarkdown' => [201, '{"markdown":"Saved."}', 'processed', 'Saved.'],
			'emptyBody' => [200, '', 'processed', null],
			'noContent' => [204, '', 'processed', null],
			'emptyObject' => [200, '{}', 'processed', null],
			'otherFields' => [200, '{"message":"Workflow was started"}', 'processed', null],
			'markdownNull' => [200, '{"markdown":null}', 'processed', null],
			'markdownBlank' => [200, '{"markdown":"   "}', 'processed', null],
			'accepted' => [202, '', 'started', null],
			'acceptedWithMarkdown' => [202, '{"markdown":"Your receipt is being checked."}', 'started', 'Your receipt is being checked.'],
		];
	}

	#[DataProvider('dataSuccessfulResponses')]
	public function testSuccessfulResponses(int $status, string $body, string $expectedStatus, ?string $expectedMessage): void {
		$this->mockAnswers();
		$this->mockResponse($status, $body);
		$this->logger->expects($this->never())->method('warning');

		$this->assertSame(
			['resultStatus' => $expectedStatus, 'resultMessage' => $expectedMessage],
			$this->service->getResult($this->createForm(), $this->createSubmission(), $this->createQuestions()),
		);
	}
}
