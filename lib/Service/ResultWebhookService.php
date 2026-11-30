<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\BackgroundJob\ResultWebhookFallbackJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\Answer;
use OCA\Forms\Db\AnswerMapper;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\Submission;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Exception\ResultPendingException;
use OCA\Forms\Exception\ResultWebhookException;
use OCA\Forms\ResponseDefinitions;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\LocalServerException;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IL10N;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type FormsSubmissionResult from ResponseDefinitions
 *
 * Calls the result webhook of a form for a submission and returns whether it
 * processed the submission or started processing it, with optional Markdown
 * to show to the respondent.
 *
 * A new submission gets a one-time result token. The respondent's client
 * redeems it right after submitting, which calls the webhook. If it is not
 * redeemed in time, a background job calls the webhook instead, so every
 * submission reaches it exactly once.
 *
 * While the token is valid, the result is also kept in the distributed cache,
 * so a client whose connection dropped can fetch it again without calling the
 * webhook twice. Without a memory cache such retries are refused.
 */
class ResultWebhookService {
	public const EVENT = 'submission.result';
	public const PAYLOAD_VERSION = 1;

	private const CACHE_PENDING = 'pending';
	private const CACHE_DONE = 'done';

	private readonly ICache $resultCache;

	public function __construct(
		private readonly ConfigService $configService,
		private readonly IClientService $clientService,
		private readonly ICrypto $crypto,
		private readonly AnswerMapper $answerMapper,
		private readonly SubmissionMapper $submissionMapper,
		private readonly ISecureRandom $secureRandom,
		private readonly IJobList $jobList,
		private readonly ITimeFactory $timeFactory,
		private readonly IRootFolder $rootFolder,
		private readonly IAppManager $appManager,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
		ICacheFactory $cacheFactory,
	) {
		$this->resultCache = $cacheFactory->createDistributed('forms_result_webhook');
	}

	/**
	 * Validate and normalize the result webhook keys of a form update.
	 * The secret is encrypted, an empty URL or secret removes it.
	 *
	 * Moving the webhook to another host removes the secret unless a new one is
	 * given, so an editor who does not know the secret cannot have requests signed
	 * with it sent to a server of their choice.
	 *
	 * @param array<string, mixed> $keyValuePairs
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException
	 */
	public function prepareFormUpdate(Form $form, array $keyValuePairs): array {
		if (array_key_exists('resultWebhookUrl', $keyValuePairs)) {
			$url = $keyValuePairs['resultWebhookUrl'];
			if ($url !== null && !is_string($url)) {
				throw new \InvalidArgumentException($this->l10n->t('The webhook URL must be text.'));
			}
			$url = trim((string)$url);
			if ($url !== '') {
				$this->validateUrl($url);
			}
			$keyValuePairs['resultWebhookUrl'] = $url === '' ? null : $url;

			if (!array_key_exists('resultWebhookSecret', $keyValuePairs)
				&& ($form->getResultWebhookSecret() ?? '') !== ''
				&& self::hostOf($keyValuePairs['resultWebhookUrl']) !== self::hostOf($form->getResultWebhookUrl())) {
				$keyValuePairs['resultWebhookSecret'] = null;
			}
		}

		if (array_key_exists('resultWebhookSecret', $keyValuePairs)) {
			$secret = $keyValuePairs['resultWebhookSecret'];
			if ($secret !== null && !is_string($secret)) {
				throw new \InvalidArgumentException($this->l10n->t('The webhook secret must be text.'));
			}
			$secret = (string)$secret;
			if (mb_strlen($secret) > Constants::MAX_STRING_LENGTHS['resultWebhookSecret']) {
				throw new \InvalidArgumentException($this->l10n->t('The webhook secret can have at most %d characters.', [Constants::MAX_STRING_LENGTHS['resultWebhookSecret']]));
			}
			$keyValuePairs['resultWebhookSecret'] = $secret === '' ? null : $this->crypto->encrypt($secret);
		}

		return $keyValuePairs;
	}

