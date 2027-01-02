<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Integration\Service;

use OCA\Forms\BackgroundJob\DeleteQuestionFoldersJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\Answer;
use OCA\Forms\Db\AnswerMapper;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Db\Submission;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Exception\InvalidFormFileException;
use OCA\Forms\Service\FormFileService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\FormUpdateService;
use OCA\Forms\Tests\Integration\IntegrationBase;
use OCP\AppFramework\Http;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IUserManager;

/**
 * @group DB
 */
class FormUpdateServiceTest extends IntegrationBase {
	private const USER = 'form_update_user';
	private const OTHER_USER = 'form_update_other';

	protected array $users = [self::USER => 'Form update user', self::OTHER_USER => 'Other user'];

	private FormUpdateService $formUpdateService;
	private FormFileService $formFileService;
	private FormMapper $formMapper;
	private QuestionMapper $questionMapper;
	private AnswerMapper $answerMapper;
	private SubmissionMapper $submissionMapper;
	private IJobList $jobList;
	private Form $form;

	public function setUp(): void {
		parent::setUp();

		$this->formUpdateService = \OCP\Server::get(FormUpdateService::class);
		$this->formFileService = \OCP\Server::get(FormFileService::class);
		$this->formMapper = \OCP\Server::get(FormMapper::class);
		$this->questionMapper = \OCP\Server::get(QuestionMapper::class);
		$this->answerMapper = \OCP\Server::get(AnswerMapper::class);
		$this->submissionMapper = \OCP\Server::get(SubmissionMapper::class);
		$this->jobList = \OCP\Server::get(IJobList::class);
		\OCP\Server::get(IAppConfig::class)->setValueBool('forms', Constants::CONFIG_KEY_ALLOWCOMMENTS, true);
		$this->setCurrentUser(self::USER);

		$this->form = $this->formFileService->import(self::encode(self::file()), self::USER)['form'];
	}

	public function tearDown(): void {
		foreach ($this->formMapper->findAllByOwnerId(self::USER, null, true) as $form) {
			$this->formMapper->deleteForm($form);
		}
		$this->jobList->remove(DeleteQuestionFoldersJob::class);

		parent::tearDown();
	}

	private function setCurrentUser(string $userId): void {
		$formsService = self::copyWith(\OCP\Server::get(FormsService::class), 'currentUser', \OCP\Server::get(IUserManager::class)->get($userId));
		$this->formUpdateService = self::copyWith($this->formUpdateService, 'formsService', $formsService);
	}

	/**
	 * @template T of object
	 * @param T $service
	 * @return T the service with another value for one property
	 */
	private static function copyWith(object $service, string $name, mixed $value): object {
		$class = new \ReflectionClass($service);
		$copy = $class->newInstanceWithoutConstructor();
		foreach ($class->getProperties() as $property) {
			if ($property->isInitialized($service)) {
				$property->setValue($copy, $property->getName() === $name ? $value : $property->getValue($service));
			}
		}
		return $copy;
	}

	private static function id(int $question, int $option = 0): string {
		return sprintf('01936b7e-0000-7000-8%03d-%012d', $option, $question);
	}

	private static function option(int $question, int $option, string $optionType = 'choice'): array {
		return ['correlationId' => self::id($question, $option), 'text' => 'Option ' . $option, 'name' => 'option_' . $option, 'optionType' => $optionType, 'media' => null];
	}

	private static function question(int $number, string $type, array $extraSettings = [], array $options = []): array {
		return [
			'correlationId' => self::id($number),
			'type' => $type,
			'isRequired' => false,
			'text' => 'Question ' . $number,
			'name' => 'question_' . $number,
			'description' => '',
			'extraSettings' => $extraSettings,
			'options' => $options,
		];
	}

	private static function file(): array {
		return [
			'title' => 'Pets',
			'description' => 'About pets',
			'isAnonymous' => false,
			'submitMultiple' => true,
			'allowEditSubmissions' => false,
			'showExpiration' => false,
			'submissionMessage' => 'Thanks',
			'maxSubmissions' => null,
			'allowComments' => false,
			'shuffleQuestions' => false,
			'showProgressBar' => false,
			'headerImage' => null,
			'color' => '#123abc',
			'questions' => [
				self::question(1, 'short', ['validationType' => 'email']),
				self::question(2, 'multiple_unique', ['goTo' => [['option' => self::id(2, 1), 'target' => self::id(4)]]], [self::option(2, 1), self::option(2, 2), self::option(2, 3)]),
				self::question(3, 'grid', ['questionType' => 'radio'], [self::option(3, 1, 'row'), self::option(3, 2, 'column')]),
				self::question(4, 'file', ['maxAllowedFilesCount' => 2]),
			],
		];
	}

