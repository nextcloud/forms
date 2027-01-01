<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\BackgroundJob\DeleteQuestionFoldersJob;
use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCP\BackgroundJob\IJobList;

/**
 * Rules for changing and deleting the questions of a form
 */
class QuestionService {
	public function __construct(
		private readonly QuestionMapper $questionMapper,
		private readonly IJobList $jobList,
	) {
	}

	/**
	 * The extra setting that differs although it is fixed once the question exists: `questionType`, or `allDay` of a
	 * date poll that has options
	 *
	 * @param string $type the question type
	 * @param array<string, mixed> $stored the extra settings of the question
	 * @param array<string, mixed> $new the extra settings to store
	 * @param \Closure(): bool $hasOptions whether the question has options, only called for a date poll whose `allDay` differs
	 * @return 'questionType'|'allDay'|null
	 */
	public static function getChangedFixedSetting(string $type, array $stored, array $new, \Closure $hasOptions): ?string {
		if (($new['questionType'] ?? null) !== ($stored['questionType'] ?? null)) {
			return 'questionType';
		}
		if ($type === Constants::ANSWER_TYPE_DATEPOLL
			&& (($new['allDay'] ?? false) === true) !== (($stored['allDay'] ?? false) === true)
			&& $hasOptions()) {
			return 'allDay';
		}
		return null;
	}

	/**
	 * Mark a question as deleted. Its options and answers stay in the database.
	 */
	public function markAsDeleted(Question $question): void {
		$question->setOrder(0);
		$this->questionMapper->update($question);
	}

	/**
	 * Delete the files uploaded to a deleted question in the background, if it is a file question
	 */
	public function queueFolderDeletion(Form $form, Question $question): void {
		if ($question->getType() !== Constants::ANSWER_TYPE_FILE) {
			return;
		}
		$this->jobList->add(DeleteQuestionFoldersJob::class, [
			'formId' => $form->getId(),
			'questionId' => $question->getId(),
			'ownerId' => $form->getOwnerId(),
		]);
	}
}