	/**
	 * Check scheme, length and the admin's host allowlist of a webhook URL.
	 * Local addresses are checked by the HTTP client when calling it.
	 *
	 * @throws \InvalidArgumentException
	 */
	public function validateUrl(string $url): void {
		if (strlen($url) > Constants::MAX_STRING_LENGTHS['resultWebhookUrl']) {
			throw new \InvalidArgumentException($this->l10n->t('The webhook URL can have at most %d characters.', [Constants::MAX_STRING_LENGTHS['resultWebhookUrl']]));
		}

		$parts = parse_url($url);
		if ($parts === false) {
			throw new \InvalidArgumentException($this->l10n->t('The webhook URL must start with http:// or https://.'));
		}
		$scheme = strtolower($parts['scheme'] ?? '');
		$host = strtolower($parts['host'] ?? '');
		if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
			throw new \InvalidArgumentException($this->l10n->t('The webhook URL must start with http:// or https://.'));
		}
		if (isset($parts['user']) || isset($parts['pass'])) {
			throw new \InvalidArgumentException($this->l10n->t('The webhook URL must not contain a user name or password. Use the secret instead.'));
		}
		if (preg_match('/[\s\\\\]/', $url) === 1 || !self::isValidHost($host)) {
			throw new \InvalidArgumentException($this->l10n->t('The webhook URL does not contain a valid host name.'));
		}

