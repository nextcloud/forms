<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\BackgroundJob\DeleteQuestionFoldersJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Service\QuestionService;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class QuestionServiceTest extends TestCase {
	private QuestionMapper&MockObject $questionMapper;
	private IJobList&MockObject $jobList;
	private QuestionService $questionService;

	public function setUp(): void {
		parent::setUp();

		$this->questionMapper = $this->createMock(QuestionMapper::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->questionService = new QuestionService($this->questionMapper, $this->jobList);
	}

	public static function dataGetChangedFixedSetting(): array {
		return [
			'nothing fixed changed' => [Constants::ANSWER_TYPE_GRID, ['questionType' => 'radio'], ['questionType' => 'radio', 'next' => 'submit'], true, null],
			'other subtype' => [Constants::ANSWER_TYPE_GRID, ['questionType' => 'radio'], ['questionType' => 'checkbox'], true, 'questionType'],
			'subtype removed' => [Constants::ANSWER_TYPE_LINEARSCALE, ['questionType' => 'star'], [], false, 'questionType'],
			'whole days of a date poll with options' => [Constants::ANSWER_TYPE_DATEPOLL, [], ['allDay' => true], true, 'allDay'],
			'times of a date poll with options' => [Constants::ANSWER_TYPE_DATEPOLL, ['allDay' => true], ['allDay' => false], true, 'allDay'],
			'whole days of a date poll without options' => [Constants::ANSWER_TYPE_DATEPOLL, [], ['allDay' => true], false, null],
			'same kind of date poll' => [Constants::ANSWER_TYPE_DATEPOLL, [], ['allDay' => false], true, null],
		];
	}

	#[DataProvider('dataGetChangedFixedSetting')]
	public function testGetChangedFixedSetting(string $type, array $stored, array $new, bool $hasOptions, ?string $expected): void {
		$this->assertSame($expected, QuestionService::getChangedFixedSetting($type, $stored, $new, static fn (): bool => $hasOptions));
	}

	public function testMarkAsDeleted(): void {
		$question = new Question();
		$question->setId(7);
		$question->setOrder(3);

		$this->questionMapper->expects($this->once())
			->method('update')
			->with($this->callback(static fn (Question $updated): bool => $updated->getId() === 7 && $updated->getOrder() === 0));

		$this->questionService->markAsDeleted($question);
	}

	public static function dataQueueFolderDeletion(): array {
		return [
			'file question' => [Constants::ANSWER_TYPE_FILE, 1],
			'other question' => [Constants::ANSWER_TYPE_SHORT, 0],
		];
	}

	#[DataProvider('dataQueueFolderDeletion')]
	public function testQueueFolderDeletion(string $type, int $jobs): void {
		$form = new Form();
		$form->setId(1);
		$form->setOwnerId('jane');
		$question = new Question();
		$question->setId(7);
		$question->setType($type);

		$this->jobList->expects($this->exactly($jobs))
			->method('add')
			->with(DeleteQuestionFoldersJob::class, ['formId' => 1, 'questionId' => 7, 'ownerId' => 'jane']);

		$this->questionService->queueFolderDeletion($form, $question);
	}
}