	private static function encode(array $file): string {
		foreach ($file['questions'] as $index => $question) {
			if (isset($question['extraSettings'])) {
				$file['questions'][$index]['extraSettings'] = (object)$question['extraSettings'];
			}
		}
		return json_encode(['formatVersion' => '1.0', 'form' => $file], JSON_THROW_ON_ERROR);
	}

	private function reload(): Form {
		return $this->form = $this->formMapper->findById($this->form->getId());
	}

	private function export(): string {
		return $this->formFileService->export($this->reload(), self::USER);
	}

	private function preview(array|string $file): array {
		return $this->formUpdateService->preview($this->reload(), is_string($file) ? $file : self::encode($file));
	}

	private function update(array|string $file): array {
		$content = is_string($file) ? $file : self::encode($file);
		$preview = $this->preview($content);
		$result = $this->formUpdateService->apply($this->reload(), $content, $preview['fingerprint'], true);
		$this->assertSame(Http::STATUS_OK, $result['status']);
		$withoutNewIds = static fn (array $update): array => array_map(static fn (array $element): array => $element['id'] === null ? array_diff_key($element, ['correlationId' => true]) : $element, $update['elements']);
		$this->assertSame($withoutNewIds($preview), $withoutNewIds($result['update']));
		$this->assertSame(array_diff_key($preview, ['elements' => true]), array_diff_key($result['update'], ['elements' => true]));
		return $result['update'];
	}

	/**
	 * @param array<string, string> $texts the answers by the text of their question
	 */
	private function submit(array $texts): int {
		$submission = new Submission();
		$submission->setFormId($this->form->getId());
		$submission->setUserId(self::USER);
		$submission->setTimestamp(time());
		$this->submissionMapper->insert($submission);
		foreach ($this->questionMapper->findByForm($this->form->getId()) as $question) {
			if (isset($texts[$question->getText()])) {
				$answer = new Answer();
				$answer->setSubmissionId($submission->getId());
				$answer->setQuestionId($question->getId());
				$answer->setText($texts[$question->getText()]);
				$this->answerMapper->insert($answer);
			}
		}
		return $submission->getId();
	}

	/**
	 * @return array<string, string> the actions by the text of the element
	 */
	private static function actions(array $update): array {
		return array_map(static fn (array $actions): string => implode(' ', $actions), array_column($update['elements'], 'actions', 'text'));
	}

	public function testUpdateWithOwnExportChangesNothing(): void {
		$file = self::file();
		unset($file['questions'][2]['extraSettings']['questionType']);
		$before = $this->export();
		foreach ([$before, self::encode($file)] as $content) {
			$update = $this->update($content);
			$this->assertSame([], $update['elements']);
			$this->assertSame([], $update['settings']);
			$this->assertSame([], $update['warnings']);
			$this->assertSame([], $update['droppedKeys']);
			$this->assertFalse($update['needsConfirmation']);
		}
		$this->assertSame($before, $this->export());
	}

	public function testUpdateAddsChangesAndMovesElements(): void {
		$ids = array_map(static fn ($question): int => $question->getId(), $this->questionMapper->findByForm($this->form->getId()));
		$file = self::file();
		$file['questions'] = [$file['questions'][3], ...array_slice($file['questions'], 0, 3), self::question(5, 'long'), ['type' => 'short', 'text' => 'By hand']];
		$file['questions'][1]['isRequired'] = true;
		$file['questions'][2]['extraSettings'] = [];
		$file['questions'][2]['options'] = [self::option(2, 3), ['text' => 'New'] + self::option(2, 1), self::option(2, 2), ['text' => 'Without ID']];

		$update = $this->update($file);

		$this->assertSame([
			'Question 4' => 'moved',
			'Question 1' => 'changed',
			'Question 2' => 'changed',
			'Option 3' => 'moved',
			'New' => 'changed',
			'Without ID' => 'added',
			'Question 5' => 'added',
			'By hand' => 'added',
		], self::actions($update));
		$this->assertFalse($update['needsConfirmation']);

		$exported = json_decode($this->export(), true)['form']['questions'];
		$this->assertSame(['Question 4', 'Question 1', 'Question 2', 'Question 3', 'Question 5', 'By hand'], array_column($exported, 'text'));
		$this->assertSame(['Option 3', 'New', 'Option 2', 'Without ID'], array_column($exported[2]['options'], 'text'));
		$this->assertSame(self::id(5), $exported[4]['correlationId']);
		$this->assertSame([$ids[3], $ids[0], $ids[1], $ids[2]], array_slice(array_map(static fn ($question): int => $question->getId(), $this->questionMapper->findByForm($this->form->getId())), 0, 4));
	}

