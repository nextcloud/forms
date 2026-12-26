<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Events;

use OCA\Forms\Db\Form;
use OCA\Forms\Db\Submission;
use OCA\Forms\ResponseDefinitions;

/**
 * @psalm-import-type FormsAnswer from ResponseDefinitions
 */
class FormSubmittedEvent extends AbstractFormEvent {
	/**
	 * @param array{answers: list<FormsAnswer>, answersByKey: array<string, list<mixed>>|\stdClass} $keyedAnswers the answers of the submission
	 */
	public function __construct(
		Form $form,
		private readonly Submission $submission,
		private readonly array $keyedAnswers = ['answers' => [], 'answersByKey' => []],
	) {
		parent::__construct($form);
	}

	/**
	 * The form, the submission, its answers with the correlation IDs of their questions and options, and the answers
	 * by the key of their question
	 */
	#[\Override]
	public function getWebhookSerializable(): array {
		return [
			'form' => $this->form->read(),
			'submission' => $this->submission->read(),
			'answers' => $this->keyedAnswers['answers'],
			'answersByKey' => $this->keyedAnswers['answersByKey'] ?: new \stdClass(),
		];
	}
}
