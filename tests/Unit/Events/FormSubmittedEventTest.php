<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Events;

use OCA\Forms\Db\Form;
use OCA\Forms\Db\Submission;
use OCA\Forms\Events\FormSubmittedEvent;
use Test\TestCase;

class FormSubmittedEventTest extends TestCase {
	public function testWebhookPayloadCarriesTheKeyedAnswers(): void {
		$form = new Form();
		$form->setId(3);
		$submission = new Submission();
		$submission->setId(6);
		$submission->setFormId(3);
		$answers = [['id' => 8, 'submissionId' => 6, 'fileId' => null, 'questionId' => 1, 'questionCorrelationId' => 'q', 'text' => 'Jane']];

		$payload = (new FormSubmittedEvent($form, $submission, ['answers' => $answers, 'answersByKey' => ['name' => ['Jane']]]))->getWebhookSerializable();

		$this->assertSame(3, $payload['form']['id']);
		$this->assertSame(6, $payload['submission']['id']);
		$this->assertSame($answers, $payload['answers']);
		$this->assertSame(['name' => ['Jane']], $payload['answersByKey']);
	}

	public function testWebhookPayloadWithoutAnswers(): void {
		$payload = (new FormSubmittedEvent(new Form(), new Submission()))->getWebhookSerializable();

		$this->assertSame([], $payload['answers']);
		$this->assertEquals(new \stdClass(), $payload['answersByKey']);
	}
}