		// Plain http only for hosts the admin listed as "http://host", as the answers and the
		// reply shown to the respondent could otherwise be read or changed on the way.
		$allowedHosts = $this->configService->getResultWebhookAllowedHosts();
		$httpsAllowed = $allowedHosts === [] || in_array($host, $allowedHosts, true) || in_array('http://' . $host, $allowedHosts, true);
		if (!$httpsAllowed) {
			throw new \InvalidArgumentException($this->l10n->t('The administrator does not allow webhooks to this host.'));
		}
		if ($scheme === 'http' && !in_array('http://' . $host, $allowedHosts, true)) {
			throw new \InvalidArgumentException($allowedHosts === []
				? $this->l10n->t('The webhook URL must use https. The administrator can allow http for single internal hosts.')
				: $this->l10n->t('The administrator only allows https for this host.'));
		}
	}

	/**
	 * Whether submissions to the form call a result webhook
	 */
	public function isActive(Form $form): bool {
		return $this->configService->getAllowResultWebhook() && $this->hasWebhook($form);
	}

	/**
	 * Give a new submission a one-time token to fetch its result, and schedule
	 * the fallback call in case the token is not redeemed.
	 *
	 * @return ?string the token, or null if the form has no active result webhook
	 */
	public function issueResultToken(Form $form, Submission $submission): ?string {
		if (!$this->isActive($form)) {
			return null;
		}

		$token = $this->secureRandom->generate(32, ISecureRandom::CHAR_ALPHANUMERIC);
		$submission->setResultToken(hash('sha256', $token));
		$this->submissionMapper->update($submission);
		$this->jobList->add(ResultWebhookFallbackJob::class, ['submissionId' => $submission->getId()]);

		return $token;
	}

	/**
	 * Redeem the result token of a submission and call the webhook.
	 * Redeeming the same token again while it is valid returns the same result
	 * from the cache, without calling the webhook again.
	 *
	 * @param list<array<string, mixed>> $questions questions of the form, as returned by FormsService::getQuestions()
	 * @return FormsSubmissionResult
	 * @throws \InvalidArgumentException the token is invalid or expired, or was used and its result is not cached
	 * @throws ResultPendingException the token was used by a request that is still calling the webhook
	 */
	public function redeemResultToken(Form $form, Submission $submission, string $token, array $questions): array {
		if ($submission->getFormId() !== $form->getId() || $this->isResultTokenExpired($submission)) {
			$this->logger->debug('Refused result token of submission {submissionId}: wrong form or expired', [
				'formId' => $form->getId(),
				'submissionId' => $submission->getId(),
			]);
			throw new \InvalidArgumentException('Invalid result token');
		}

		$tokenHash = hash('sha256', $token);
		if (!$this->submissionMapper->consumeResultToken($submission->getId(), $tokenHash)) {
			return $this->getCachedResult($tokenHash, $form, $submission);
		}

		$ttl = max(1, Constants::RESULT_WEBHOOK_TOKEN_TTL - ($this->timeFactory->getTime() - $submission->getTimestamp()));
		$this->resultCache->set($tokenHash, ['status' => self::CACHE_PENDING], $ttl);
		$result = $this->getResult($form, $submission, $questions);
		$this->resultCache->set($tokenHash, ['status' => self::CACHE_DONE, 'result' => $result], $ttl);

		return $result;
	}

	/**
	 * @return FormsSubmissionResult
	 * @throws \InvalidArgumentException no result is cached for the token
	 * @throws ResultPendingException
	 */
	private function getCachedResult(string $tokenHash, Form $form, Submission $submission): array {
		$context = ['formId' => $form->getId(), 'submissionId' => $submission->getId()];
		$cached = $this->resultCache->get($tokenHash);
		if (!is_array($cached)) {
			$this->logger->debug('Refused result token of submission {submissionId}: unknown, or used and not cached', $context);
			throw new \InvalidArgumentException('Invalid result token');
		}
		if (($cached['status'] ?? null) === self::CACHE_PENDING) {
			$this->logger->debug('Result of submission {submissionId} is still pending', $context);
			throw new ResultPendingException();
		}
		$this->logger->debug('Result of submission {submissionId} served again from the cache', $context);
		$result = $cached['result'] ?? null;
		return is_array($result) && isset($result['resultStatus']) ? $result : self::failedResult();
	}

	public function isResultTokenExpired(Submission $submission): bool {
		return $this->timeFactory->getTime() - $submission->getTimestamp() >= Constants::RESULT_WEBHOOK_TOKEN_TTL;
	}

	/**
	 * Call the webhook for a submission whose result token was not redeemed, discarding the answer
	 *
	 * @param list<array<string, mixed>> $questions
	 */
	public function sendUnredeemed(Form $form, Submission $submission, array $questions): void {
		$tokenHash = $submission->getResultToken();
		if ($tokenHash === null || !$this->submissionMapper->consumeResultToken($submission->getId(), $tokenHash)) {
			return;
		}
		$this->logger->debug('Calling result webhook of form {formId} for submission {submissionId}, whose result was not fetched', [
			'formId' => $form->getId(),
			'submissionId' => $submission->getId(),
		]);
		$this->getResult($form, $submission, $questions);
	}

	/**
	 * Call the result webhook of the form for a stored submission.
	 * Never throws: any failure is logged and results in the failed status.
	 *
	 * @param list<array<string, mixed>> $questions questions of the form, as returned by FormsService::getQuestions()
	 * @return FormsSubmissionResult
	 */
	public function getResult(Form $form, Submission $submission, array $questions): array {
		if (!$this->isActive($form)) {
			return self::failedResult();
		}

		try {
			return $this->send($form, $this->buildPayload($form, $submission, $questions), $submission->getId());
		} catch (\Throwable $e) {
			// Neither the answers nor the full URL (it can contain tokens) end up in the log.
			$this->logger->warning('Result webhook of form {formId} failed: {reason}', [
				'formId' => $form->getId(),
				'submissionId' => $submission->getId(),
				'host' => self::hostOf($form->getResultWebhookUrl()),
				'reason' => $e->getMessage(),
				'detail' => self::describeCause($e),
				'exceptionClass' => $e::class,
			]);
			return self::failedResult();
		}
	}

	/**
	 * @return FormsSubmissionResult
	 */
	private static function failedResult(): array {
		return ['resultStatus' => Constants::RESULT_STATUS_FAILED, 'resultMessage' => null];
	}

	/**
	 * Call the result webhook of the form with dummy answers, so editors can check their setup.
	 *
	 * @param list<array<string, mixed>> $questions
	 * @return FormsSubmissionResult
	 * @throws ResultWebhookException
	 */
	public function sendTestRequest(Form $form, array $questions, ?string $userId): array {
		if (!$this->configService->getAllowResultWebhook()) {
			throw new ResultWebhookException($this->l10n->t('The result webhook is disabled by the administrator.'));
		}
		if (!$this->hasWebhook($form)) {
			throw new ResultWebhookException($this->l10n->t('No result webhook URL is set.'));
		}

		$answers = array_map(fn (array $question): array => $this->buildTestAnswer($question), $questions);

		$payload = $this->buildPayloadSkeleton($form, 0, $form->getIsAnonymous() ? null : $userId, $this->timeFactory->getTime(), $answers);
		$payload['test'] = true;
		try {
			return $this->send($form, $payload, 0);
		} catch (ResultWebhookException $e) {
			$this->logger->debug('Test request to the result webhook of form {formId} failed: {reason}', [
				'formId' => $form->getId(),
				'host' => self::hostOf($form->getResultWebhookUrl()),
				'reason' => $e->getMessage(),
				'detail' => self::describeCause($e),
			]);
			throw $e;
		}
	}

	/**
	 * @param list<array<string, mixed>> $questions
	 * @return array<string, mixed>
	 */
	public function buildPayload(Form $form, Submission $submission, array $questions): array {
		$answersByQuestion = AnswerMapper::groupByQuestion($this->answerMapper->findBySubmission($submission->getId()));

		// All questions, unanswered ones with empty values, so receivers get a stable structure
		$answers = [];
		foreach ($questions as $question) {
			$questionAnswers = $answersByQuestion[$question['id']] ?? [];
			$answer = $this->describeAnswer($question, array_map(static fn (Answer $answer): string => $answer->getText(), $questionAnswers));
			if ($question['type'] === Constants::ANSWER_TYPE_FILE) {
				$answer['files'] = array_map(fn (Answer $answer): array => [
					'fileId' => $answer->getFileId(),
					'name' => $answer->getText(),
					'path' => $this->getFilePath($form, $answer->getFileId()),
				], $questionAnswers);
			}
			$answers[] = $answer;
		}

		return $this->buildPayloadSkeleton(
			$form,
			$submission->getId(),
			$form->getIsAnonymous() ? null : $submission->getUserId(),
			$submission->getTimestamp(),
			$answers,
		);
	}

	/**
	 * One question with its answer as readable texts. Grid and ranking answers are stored as JSON
	 * of option ids, so they are resolved to the option texts here.
	 *
	 * @param array<string, mixed> $question
	 * @param list<string> $texts stored answer texts
	 * @return array<string, mixed>
	 */
	private function describeAnswer(array $question, array $texts): array {
		$answer = [
			'questionId' => $question['id'],
			'text' => $question['text'],
			'type' => $question['type'],
			'values' => $texts,
		];

		/** @var list<array{id: int, text: string, optionType?: ?string}> $options */
		$options = $question['options'] ?? [];
		$optionTexts = [];
		foreach ($options as $option) {
			$optionTexts[$option['id']] = $option['text'];
		}
		$decoded = isset($texts[0]) ? json_decode($texts[0], true) : null;

		$ofType = static fn (string $type): array => array_values(array_map(
			static fn (array $option): string => $option['text'],
			array_filter($options, static fn (array $option): bool => ($option['optionType'] ?? Constants::OPTION_TYPE_CHOICE) === $type),
		));
		// What could be answered, next to what was answered in `values`
		if (in_array($question['type'], [Constants::ANSWER_TYPE_DROPDOWN, Constants::ANSWER_TYPE_MULTIPLE, Constants::ANSWER_TYPE_MULTIPLEUNIQUE, Constants::ANSWER_TYPE_RANKING], true)) {
			$answer['options'] = $ofType(Constants::OPTION_TYPE_CHOICE);
		} elseif ($question['type'] === Constants::ANSWER_TYPE_GRID) {
			$answer['options'] = ['rows' => $ofType(Constants::OPTION_TYPE_ROW), 'columns' => $ofType(Constants::OPTION_TYPE_COLUMN)];
		} elseif ($question['type'] === Constants::ANSWER_TYPE_LINEARSCALE) {
			$extraSettings = $question['extraSettings'] ?? [];
			$answer['options'] = [
				'from' => (int)($extraSettings['optionsLowest'] ?? 1),
				'to' => (int)($extraSettings['optionsHighest'] ?? 5),
				'fromLabel' => ($extraSettings['optionsLabelLowest'] ?? '') !== '' ? $extraSettings['optionsLabelLowest'] : null,
				'toLabel' => ($extraSettings['optionsLabelHighest'] ?? '') !== '' ? $extraSettings['optionsLabelHighest'] : null,
			];
		}

		if ($question['type'] === Constants::ANSWER_TYPE_RANKING) {
			$answer['values'] = is_array($decoded)
				? array_values(array_map(static fn (mixed $id): string => $optionTexts[$id] ?? (string)$id, $decoded))
				: [];
		} elseif ($question['type'] === Constants::ANSWER_TYPE_GRID) {
			$answer['values'] = [];
			$answer['grid'] = [];
			$cellType = $question['extraSettings']['questionType'] ?? Constants::ANSWER_GRID_TYPE_RADIO;
			foreach ($options as $row) {
				if (($row['optionType'] ?? null) !== Constants::OPTION_TYPE_ROW) {
					continue;
				}
				$cell = is_array($decoded) ? ($decoded[$row['id']] ?? null) : null;
				if ($cellType === Constants::ANSWER_GRID_TYPE_NUMBER) {
					$numbers = [];
					foreach (is_array($cell) ? $cell : [] as $columnId => $number) {
						if ($number !== '' && $number !== null) {
							$numbers[$optionTexts[$columnId] ?? (string)$columnId] = (string)$number;
						}
					}
					$answer['grid'][] = ['row' => $row['text'], 'numbers' => (object)$numbers];
					$text = implode(', ', array_map(static fn (string $column, string $number): string => $column . ' ' . $number, array_keys($numbers), $numbers));
				} else {
					$columnIds = $cell === null || $cell === '' ? [] : (is_array($cell) ? $cell : [$cell]);
					$columns = array_values(array_map(static fn (mixed $id): string => $optionTexts[$id] ?? (string)$id, $columnIds));
					$answer['grid'][] = ['row' => $row['text'], 'values' => $columns];
					$text = implode('; ', $columns);
				}
				if ($text !== '') {
					$answer['values'][] = $row['text'] . ': ' . $text;
				}
			}
		}

		return $answer;
	}

	private function hasWebhook(Form $form): bool {
		return ($form->getResultWebhookUrl() ?? '') !== '';
	}

	/**
	 * @param list<array<string, mixed>> $answers
	 * @return array<string, mixed>
	 */
	private function buildPayloadSkeleton(Form $form, int $submissionId, ?string $userId, int $timestamp, array $answers): array {
		return [
			'version' => self::PAYLOAD_VERSION,
			'form' => [
				'id' => $form->getId(),
				'hash' => $form->getHash(),
				'title' => $form->getTitle(),
			],
			'submission' => [
				'id' => $submissionId,
				'userId' => $userId,
				'timestamp' => $timestamp,
			],
			// Language of the respondent, so the webhook can answer in it. The instance default when called in the background.
			'language' => $this->l10n->getLanguageCode(),
			// Signed with the body, so receivers can reject replayed requests
			'sentAt' => $this->timeFactory->getTime(),
			'answers' => $answers,
		];
	}

	/**
	 * A dummy answer in the stored format, described like a real one
	 *
	 * @param array<string, mixed> $question
	 * @return array<string, mixed>
	 */
	private function buildTestAnswer(array $question): array {
		/** @var list<array{id: int, text: string, optionType?: ?string}> $options */
		$options = $question['options'] ?? [];
		$ofType = static fn (string $type): array => array_values(array_filter(
			$options,
			static fn (array $option): bool => ($option['optionType'] ?? Constants::OPTION_TYPE_CHOICE) === $type,
		));
		$choices = $ofType(Constants::OPTION_TYPE_CHOICE);
		$rows = $ofType(Constants::OPTION_TYPE_ROW);
		$columns = $ofType(Constants::OPTION_TYPE_COLUMN);
		$now = $this->timeFactory->getTime();

		$texts = match ($question['type']) {
			Constants::ANSWER_TYPE_DATE => [date('Y-m-d', $now)],
			Constants::ANSWER_TYPE_DATETIME => [date('Y-m-d H:i', $now)],
			Constants::ANSWER_TYPE_TIME => [date('H:i', $now)],
			Constants::ANSWER_TYPE_COLOR => ['#0082c9'],
			Constants::ANSWER_TYPE_LINEARSCALE => [(string)($question['extraSettings']['optionsLowest'] ?? 1)],
			Constants::ANSWER_TYPE_FILE => ['test.pdf'],
			Constants::ANSWER_TYPE_MULTIPLE, Constants::ANSWER_TYPE_MULTIPLEUNIQUE, Constants::ANSWER_TYPE_DROPDOWN => isset($choices[0]) ? [$choices[0]['text']] : [],
			Constants::ANSWER_TYPE_RANKING => [json_encode(array_map(static fn (array $option): int => $option['id'], $choices))],
			Constants::ANSWER_TYPE_GRID => isset($columns[0]) ? [json_encode(array_fill_keys(
				array_map(static fn (array $row): int => $row['id'], $rows),
				match ($question['extraSettings']['questionType'] ?? Constants::ANSWER_GRID_TYPE_RADIO) {
					Constants::ANSWER_GRID_TYPE_CHECKBOX => [$columns[0]['id']],
					Constants::ANSWER_GRID_TYPE_NUMBER => [$columns[0]['id'] => 1],
					default => $columns[0]['id'],
				},
			))] : [],
			Constants::ANSWER_TYPE_SHORT, Constants::ANSWER_TYPE_LONG => [$this->l10n->t('Test answer')],
			default => [],
		};

		$answer = $this->describeAnswer($question, $texts);
		if ($question['type'] === Constants::ANSWER_TYPE_FILE) {
			$answer['files'] = [['fileId' => 0, 'name' => 'test.pdf', 'path' => null]];
		}
		return $answer;
	}

	/**
	 * Path of an uploaded file relative to the form owner's home, where Forms stores it
	 */
	private function getFilePath(Form $form, ?int $fileId): ?string {
		if ($fileId === null) {
			return null;
		}
		try {
			$userFolder = $this->rootFolder->getUserFolder($form->getOwnerId());
			$node = $userFolder->getFirstNodeById($fileId);
			return $node === null ? null : $userFolder->getRelativePath($node->getPath());
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * @param array<string, mixed> $payload
	 * @param int $submissionId for logging, 0 for test requests
	 * @return FormsSubmissionResult
	 * @throws ResultWebhookException
	 */
	private function send(Form $form, array $payload, int $submissionId): array {
		$url = (string)$form->getResultWebhookUrl();
		try {
			// The allowlist may have changed since the URL was saved
			$this->validateUrl($url);
		} catch (\InvalidArgumentException $e) {
			throw new ResultWebhookException($e->getMessage(), 0, $e);
		}

		$body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		$headers = [
			'Content-Type' => 'application/json',
			'Accept' => 'application/json',
			// No compression, so the size limit applies to the actual body
			'Accept-Encoding' => 'identity',
			'User-Agent' => 'Nextcloud-Forms/' . $this->appManager->getAppVersion('forms'),
			'X-Nextcloud-Forms-Event' => self::EVENT,
		];
		$secret = $this->getSecret($form);
		if ($secret !== null) {
			$headers['X-Nextcloud-Forms-Signature'] = 'sha256=' . hash_hmac('sha256', $body, $secret);
		}

		$timeout = $this->configService->getResultWebhookTimeout();
		$maxBytes = Constants::RESULT_WEBHOOK_MAX_RESPONSE_BYTES;
		$start = microtime(true);
		try {
			$response = $this->clientService->newClient()->post($url, [
				'body' => $body,
				'headers' => $headers,
				'timeout' => $timeout,
				'connect_timeout' => $timeout,
				// Redirects could lead to a host outside the allowlist
				'allow_redirects' => false,
				'http_errors' => false,
				'progress' => static function ($downloadTotal, int $downloaded) use ($maxBytes): void {
					if ($downloaded > $maxBytes) {
						throw new \LengthException('Response too large');
					}
				},
			]);
		} catch (LocalServerException) {
			throw new ResultWebhookException($this->l10n->t('The webhook host is a local address, which is not allowed on this server.'));
		} catch (\Throwable $e) {
			if (self::isTooLarge($e)) {
				throw new ResultWebhookException($this->l10n->t('The webhook answer is too large.'));
			}
			if (str_contains(strtolower($e->getMessage()), 'timed out')) {
				throw new ResultWebhookException($this->l10n->n('The webhook did not answer within %n second.', 'The webhook did not answer within %n seconds.', $timeout));
			}
			throw new ResultWebhookException($this->l10n->t('Could not connect to the webhook.'), 0, $e);
		}

		$status = $response->getStatusCode();
		$this->logger->debug('Result webhook of form {formId} answered with HTTP status {status} in {durationMs} ms', [
			'formId' => $form->getId(),
			'submissionId' => $submissionId,
			'host' => self::hostOf($url),
			'status' => $status,
			'durationMs' => (int)round((microtime(true) - $start) * 1000),
		]);
		if ($status < 200 || $status > 299) {
			throw new ResultWebhookException($this->l10n->t('The webhook answered with HTTP status %d.', [$status]));
		}

		$responseBody = $response->getBody();
		if (!is_string($responseBody) || strlen($responseBody) > $maxBytes) {
			throw new ResultWebhookException($this->l10n->t('The webhook answer is too large.'));
		}

		return [
			// 202 Accepted: the flow took the submission and goes on processing it on its own
			'resultStatus' => $status === 202 ? Constants::RESULT_STATUS_STARTED : Constants::RESULT_STATUS_PROCESSED,
			'resultMessage' => $this->parseMessage($responseBody),
		];
	}

	/**
	 * The optional Markdown of a webhook answer: an empty body or a JSON object without
	 * `markdown` (or with null or an empty string) means no message.
	 *
	 * @throws ResultWebhookException
	 */
	private function parseMessage(string $body): ?string {
		if (trim($body) === '') {
			return null;
		}

		try {
			$data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new ResultWebhookException($this->l10n->t('The webhook answer is not valid JSON.'));
		}
		if (!is_array($data) || (array_is_list($data) && $data !== [])) {
			throw new ResultWebhookException($this->l10n->t('The webhook answer is not a JSON object.'));
		}

		$markdown = $data['markdown'] ?? null;
		if ($markdown === null) {
			return null;
		}
		if (!is_string($markdown)) {
			throw new ResultWebhookException($this->l10n->t('The "markdown" of the webhook answer is not a string.'));
		}

		$markdown = trim($markdown);
		if (strlen($markdown) > Constants::RESULT_WEBHOOK_MAX_MESSAGE_BYTES) {
			throw new ResultWebhookException($this->l10n->t('The "markdown" of the webhook answer is longer than %d bytes.', [Constants::RESULT_WEBHOOK_MAX_MESSAGE_BYTES]));
		}

		return $markdown === '' ? null : $markdown;
	}

	private function getSecret(Form $form): ?string {
		$encrypted = $form->getResultWebhookSecret();
		if ($encrypted === null || $encrypted === '') {
			return null;
		}
		try {
			return $this->crypto->decrypt($encrypted);
		} catch (\Exception) {
			// Sending unsigned would let a verifying receiver fail anyway, so stop here.
			throw new ResultWebhookException($this->l10n->t('The webhook secret could not be decrypted. Please set it again.'));
		}
	}

	private static function isValidHost(string $host): bool {
		if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
			return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
		}
		return filter_var($host, FILTER_VALIDATE_IP) !== false
			|| filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
	}

	/**
	 * Host of a webhook URL for logs, whose path and query can contain tokens
	 */
	private static function hostOf(?string $url): ?string {
		$host = parse_url((string)$url, PHP_URL_HOST);
		return is_string($host) ? $host : null;
	}

	/**
	 * Message of the underlying error (e.g. the curl error), with URLs reduced to their host
	 */
	private static function describeCause(\Throwable $e): ?string {
		$cause = $e->getPrevious();
		if ($cause === null) {
			return null;
		}
		return preg_replace_callback(
			'#https?://[^\s"\'<>]+#i',
			static fn (array $match): string => self::hostOf($match[0]) ?? '[URL]',
			$cause->getMessage(),
		);
	}

	private static function isTooLarge(\Throwable $e): bool {
		for ($current = $e; $current !== null; $current = $current->getPrevious()) {
			if ($current instanceof \LengthException) {
				return true;
			}
		}
		return false;
	}
}
