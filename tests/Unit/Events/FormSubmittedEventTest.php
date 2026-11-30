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
	public function testWebhookPayloadDoesNotContainResultWebhook(): void {
		$form = new Form();
		$form->setId(1);
		$form->setHash('abcdefg');
		$form->setAccess(['permitAllUsers' => false, 'showToAllUsers' => false]);
		$form->setResultWebhookUrl('https://hooks.example.com/webhook/s3cr3t-path');
		$form->setResultWebhookSecret('encrypted');
		$submission = new Submission();
		$submission->setId(42);

		$payload = (new FormSubmittedEvent($form, $submission))->getWebhookSerializable();

		$this->assertSame(1, $payload['form']['id']);
		$this->assertSame(42, $payload['submission']['id']);
		$this->assertArrayNotHasKey('resultWebhookUrl', $payload['form']);
		$this->assertArrayNotHasKey('resultWebhookSecretSet', $payload['form']);
		$this->assertStringNotContainsString('s3cr3t', json_encode($payload));
	}
}