	public function testRowsAndColumnsHaveSeparateOrders(): void {
		$file = self::file();
		$file['questions'][2]['options'] = [self::option(3, 2, 'column'), self::option(3, 1, 'row')];
		$this->assertSame([], $this->preview($file)['elements']);

		$file['questions'][2]['options'][] = self::option(3, 3, 'row');
		$this->update($file);
		$file['questions'][2]['options'] = [self::option(3, 3, 'row'), self::option(3, 1, 'row'), self::option(3, 2, 'column')];
		$this->assertCount(1, $this->preview($file)['elements']);
	}

	public function testRemovedQuestionIsRestoredWithItsAnswers(): void {
		$submissionId = $this->submit(['Question 1' => 'a@example.org', 'Question 4' => 'cat.png']);
		$backup = $this->export();
		$file = self::file();
		$file['questions'] = [$file['questions'][1], $file['questions'][2]];

		$update = $this->update($file);

		$this->assertSame(['Question 2' => 'changed', 'Question 1' => 'removed', 'Question 4' => 'removed'], self::actions($update));
		$this->assertSame([1, 1], array_column($update['elements'], 'answerCount'));
		$this->assertTrue($update['needsConfirmation']);
		$this->assertSame(['Question 2'], $update['removedJumps']);
		$this->assertCount(2, $this->questionMapper->findByForm($this->form->getId()));
		$this->assertCount(1, iterator_to_array($this->jobList->getJobsIterator(DeleteQuestionFoldersJob::class, null, 0)));

		$update = $this->update($backup);

		$this->assertSame(['Question 1' => 'restored', 'Question 2' => 'changed', 'Question 4' => 'restored'], self::actions($update));
		$this->assertFalse($update['needsConfirmation']);
		$this->assertSame($backup, $this->export());
		$activeIds = array_map(static fn ($question): int => $question->getId(), $this->questionMapper->findByForm($this->form->getId()));
		foreach ($this->answerMapper->findBySubmission($submissionId) as $answer) {
			$this->assertContains($answer->getQuestionId(), $activeIds);
		}
	}

	public function testRemovedOptionsNeedConfirmationOnlyWithAnswers(): void {
		$file = self::file();
		array_pop($file['questions'][1]['options']);
		$this->assertFalse($this->preview($file)['needsConfirmation']);

		$this->submit(['Question 2' => 'Option 1']);

		$preview = $this->preview($file);
		$this->assertTrue($preview['needsConfirmation']);
		$this->assertSame(['removed'], $preview['elements'][0]['actions']);
		$this->assertSame('option', $preview['elements'][0]['element']);
		$this->assertSame(self::id(2), $preview['elements'][0]['questionCorrelationId']);
		$this->assertSame('multiple_unique', $preview['elements'][0]['questionType']);
		$this->assertTrue($preview['elements'][0]['hasAnswers']);
	}

	public function testOptionMovesToAnotherQuestion(): void {
		$file = self::file();
		$file['questions'][] = self::question(5, 'dropdown', [], [array_pop($file['questions'][1]['options'])]);

		$update = $this->update($file);

		$this->assertSame(['Option 3' => 'removed', 'Question 5' => 'added'], self::actions($update));
		$exported = json_decode($this->export(), true)['form']['questions'];
		$this->assertSame(self::id(2, 3), $exported[4]['options'][0]['correlationId']);
		$this->assertCount(2, $exported[1]['options']);
	}

