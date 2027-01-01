<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Option;
use OCA\Forms\Db\OptionMapper;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Service\FormColorService;
use OCA\Forms\Service\FormSerializer;
use OCA\Forms\Service\FormsService;
use OCA\Forms\Service\MediaService;
use OCA\Forms\Tests\Unit\CorrelationIdsTrait;
use OCP\AppFramework\Db\Entity;
use OCP\IDBConnection;
use OCP\Security\Bruteforce\MaxDelayReached;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class FormSerializerTest extends TestCase {
	use CorrelationIdsTrait;

	private FormMapper&MockObject $formMapper;
	private FormsService&MockObject $formsService;
	private MediaService&MockObject $mediaService;
	private FormColorService&MockObject $formColorService;
	private IDBConnection&MockObject $db;
	private QuestionMapper&MockObject $questionMapper;
	private OptionMapper&MockObject $optionMapper;
	private FormSerializer $formSerializer;

	/** @var list<Entity> the inserted questions and options in their order */
	private array $inserted = [];

	public function setUp(): void {
		parent::setUp();

		$insert = function (Entity $entity): Entity {
			$entity->setId(100 + count($this->inserted));
			$this->inserted[] = $entity;
			return $entity;
		};
		$this->formMapper = $this->createMock(FormMapper::class);
		$this->formMapper->method('insert')->willReturnCallback(function (Form $form): Form {
			$form->setId(7);
			return $form;
		});
		$this->questionMapper = $this->createMock(QuestionMapper::class);
		$this->questionMapper->method('insert')->willReturnCallback($insert);
		$this->optionMapper = $this->createMock(OptionMapper::class);
		$this->optionMapper->method('insert')->willReturnCallback($insert);
		$this->formsService = $this->createMock(FormsService::class);
		$this->formsService->method('generateFormHash')->willReturn('abcdefg');
		$this->mediaService = $this->createMock(MediaService::class);
		$this->mediaService->method('withDetectedType')->willReturnArgument(0);
		$this->formColorService = $this->createMock(FormColorService::class);

		$this->db = $this->createMock(IDBConnection::class);

		$this->createSerializer();
	}

	private function createSerializer(): void {
		$this->formSerializer = new FormSerializer($this->formMapper, $this->questionMapper, $this->optionMapper, $this->formsService, $this->mediaService, $this->formColorService, $this->db);
	}

	private static function formData(array $formData = []): array {
		return $formData + [
			'title' => 'Survey',
			'description' => 'About pets',
			'access' => ['permitAllUsers' => false, 'showToAllUsers' => false],
			'expires' => 0,
			'isAnonymous' => true,
			'submitMultiple' => false,
			'allowEditSubmissions' => false,
			'showExpiration' => false,
			'questions' => [],
		];
	}

	public function testSerializeLeavesOutWhatBelongsToTheStoredForm(): void {
		$form = Form::fromParams(['id' => 7, 'hash' => 'abcdefg', 'ownerId' => 'someUser', 'teamId' => 'team1', 'title' => 'Survey', 'access' => ['permitAllUsers' => true, 'showToAllUsers' => false]]);
		$this->formsService->expects($this->once())->method('getQuestions')->with(7)->willReturn([
			['id' => 14, 'correlationId' => self::q(14), 'formId' => 7, 'isRequired' => true, 'text' => 'Pet?', 'options' => [
				['id' => 35, 'correlationId' => self::o(35), 'questionId' => 14, 'text' => 'Cat'],
			]],
			['id' => 15, 'correlationId' => self::q(15), 'formId' => 7, 'isRequired' => true, 'text' => 'Name?', 'options' => []],
		]);
		$this->questionMapper->method('findByForm')->with(7)->willReturn([
			Question::fromParams(['id' => 14, 'isRequired' => false]),
			Question::fromParams(['id' => 15, 'isRequired' => true]),
		]);

		$formData = $this->formSerializer->serialize($form);

		$this->assertSame([], array_intersect(['id', 'hash', 'ownerId', 'teamId'], array_keys($formData)));
		$this->assertSame('Survey', $formData['title']);
		$this->assertSame(['permitAllUsers' => true, 'showToAllUsers' => false], $formData['access']);
		$this->assertSame([
			['id' => 14, 'correlationId' => self::q(14), 'isRequired' => false, 'text' => 'Pet?', 'options' => [
				['id' => 35, 'correlationId' => self::o(35), 'text' => 'Cat'],
			]],
			['id' => 15, 'correlationId' => self::q(15), 'isRequired' => true, 'text' => 'Name?', 'options' => []],
		], $formData['questions']);
	}

	public function testDeserializeReturnsTheIdsOfTheInsertedElements(): void {
		$imported = $this->formSerializer->deserialize(self::formData([
			'confirmationEmailQuestionId' => 15,
			'questions' => [
				['id' => 14, 'correlationId' => self::q(14), 'order' => 1, 'type' => 'multiple', 'isRequired' => false, 'text' => 'Pets?', 'description' => '', 'extraSettings' => [], 'options' => [
					['id' => 35, 'correlationId' => self::o(35), 'text' => 'Cat'],
					['id' => 36, 'correlationId' => self::o(36), 'text' => 'Cat'],
				]],
				['id' => 15, 'correlationId' => self::q(15), 'order' => 2, 'type' => 'short', 'isRequired' => true, 'text' => 'Email?', 'description' => '', 'extraSettings' => ['validationType' => 'email'], 'options' => []],
				['id' => 16, 'correlationId' => self::q(16), 'order' => 3, 'type' => 'ranking', 'isRequired' => false, 'text' => 'Order?', 'description' => '', 'extraSettings' => [], 'options' => [
					['id' => 37, 'correlationId' => self::o(37), 'text' => 'First'],
				]],
			],
		]), 'newOwner');

		$this->assertSame(7, $imported->form->getId());
		$this->assertSame('newOwner', $imported->form->getOwnerId());
		$this->assertSame('abcdefg', $imported->form->getHash());
		$this->assertSame(103, $imported->form->getConfirmationEmailQuestionId());
		$this->assertSame([14 => 100, 15 => 103, 16 => 104], $imported->questionIds);
		$this->assertSame([35 => 101, 36 => 102, 37 => 105], $imported->optionIds);
		$this->assertSame([100 => ['Cat' => 101]], $imported->optionIdsByText);
		$this->assertSame([100 => [self::o(35) => 101, self::o(36) => 102]], $imported->optionIdsByCorrelationId);
		$this->assertSame([], $imported->ignored);
	}

	public function testDeserializeLooksUpMediaBeforeStoringAndLeavesOutTheRestAtTheLimit(): void {
		$lookups = 0;
		$mediaService = $this->createMock(MediaService::class);
		$mediaService->method('withDetectedType')->willReturnCallback(function (array $settings) use (&$lookups): array {
			$this->assertSame([], $this->inserted);
			if (++$lookups > 1) {
				throw new MaxDelayReached();
			}
			return ['media' => ['type' => 'image'] + $settings['media']];
		});
		$this->db->expects($this->once())->method('beginTransaction')->willReturnCallback(function () use (&$lookups): void {
			$this->assertSame(3, $lookups);
		});
		$this->mediaService = $mediaService;
		$this->createSerializer();
		$media = ['url' => 'https://cloud.example.com/s/a'];
		$question = ['order' => 1, 'isRequired' => false, 'text' => 'Q', 'description' => ''];

		$imported = $this->formSerializer->deserialize(self::formData(['questions' => [
			$question + ['id' => 1, 'type' => 'short', 'extraSettings' => ['media' => $media], 'options' => []],
			$question + ['id' => 2, 'type' => 'short', 'extraSettings' => ['media' => ['url' => 'https://cloud.example.com/s/b'], 'lengthMax' => 5], 'options' => []],
			$question + ['id' => 3, 'type' => 'multiple', 'extraSettings' => [], 'options' => [['text' => 'A', 'media' => ['url' => 'https://cloud.example.com/s/c']]]],
		]]), 'newOwner');

		$this->assertSame(['questions.extraSettings.media', 'questions.options.media'], $imported->ignored);
		$this->assertSame(['media' => $media + ['type' => 'image']], $this->inserted[0]->getExtraSettings());
		$this->assertSame(['lengthMax' => 5], $this->inserted[1]->getExtraSettings());
		$this->assertNull($this->inserted[3]->getMedia());
	}

	public function testDeserializeLooksUpAnAddressOnce(): void {
		$this->mediaService = $this->createMock(MediaService::class);
		$this->mediaService->expects($this->exactly(2))->method('withDetectedType')->willReturnCallback(static fn (array $settings): array => ['media' => ['type' => 'image'] + $settings['media']]);
		$this->createSerializer();
		$option = static fn (string $url, string $alt): array => ['text' => 'A', 'media' => ['url' => $url, 'alt' => $alt, 'type' => null]];

		$this->formSerializer->deserialize(self::formData(['questions' => [
			['id' => 1, 'order' => 1, 'type' => 'multiple', 'isRequired' => false, 'text' => 'Q', 'description' => '', 'extraSettings' => [], 'options' => [
				$option('https://a.example/s/a', 'One'), $option('https://a.example/s/a', 'Two'), $option('https://a.example/s/b', 'Three'),
			]],
		]]), 'newOwner');

		$this->assertSame(['One', 'Two', 'Three'], array_map(static fn (Option $option): string => $option->getMedia()['alt'], array_values(array_filter($this->inserted, static fn (object $entity): bool => $entity instanceof Option))));
	}

	public function testDeserializeReportsMediaThatCannotBeShownHere(): void {
		$this->mediaService = $this->createMock(MediaService::class);
		$this->mediaService->method('withDetectedType')->willReturnCallback(static fn (array $settings): array => ['media' => ['type' => null] + $settings['media']]);
		$this->createSerializer();
		$question = ['id' => 1, 'order' => 1, 'type' => 'short', 'isRequired' => false, 'text' => 'Q', 'description' => '', 'options' => []];

		$known = $this->formSerializer->deserialize(self::formData(['questions' => [$question + ['extraSettings' => ['media' => ['url' => 'https://a.example/s/a', 'type' => 'image']]]]]), 'newOwner');
		$link = $this->formSerializer->deserialize(self::formData(['questions' => [$question + ['extraSettings' => ['media' => ['url' => 'https://a.example', 'type' => null]]]]]), 'newOwner');

		$this->assertSame(['questions.extraSettings.media'], $known->ignored);
		$this->assertSame([], $link->ignored);
		$this->assertSame('https://a.example/s/a', $this->inserted[0]->getExtraSettings()['media']['url']);
	}

	public function testDeserializeReportsIgnoredValues(): void {
		$this->mediaService->method('isHeaderImageValid')->willReturn(false);

		$imported = $this->formSerializer->deserialize(self::formData([
			'opens' => 1700003600,
			'expires' => 1700000000,
			'submissionMessage' => str_repeat('ä', 2049),
			'headerImage' => ['library' => 'missing.png', 'alt' => null],
		]), 'newOwner');

		$this->assertSame(['headerImage', 'opens', 'submissionMessage'], $imported->ignored);
		$this->assertNull($imported->form->getSubmissionMessage());
		$this->assertSame(0, $imported->form->getOpens());
		$this->assertNull($imported->form->getHeaderImage());
	}

	public function testDeserializeKeepsTheColor(): void {
		$this->formColorService->expects($this->never())->method('updateColor');

		$imported = $this->formSerializer->deserialize(self::formData(['color' => '#12ab34']), 'newOwner');

		$this->assertSame('#12ab34', $imported->form->getColor());
	}

	#[DataProvider('dataNoColor')]
	public function testDeserializeDerivesAMissingOrInvalidColor(array $formData): void {
		$this->formColorService->expects($this->once())->method('updateColor');

		$imported = $this->formSerializer->deserialize(self::formData($formData), 'newOwner');

		$this->assertNull($imported->form->getColor());
	}

	public function testDeserializeDerivesTheColorOfAKeptHeaderImage(): void {
		$this->mediaService->method('isHeaderImageValid')->willReturn(true);
		$this->formColorService->expects($this->once())->method('updateColor');

		$this->formSerializer->deserialize(self::formData(['color' => '#12ab34', 'headerImage' => ['library' => 'team.png']]), 'newOwner');
	}

	public static function dataNoColor(): array {
		return [
			'missing' => [[]],
			'null' => [['color' => null]],
			'name' => [['color' => 'red']],
			'CSS' => [['color' => '#12ab34;x:y']],
			'line break' => [['color' => "#12ab34\n"]],
			'number' => [['color' => 123456]],
		];
	}
}
