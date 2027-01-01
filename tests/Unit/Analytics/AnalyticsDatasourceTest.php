<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Analytics;

use OCA\Analytics\Datasource\IDatasource;
use OCA\Forms\Analytics\AnalyticsDatasource;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\SubmissionService;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class AnalyticsDatasourceTest extends TestCase {

	private IL10N|MockObject $l10n;
	private FormMapper|MockObject $formMapper;
	private FormsService|MockObject $formsService;
	private SubmissionService|MockObject $submissionService;
	private AnalyticsDatasource $analyticsDatasource;

	public function setUp(): void {
		parent::setUp();

		if (!interface_exists(IDatasource::class)) {
			require_once __DIR__ . '/../../stubs/oca-analytics-idatasource.php';
		}

		$this->l10n = $this->createMock(IL10N::class);
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formsService = $this->createMock(FormsService::class);
		$this->submissionService = $this->createMock(SubmissionService::class);
		$circlesService = $this->createMock(CirclesService::class);
		$circlesService->method('getUserTeamIds')->with('someUser')->willReturn(['team1']);

		$this->analyticsDatasource = new AnalyticsDatasource(
			'someUser',
			$this->l10n,
			$this->formMapper,
			$this->formsService,
			$this->submissionService,
			$circlesService,
		);
	}

	public function testGetName() {
		$this->l10n
			->expects($this->any())
			->method('t')
			->willReturnCallback(fn (string $str) => $str);
		$this->assertEquals('Nextcloud Forms', $this->analyticsDatasource->getName());
	}

	public function testGetId() {
		$this->assertEquals(66, $this->analyticsDatasource->getId());
	}

	public function testGetTemplate() {
		// Mock form object
		$form = Form::fromParams(['id' => 1, 'title' => 'Sample Form']);

		// Mock findAllByOwnerId to return an array of forms
		$this->formMapper->method('findAllByOwnerId')->with('someUser', null, false, ['team1'])->willReturn([$form]);

		// Mock translation method
		$this->l10n->method('t')->will($this->returnArgument(0));

		// Call getTemplate and assert the result
		$template = $this->analyticsDatasource->getTemplate();

		$expectedTemplate = [
			['id' => 'formId', 'name' => 'Select form', 'type' => 'tf', 'placeholder' => '1-Sample Form/'],
			['id' => 'timestamp', 'name' => 'Timestamp of data load', 'placeholder' => 'false-No/true-Yes', 'type' => 'tf']
		];

		$this->assertEquals($expectedTemplate, $template);
	}

	public function testReadData() {
		// Mock questions
		$questions = [
			['id' => 1, 'text' => 'Question 1'],
			['id' => 2, 'text' => 'Question 2']
		];
		$this->formsService->method('getQuestions')->willReturn($questions);

		// Mock submissions
		$submissions = [
			['answers' => [
				['questionId' => 1, 'text' => 'Answer 1'],
				['questionId' => 2, 'text' => 'Answer 2']
			]],
			['answers' => [
				['questionId' => 1, 'text' => 'Answer 1']
			]]
		];
		$this->submissionService->method('getSubmissions')->willReturn($submissions);

		// Mock translation method
		$this->l10n->method('t')->will($this->returnArgument(0));

		// Define options
		$options = ['formId' => 123];

		// Call readData and assert the result
		$data = $this->analyticsDatasource->readData($options);

		$expectedData = [
			'header' => ['Question', 'Answer', 'Count'],
			'dimensions' => ['Question', 'Answer'],
			'data' => [
				['Question 1', 'Answer 1', 2],
				['Question 2', 'Answer 2', 1]
			],
			'error' => 0
		];

		$this->assertEquals($expectedData, $data);
	}

	public function testReadDataWithoutAnswers(): void {
		$this->formsService->method('getQuestions')->willReturn([['id' => 1, 'text' => 'Question 1']]);
		$this->submissionService->method('getSubmissions')->willReturn([]);
		$this->l10n->method('t')->willReturnArgument(0);

		$this->assertSame([], $this->analyticsDatasource->readData(['formId' => 123])['data']);
	}

	public function testReadDataSkipsAnswersOfDeletedQuestions(): void {
		$this->formsService->method('getQuestions')->willReturn([['id' => 1, 'text' => 'Question 1']]);
		$this->submissionService->method('getSubmissions')->willReturn([
			['answers' => [
				['questionId' => 1, 'text' => 'Answer 1'],
				['questionId' => 2, 'text' => 'Answer of a deleted question'],
			]],
		]);
		$this->l10n->method('t')->willReturnArgument(0);

		$this->assertSame([['Question 1', 'Answer 1', 1]], $this->analyticsDatasource->readData(['formId' => 123])['data']);
	}

	public function testReadDataKeepsSeparatorsAndQuestionsWithTheSameTitle(): void {
		$this->formsService->method('getQuestions')->willReturn([
			['id' => 1, 'text' => 'Pick A|B'],
			['id' => 2, 'text' => 'Comment'],
			['id' => 3, 'text' => 'Comment'],
		]);
		$this->submissionService->method('getSubmissions')->willReturn([
			['answers' => [
				['questionId' => 1, 'text' => 'a|b'],
				['questionId' => 2, 'text' => '5'],
				['questionId' => 3, 'text' => '5'],
			]],
		]);
		$this->l10n->method('t')->willReturnArgument(0);

		$this->assertSame([
			['Comment', '5', 1],
			['Comment', '5', 1],
			['Pick A|B', 'a|b', 1],
		], $this->analyticsDatasource->readData(['formId' => 123])['data']);
	}
}