	public function testSettingsInTheFileAreApplied(): void {
		$this->form->setConfirmationEmailEnabled(true);
		$this->form->setConfirmationEmailSubject('Received');
		$this->form->setExpires(1900000000);
		$this->form->setConfirmationEmailQuestionId($this->questionMapper->findByForm($this->form->getId())[0]->getId());
		$this->formMapper->update($this->form);
		$this->submit(['Question 1' => 'a@example.org']);
		$file = ['questions' => self::file()['questions'], 'title' => 'Dogs', 'isAnonymous' => true, 'maxSubmissions' => 1, 'color' => '#654321',
			'confirmationEmailSubject' => 'Other', 'expires' => 0, 'labels' => ['Team']];
		$file['questions'][0]['extraSettings'] = [];

		$update = $this->update($file);

		$this->assertEqualsCanonicalizing(['title', 'description', 'isAnonymous', 'submitMultiple', 'maxSubmissions', 'submissionMessage', 'color'], $update['settings']);
		$this->assertSame(['anonymousEnabled', 'maxSubmissionsReached', 'confirmationRecipientRemoved'], $update['warnings']);
		$form = $this->reload();
		$this->assertSame('Dogs', $form->getTitle());
		$this->assertSame('', (string)$form->getDescription());
		$this->assertFalse((bool)$form->getSubmitMultiple());
		$this->assertTrue((bool)$form->getIsAnonymous());
		$this->assertSame('#654321', $form->getColor());
		$this->assertSame('Received', $form->getConfirmationEmailSubject());
		$this->assertTrue($form->getConfirmationEmailEnabled());
		$this->assertNull($form->getConfirmationEmailQuestionId());
		$this->assertSame(1900000000, $form->getExpires());
	}

	public function testEmptyDescriptionStoredAsNullIsUnchanged(): void {
		$this->form->setDescription(null);
		$this->formMapper->update($this->form);
		$file = self::file();
		$file['description'] = '';

		$this->assertNotContains('description', $this->preview($file)['settings']);
	}

	public function testUnusableValuesKeepTheCurrentOnes(): void {
		\OCP\Server::get(IAppConfig::class)->setValueBool('forms', Constants::CONFIG_KEY_ALLOWCOMMENTS, false);
		$file = self::file();
		$file['allowComments'] = true;
		$file['headerImage'] = ['library' => 'missing.jpg'];
		$file['questions'][0]['extraSettings']['media'] = ['url' => 'https://example.org/cat.png', 'type' => 'image'];

		$update = $this->update($file);

		$this->assertEqualsCanonicalizing(['form.allowComments', 'form.headerImage', 'form.questions.extraSettings.media'], $update['droppedKeys']);
		$this->assertSame([], $update['settings']);
		$this->assertSame([], $update['elements']);

		$file['questions'][0]['extraSettings']['media'] = ['url' => 'https://vimeo.com/76979871', 'type' => 'video'];
		$this->assertSame(['Question 1' => 'changed'], self::actions($this->update($file)));
	}

	public function testApplyNeedsTheFingerprintAndTheConfirmation(): void {
		$file = self::file();
		$file['questions'] = [$file['questions'][0]];
		$content = self::encode($file);
		$before = $this->export();
		$fingerprint = $this->preview($content)['fingerprint'];

		$this->assertSame(Http::STATUS_CONFLICT, $this->formUpdateService->apply($this->reload(), $content, null, true)['status']);
		$this->assertSame(Http::STATUS_PRECONDITION_FAILED, $this->formUpdateService->apply($this->reload(), $content, $fingerprint, false)['status']);
		$this->assertSame($before, $this->export());

		$this->submit(['Question 1' => 'a@example.org']);
		$this->reload()->setLockedBy(self::USER);
		$this->formMapper->update($this->form);
		$this->assertSame($fingerprint, $this->preview($content)['fingerprint']);

		$this->submit(['Question 2' => 'Option 1']);
		$result = $this->formUpdateService->apply($this->reload(), $content, $fingerprint, true);
		$this->assertSame(Http::STATUS_CONFLICT, $result['status']);
		$this->assertNotSame($fingerprint, $result['update']['fingerprint']);
		$this->assertSame($before, $this->export());

		$this->form->setTitle('Changed');
		$this->formMapper->update($this->form);
		$this->assertNotSame($result['update']['fingerprint'], $this->preview($content)['fingerprint']);
	}

	public function testAnswerCountsNeedTheResultsPermission(): void {
		$this->submit(['Question 4' => 'cat.png']);
		$file = self::file();
		array_pop($file['questions']);
		$this->setCurrentUser(self::OTHER_USER);

		$element = $this->preview($file)['elements'][1];

		$this->assertSame(['removed'], $element['actions']);
		$this->assertTrue($element['hasAnswers']);
		$this->assertArrayNotHasKey('answerCount', $element);
	}

