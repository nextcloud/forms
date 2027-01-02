<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Model;

use OCA\Forms\Db\Form;
use OCA\Forms\Db\Option;
use OCA\Forms\Db\Question;
use OCA\Forms\ResponseDefinitions;

/**
 * The changes that update a form to the state in a form file
 *
 * @psalm-import-type FormsFormUpdate from ResponseDefinitions
 */
final class FormUpdate {
	/**
	 * @param Form $form the form with its new settings
	 * @param list<Question> $questions the questions of the form after the update; new ones have no id yet
	 * @param list<list<Option>> $options the options after the update, by position of their question
	 * @param list<Question> $removedQuestions
	 * @param list<Option> $removedOptions the removed options of the other questions
	 * @param FormsFormUpdate $summary the changes as shown to the user
	 */
	public function __construct(
		public readonly Form $form,
		public readonly array $questions,
		public readonly array $options,
		public readonly array $removedQuestions,
		public readonly array $removedOptions,
		public readonly array $summary,
	) {
	}
}
