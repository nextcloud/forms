<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Model;

use OCA\Forms\Db\Form;
use OCA\Forms\Service\FormSerializer;

/**
 * A form created by {@see FormSerializer::deserialize()}, with the ids of its elements by what identified them in the serialized form
 */
final class ImportedForm {
	/**
	 * @param Form $form the inserted form
	 * @param array<int, int> $questionIds ids of the inserted questions by serialized question id
	 * @param array<int, int> $optionIds ids of the inserted options by serialized option id
	 * @param array<int, array<string, int>> $optionIdsByText ids of the options answers refer to, by inserted question id and option text
	 * @param array<int, array<string, int>> $optionIdsByCorrelationId ids of the options answers refer to, by inserted question id and correlation ID
	 * @param list<string> $ignored keys of the form whose invalid value was left out: `opens`, `submissionMessage`, `headerImage`, `questions.extraSettings.media`, `questions.options.media`
	 */
	public function __construct(
		public readonly Form $form,
		public readonly array $questionIds,
		public readonly array $optionIds,
		public readonly array $optionIdsByText,
		public readonly array $optionIdsByCorrelationId,
		public readonly array $ignored,
	) {
	}
}