	public function testDatetimeIsOnlyAcceptedForAnExistingQuestion(): void {
		$question = $this->questionMapper->findByForm($this->form->getId())[0];
		$question->setType(Constants::ANSWER_TYPE_DATETIME);
		$question->setExtraSettings([]);
		$this->questionMapper->update($question);
		$backup = $this->export();
		$file = json_decode($backup, true)['form'];
		array_shift($file['questions']);

		$this->update($file);
		$this->assertSame('restored', self::actions($this->update($backup))['Question 1']);
		$this->assertSame($backup, $this->export());

		$file['questions'][] = self::question(5, 'datetime');
		$this->expectException(InvalidFormFileException::class);
		$this->expectExceptionMessage('form.questions[3].type');
		$this->preview($file);
	}

	public static function dataRefusedFiles(): array {
		$set = static function (array $path, mixed $value): array {
			$file = self::file();
			$part = &$file;
			foreach ($path as $key) {
				$part = &$part[$key];
			}
			$part = $value;
			return $file;
		};
		return [
			'other type' => [$set(['questions', 0, 'type'], 'long'), 'form.questions[0]'],
			'other subtype' => [$set(['questions', 2, 'extraSettings', 'questionType'], 'checkbox'), 'form.questions[2].extraSettings.questionType'],
			'invalid correlation ID' => [$set(['questions', 0, 'correlationId'], 'x'), 'form.questions[0].correlationId'],
			'nil UUID' => [$set(['questions', 0, 'correlationId'], '00000000-0000-0000-0000-000000000000'), 'form.questions[0].correlationId'],
			'repeated correlation ID' => [$set(['questions', 1, 'options', 1, 'correlationId'], self::id(2, 1)), 'form.questions[1].options[1].correlationId'],
			'question with the ID of an option' => [$set(['questions', 1], ['correlationId' => self::id(2, 1)] + self::question(9, 'short')), 'belongs to an option'],
			'option with the ID of a question' => [$set(['questions', 0], self::question(9, 'dropdown', [], [['correlationId' => self::id(1)] + self::option(9, 1)])), 'another element'],
			'option of a removed question' => [$set(['questions', 1], self::question(9, 'dropdown', [], [self::option(2, 1)])), 'another element'],
			'row becomes a column' => [$set(['questions', 2, 'options', 0, 'optionType'], 'column'), 'form.questions[2].options'],
			'invalid name' => [$set(['questions', 0, 'name'], 'Not Valid'), 'form.questions[0].name'],
			'repeated name' => [$set(['questions', 1, 'name'], 'question_1'), 'form.questions[1].name'],
			'reserved option name' => [$set(['questions', 1, 'options', 0, 'name'], 'other'), 'form.questions[1].options[0].name'],
			'questions before the first section' => [$set(['questions', 4], self::question(5, 'section')), 'must be in a section'],
		];
	}

	/**
	 * @dataProvider dataRefusedFiles
	 */
	public function testRefusedFiles(array $file, string $message): void {
		$this->expectException(InvalidFormFileException::class);
		$this->expectExceptionMessage($message);
		$this->preview($file);
	}

	public function testAllDayOfADatePollIsFixed(): void {
		$file = self::file();
		$file['questions'][] = self::question(5, 'datepoll', [], [['text' => '1767225600'], ['text' => '1767229200']]);
		$this->update($file);
		$file = json_decode($this->export(), true)['form'];
		$file['questions'][4]['extraSettings'] = ['allDay' => true];
		$file['questions'][4]['options'] = [['text' => '2026-01-01']];

		$this->expectException(InvalidFormFileException::class);
		$this->expectExceptionMessage('allDay');
		$this->preview($file);
	}

	public function testFailureChangesNothing(): void {
		$before = $this->export();
		$file = self::file();
		array_shift($file['questions']);
		$content = self::encode($file);
		$fingerprint = $this->preview($content)['fingerprint'];
		$formMapper = $this->createMock(FormMapper::class);
		$formMapper->method('findById')->willReturnCallback(fn (int $id): Form => $this->formMapper->findById($id));
		$formMapper->method('update')->willThrowException(new \RuntimeException('Failed'));
		$service = self::copyWith($this->formUpdateService, 'formMapper', $formMapper);

		try {
			$service->apply($this->reload(), $content, $fingerprint, true);
			$this->fail('The update did not fail');
		} catch (\RuntimeException $e) {
			$this->assertSame('Failed', $e->getMessage());
		}
		$this->assertSame($before, $this->export());
	}
}
