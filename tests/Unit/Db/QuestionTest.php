<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Db;

use OCA\Forms\Constants;
use OCA\Forms\Db\Question;
use Test\TestCase;

class QuestionTest extends TestCase {
	/**
	 * @dataProvider isEmailTypeData
	 */
	public function testIsEmailTypeStatic(string $type, array $extraSettings, bool $expected): void {
		$this->assertSame($expected, Question::checkEmailType($type, $extraSettings));
	}

	public static function isEmailTypeData(): array {
		return [
			'valid-email' => [
				Constants::ANSWER_TYPE_SHORT,
				['validationType' => 'email'],
				true
			],
			'invalid-type-long' => [
				Constants::ANSWER_TYPE_LONG,
				['validationType' => 'email'],
				false
			],
			'invalid-validation-type-text' => [
				Constants::ANSWER_TYPE_SHORT,
				['validationType' => 'text'],
				false
			],
			'invalid-validation-type-none' => [
				Constants::ANSWER_TYPE_SHORT,
				[],
				false
			],
			'invalid-type-multiple' => [
				Constants::ANSWER_TYPE_MULTIPLE,
				['validationType' => 'email'],
				false
			],
		];
	}

	public function testIsEmailTypeEntity(): void {
		$question = new Question();
		$question->setType(Constants::ANSWER_TYPE_SHORT);
		$question->setExtraSettings(['validationType' => 'email']);

		$this->assertTrue($question->isEmailType());

		$question->setExtraSettings(['validationType' => 'text']);
		$this->assertFalse($question->isEmailType());
	}

	public function testGetExtraSettingsLeavesOutStoredUnsetValues(): void {
		$question = new Question();
		$question->setExtraSettingsJson('{"optionsLowest":null,"optionsHighest":7,"shuffleOptions":false}');

		$this->assertSame(['optionsHighest' => 7], $question->getExtraSettings());
	}

	public static function dataGetExtraSettings(): array {
		return [
			'object' => ['{"shuffleOptions":true}', ['shuffleOptions' => true]],
			'empty' => ['', []],
			'invalid JSON' => ['{', []],
			'number' => ['1', []],
			'string' => ['"text"', []],
		];
	}

	/**
	 * @dataProvider dataGetExtraSettings
	 */
	public function testGetExtraSettings(string $json, array $expected): void {
		$question = new Question();
		$question->setExtraSettingsJson($json);
		$this->assertSame($expected, $question->getExtraSettings());
	}

	public function testAssignCorrelationIdCreatesAUuidV7Once(): void {
		$question = new Question();
		$question->assignCorrelationId();
		$correlationId = $question->getCorrelationId();

		$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string)$correlationId);
		$this->assertContains('correlationId', array_keys($question->getUpdatedFields()));

		$question->assignCorrelationId();
		$this->assertSame($correlationId, $question->getCorrelationId());
		$this->assertSame($correlationId, $question->read()['correlationId']);
	}

	public function testAssignCorrelationIdKeepsAGivenOne(): void {
		$question = Question::fromParams(['correlationId' => '01936b7e-0000-7000-8000-000000000001']);
		$question->assignCorrelationId();

		$this->assertSame('01936b7e-0000-7000-8000-000000000001', $question->getCorrelationId());
	}

	public function testCorrelationIdIsImmutable(): void {
		$question = Question::fromRow(['correlation_id' => '01936b7e-0000-7000-8000-000000000001']);

		$this->expectException(\LogicException::class);
		$question->setCorrelationId('01936b7e-0000-7000-8000-000000000002');
	}
}
