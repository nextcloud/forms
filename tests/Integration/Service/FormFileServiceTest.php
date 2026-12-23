<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Integration\Service;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormLabelMapper;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\LabelMapper;
use OCA\Forms\Exception\InvalidFormFileException;
use OCA\Forms\Service\FormFileService;
use OCA\Forms\Tests\Integration\IntegrationBase;
use OCP\IAppConfig;

/**
 * @group DB
 */
class FormFileServiceTest extends IntegrationBase {
	private const USER = 'form_file_user';

	protected array $users = [self::USER => 'Form file user'];

	private FormFileService $formFileService;
	private FormMapper $formMapper;

	public function setUp(): void {
		parent::setUp();

		$this->formFileService = \OCP\Server::get(FormFileService::class);
		$this->formMapper = \OCP\Server::get(FormMapper::class);
		\OCP\Server::get(IAppConfig::class)->setValueBool('forms', Constants::CONFIG_KEY_ALLOWCOMMENTS, true);
		\OCP\Server::get(IAppConfig::class)->setValueBool('forms', Constants::CONFIG_KEY_ALLOWCONFIRMATIONEMAIL, true);
	}

	public function tearDown(): void {
		foreach ($this->formMapper->findAllByOwnerId(self::USER, null, true) as $form) {
			$this->formMapper->deleteForm($form);
		}
		\OCP\Server::get(FormLabelMapper::class)->deleteByUser(self::USER);
		\OCP\Server::get(LabelMapper::class)->deleteByUser(self::USER);
		\OCP\Server::get(IAppConfig::class)->deleteKey('forms', Constants::CONFIG_KEY_ALLOWCONFIRMATIONEMAIL);

		parent::tearDown();
	}

	private static function id(int $question, int $option = 0): string {
		return sprintf('01936b7e-0000-7000-8%03d-%012d', $option, $question);
	}

	/**
	 * A form with every question type that can be created, in the exact form of an export
	 */
	private static function form(): array {
		$extraSettings = [
			'section' => [],
			'short' => ['validationType' => 'email'],
			'long' => ['lengthMin' => 2, 'lengthMax' => 200],
			'multiple' => ['allowOtherAnswer' => true, 'optionsLimitMax' => 2, 'media' => ['url' => 'https://vimeo.com/76979871', 'alt' => 'A film', 'type' => 'video']],
			'multiple_unique' => ['goTo' => [['option' => self::id(5, 1), 'target' => self::id(7)], ['option' => self::id(5, 2), 'target' => 'submit']]],
			'dropdown' => ['shuffleOptions' => true],
			'date' => ['dateRange' => true, 'next' => self::id(9)],
			'time' => ['timeMin' => '08:00'],
			'file' => ['allowedFileTypes' => ['image'], 'maxAllowedFilesCount' => 2],
			'linearscale' => ['optionsLowest' => 0, 'optionsHighest' => 10, 'questionType' => 'promoter'],
			'color' => ['hidden' => true],
			'content' => [],
			'grid' => ['questionType' => 'radio'],
			'ranking' => [],
			'datepoll' => ['allowMaybe' => true, 'timeZone' => 'Europe/Berlin', 'yesLimitPerSlot' => 3],
		];
		$questions = [];
		foreach ($extraSettings as $type => $settings) {
			$number = count($questions) + 1;
			$options = [];
			foreach (isset(Constants::OPTION_TYPES_PER_ANSWER_TYPE[$type]) ? [1, 2, 3] : [] as $option) {
				$options[] = [
					'correlationId' => self::id($number, $option),
					'text' => $type === 'datepoll' ? (string)(1767225600 + $option * 3600) : 'Option ' . $option,
					'name' => $type === 'datepoll' ? '' : 'option_' . $option,
					'optionType' => $type === 'grid' ? ['row', 'column', 'row'][$option - 1] : 'choice',
					'media' => $type === 'multiple' && $option === 2 ? ['url' => 'https://example.org/cat.png', 'alt' => 'A cat', 'type' => null] : null,
				];
			}
			$questions[] = [
				'correlationId' => self::id($number),
				'type' => $type,
				'isRequired' => $number % 2 === 0,
				'text' => 'Question ' . $number,
				'name' => 'question_' . $number,
				'description' => 'Description ' . $number,
				'extraSettings' => $settings,
				'options' => $options,
			];
		}

		return [
			'title' => 'Every question type',
			'description' => 'Ünïcode & "quotes"',
			'isAnonymous' => true,
			'submitMultiple' => true,
			'allowEditSubmissions' => true,
			'showExpiration' => true,
			'submissionMessage' => 'Thank you!',
			'maxSubmissions' => 12,
			'allowComments' => true,
			'shuffleQuestions' => false,
			'showProgressBar' => true,
			'headerImage' => null,
			'color' => '#123abc',
			'confirmationEmailEnabled' => true,
			'confirmationEmailSubject' => 'Received',
			'confirmationEmailBody' => 'Hello',
			'confirmationEmailQuestion' => self::id(2),
			'opens' => 1800000000,
			'expires' => 1900000000,
			'access' => ['permitAllUsers' => true, 'showToAllUsers' => true],
			'labels' => ['Events', 'Team'],
			'questions' => $questions,
		];
	}

	private function import(array $form, bool $parts = true): array {
		return $this->formFileService->import(json_encode(['formatVersion' => '1.0', 'form' => $form], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), self::USER, $parts, $parts, $parts);
	}

	private function export(Form $form, bool $parts = true): array {
		return json_decode($this->formFileService->export($this->formMapper->findById($form->getId()), self::USER, $parts, $parts, $parts), true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * PHP cannot tell an empty list from an empty object, so the schema needs the settings as an object
	 */
	private static function withObjectSettings(array $form): array {
		foreach ($form['questions'] as $index => $question) {
			$form['questions'][$index]['extraSettings'] = (object)$question['extraSettings'];
		}
		return $form;
	}

	public function testImportedFormExportsTheSameFile(): void {
		$imported = $this->import(self::withObjectSettings(self::form()));

		$this->assertSame([], $imported['droppedKeys']);
		$this->assertSame([], $imported['skippedLabels']);
		$this->assertSame(self::USER, $imported['form']->getOwnerId());
		$this->assertSame(Constants::FORM_STATE_ACTIVE, $imported['form']->getState());
		$this->assertEquals(self::form(), $this->export($imported['form'])['form']);
	}

	public function testExportWithoutOptionalPartsCanBeImported(): void {
		$first = $this->import(self::withObjectSettings(self::form()))['form'];
		$file = $this->formFileService->export($first, self::USER);

		$second = $this->formFileService->import($file, self::USER, true, true, true)['form'];

		$this->assertSame('Every question type (2)', $second->getTitle());
		$expected = array_diff_key(self::form(), array_flip(['confirmationEmailEnabled', 'confirmationEmailSubject', 'confirmationEmailBody', 'confirmationEmailQuestion', 'opens', 'expires', 'access', 'labels']));
		$this->assertEquals(['title' => 'Every question type (2)'] + $expected, $this->export($second, false)['form']);
		$this->assertFalse($second->getAccess()['permitAllUsers']);
		$this->assertFalse((bool)$second->getConfirmationEmailEnabled());
	}

	public function testRefusedFileCreatesNothing(): void {
		$form = self::withObjectSettings(self::form());
		$form['questions'][14]['options'][2]['text'] = 'tomorrow';

		try {
			$this->import($form);
			$this->fail('The file was accepted');
		} catch (InvalidFormFileException) {
			$this->assertSame([], $this->formMapper->findAllByOwnerId(self::USER, null, true));
		}
	}
}
