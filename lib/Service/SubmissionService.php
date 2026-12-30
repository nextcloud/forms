<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use DateTime;
use DateTimeZone;
use OCA\Forms\Constants;
use OCA\Forms\Db\Answer;
use OCA\Forms\Db\AnswerMapper;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\Option;
use OCA\Forms\Db\OptionMapper;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Db\Submission;
use OCA\Forms\Db\SubmissionMapper;
use OCA\Forms\Db\UploadedFileMapper;
use OCA\Forms\Helper\AnswerKeys;
use OCA\Forms\Helper\JumpHelper;
use OCA\Forms\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\OCS\OCSException;
use OCP\Config\IUserConfig;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Mail\IEmailValidator;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Csv;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type FormsSubmission from ResponseDefinitions
 * @psalm-import-type FormsAnswer from ResponseDefinitions
 * @psalm-import-type FormsQuestionSummary from ResponseDefinitions
 */
class SubmissionService {
	/**
	 * Built-in Excel number format index for 'h:mm'.
	 * PhpSpreadsheet only exposes constants for indexes 14 (short date) and 22 (date time).
	 */
	private const NUMBER_FORMAT_TIME_INDEX = 20;

	private readonly ?IUser $currentUser;

	public function __construct(
		private readonly QuestionMapper $questionMapper,
		private readonly SubmissionMapper $submissionMapper,
		private readonly AnswerMapper $answerMapper,
		private readonly UploadedFileMapper $uploadedFileMapper,
		private readonly IRootFolder $rootFolder,
		private readonly IConfig $config,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
		private readonly IUserManager $userManager,
		IUserSession $userSession,
		private readonly ITempManager $tempManager,
		private readonly FormsService $formsService,
		private readonly IUrlGenerator $urlGenerator,
		private readonly OptionMapper $optionMapper,
		private readonly IEmailValidator $emailValidator,
		private readonly IUserConfig $userConfig,
	) {
		$this->currentUser = $userSession->getUser();
	}

	/**
	 * The keys of the given questions and their options
	 *
	 * @param list<Question> $questions questions that are not deleted
	 */
	private function getAnswerKeys(array $questions): AnswerKeys {
		$questionIds = array_map(static fn (Question $question): int => $question->getId(), $questions);
		return new AnswerKeys($questions, $questionIds === [] ? [] : $this->optionMapper->findByQuestions($questionIds));
	}

	/**
	 * The answers of a submission to the given questions, with their correlation IDs, and by the key of their question
	 *
	 * @param list<Answer> $answers the answers of one submission
	 * @param array<int, true> $activeQuestionIds ids of the active questions as keys, to filter answers
	 * @return array{answers: list<FormsAnswer>, answersByKey: array<string, list<mixed>>|\stdClass}
	 */
	private function keyedAnswers(array $answers, array $activeQuestionIds, AnswerKeys $answerKeys): array {
		$answers = array_values(array_filter($answers, static fn (Answer $answer): bool => isset($activeQuestionIds[$answer->getQuestionId()])));
		return [
			'answers' => array_map($answerKeys->annotate(...), $answers),
			'answersByKey' => $answerKeys->byKey($answers) ?: new \stdClass(),
		];
	}

	/**
	 * Get the ids of the given questions as keys
	 *
	 * @param list<Question> $questions questions that are not deleted
	 * @return array<int, true> the question ids as keys
	 */
	private function getActiveQuestionIds(array $questions): array {
		return array_fill_keys(array_map(static fn (Question $question) => $question->getId(), $questions), true);
	}

	/**
	 * Get all submissions of a form
	 *
	 * @param int $formId the form id
	 * @param string|null $userId optional user id to filter submissions
	 * @param string|null $query optional search query to filter submissions
	 * @param int|null $limit the maximum number of submissions to return
	 * @param int $offset the number of submissions to skip
	 * @param int|null $before only submissions with a timestamp before this Unix timestamp
	 * @param int|null $after only submissions with a timestamp at or after this Unix timestamp
	 * @return list<array{
	 *     id: int,
	 *     formId: int,
	 *     userId: string,
	 *     timestamp: int,
	 *     answers: list<FormsAnswer>,
	 *     answersByKey: array<string, list<mixed>>|\stdClass,
	 * }>
	 */
	public function getSubmissions(int $formId, ?string $userId = null, ?string $query = null, ?int $limit = null, int $offset = 0, ?int $before = null, ?int $after = null): array {
		$submissionList = [];
		try {
			$submissionEntities = $this->submissionMapper->findByForm($formId, $userId, $query, $limit, $offset, $before, $after);

			$submissionIds = array_map(static fn (Submission $submission) => $submission->getId(), $submissionEntities);
			$answersBySubmission = [];
			foreach ($this->answerMapper->findBySubmissions($submissionIds) as $answer) {
				$answersBySubmission[$answer->getSubmissionId()][] = $answer;
			}

			$questions = $this->questionMapper->findByForm($formId);
			$activeQuestionIds = $this->getActiveQuestionIds($questions);
			$answerKeys = $this->getAnswerKeys($questions);

			foreach ($submissionEntities as $submissionEntity) {
				$submission = $submissionEntity->read();
				$submissionList[] = $submission + $this->keyedAnswers($answersBySubmission[$submission['id']] ?? [], $activeQuestionIds, $answerKeys);
			}
		} catch (DoesNotExistException) {
			// Just ignore, if no Data. Returns empty Submissions-Array
		}

		return $submissionList;
	}

	/**
	 * Totals of the answers to the answerable questions of a form, for the results summary
	 *
	 * Choice, dropdown and linear scale questions get the number of answers per answer text, ranking questions the
	 * number of rankings and the sum of the positions per option, grid questions the number of answers and the sum of
	 * the values per cell, date poll questions the votes of each submission with its user, and all other questions their
	 * answers, per submission in submission order, with date and time ranges as one answer with an end. With
	 * `$groupOtherAnswers`, the answers of choice and dropdown questions that match no option, such as "Other" answers
	 * and answers to removed options, are counted together under the text `system-other-answer:`.
	 *
	 * @param int $formId the form id
	 * @param string|null $userId only count the submissions of this user
	 * @param list<int>|null $questionIds only summarize these questions
	 * @param bool $groupOtherAnswers count all answers that match no option under one text instead of per answer text
	 * @return array{submissionsCount: int, summaries: list<FormsQuestionSummary>}
	 */
	public function getSummary(int $formId, ?string $userId = null, ?array $questionIds = null, bool $groupOtherAnswers = false): array {
		$submissions = $this->submissionMapper->findByForm($formId, $userId);
		$submissionIds = array_map(static fn (Submission $submission) => $submission->getId(), $submissions);

		$answersByQuestion = [];
		if ($questionIds !== []) {
			foreach ($this->answerMapper->findBySubmissions($submissionIds, $questionIds) as $answer) {
				$answersByQuestion[$answer->getQuestionId()][$answer->getSubmissionId()][] = $answer;
			}
		}

		$summaries = [];
		foreach ($this->questionMapper->findByForm($formId) as $question) {
			if (in_array($question->getType(), Constants::ANSWER_TYPES_DISPLAY_ONLY, true)
				|| ($questionIds !== null && !in_array($question->getId(), $questionIds, true))) {
				continue;
			}

			$answersBySubmission = $answersByQuestion[$question->getId()] ?? [];
			$summary = [
				'questionId' => $question->getId(),
				'noResponse' => count($submissionIds) - count($answersBySubmission),
			];

			switch ($question->getType()) {
				case Constants::ANSWER_TYPE_RANKING:
					$summary['ranks'] = $this->summarizeRanking($answersBySubmission);
					break;
				case Constants::ANSWER_TYPE_GRID:
					$summary['cells'] = $this->summarizeGrid($answersBySubmission, $question->getExtraSettings()['questionType'] ?? null);
					break;
				case Constants::ANSWER_TYPE_DATEPOLL:
					$summary['votes'] = [];
					foreach ($submissions as $submission) {
						$answers = $answersBySubmission[$submission->getId()] ?? [];
						if ($answers === []) {
							continue;
						}
						$summary['votes'][] = [
							'submissionId' => $submission->getId(),
							'userId' => $submission->getUserId(),
							'userDisplayName' => $this->getUserDisplayName($submission->getUserId()),
							'text' => $answers[0]->getText(),
						];
					}
					break;
				case Constants::ANSWER_TYPE_DROPDOWN:
				case Constants::ANSWER_TYPE_LINEARSCALE:
				case Constants::ANSWER_TYPE_MULTIPLE:
				case Constants::ANSWER_TYPE_MULTIPLEUNIQUE:
					$optionTexts = $groupOtherAnswers && $question->getType() !== Constants::ANSWER_TYPE_LINEARSCALE
						? array_flip(array_map(static fn (Option $option) => $option->getText(), $this->optionMapper->findByQuestion($question->getId())))
						: null;
					$counts = [];
					foreach ($answersBySubmission as $answers) {
						foreach ($answers as $answer) {
							$text = $optionTexts === null || isset($optionTexts[$answer->getText()]) ? $answer->getText() : Constants::QUESTION_EXTRASETTINGS_OTHER_PREFIX;
							$counts[$text] = ($counts[$text] ?? 0) + 1;
						}
					}
					$summary['counts'] = array_map(static fn (string|int $text, int $count) => ['text' => (string)$text, 'count' => $count], array_keys($counts), array_values($counts));
					break;
				default:
					$summary['answers'] = [];
					foreach ($submissionIds as $submissionId) {
						$answers = $answersBySubmission[$submissionId] ?? [];
						if (count($answers) === 2 && in_array($question->getType(), [Constants::ANSWER_TYPE_DATE, Constants::ANSWER_TYPE_TIME], true)) {
							$summary['answers'][] = ['text' => $answers[0]->getText(), 'end' => $answers[1]->getText()];
							continue;
						}
						foreach ($answers as $answer) {
							$fileId = $answer->getFileId();
							$summary['answers'][] = $fileId === null
								? ['text' => $answer->getText()]
								: ['text' => $answer->getText(), 'fileId' => $fileId];
						}
					}
			}

			$summaries[] = $summary;
		}

		return [
			'submissionsCount' => count($submissionIds),
			'summaries' => $summaries,
		];
	}

	/**
	 * Display name of the user who submitted a response, or "Anonymous response" for anonymous responses
	 *
	 * @param string $userId the user id of the submission
	 */
	private function getUserDisplayName(string $userId): string {
		if (str_starts_with($userId, 'anon-user-')) {
			// TRANSLATORS On Results, this text is shown instead of the name of who sent an anonymous response.
			return $this->l10n->t('Anonymous response');
		}
		return $this->userManager->getDisplayName($userId) ?? $userId;
	}

	/**
	 * Number of rankings and sum of the positions, counted from 1, per ranked option
	 *
	 * @param array<int, list<Answer>> $answersBySubmission the answers to a ranking question per submission
	 * @return list<array{optionId: int, rankSum: int, count: int}>
	 */
	private function summarizeRanking(array $answersBySubmission): array {
		$ranks = [];
		foreach ($answersBySubmission as $answers) {
			$ranked = json_decode($answers[0]->getText(), true);
			if (!is_array($ranked)) {
				continue;
			}
			foreach (array_values($ranked) as $index => $optionId) {
				if (!is_numeric($optionId)) {
					continue;
				}
				$rank = $ranks[(int)$optionId] ?? ['optionId' => (int)$optionId, 'rankSum' => 0, 'count' => 0];
				$rank['rankSum'] += $index + 1;
				$rank['count']++;
				$ranks[(int)$optionId] = $rank;
			}
		}
		return array_values($ranks);
	}

	/**
	 * Number of answers and, for number grids, sum of the values per answered grid cell
	 *
	 * @param array<int, list<Answer>> $answersBySubmission the answers to a grid question per submission
	 * @param mixed $cellType the grid cell type: radio, checkbox or number
	 * @return list<array{rowId: int, columnId: int, count: int, sum: float}>
	 */
	private function summarizeGrid(array $answersBySubmission, mixed $cellType): array {
		$cells = [];
		$count = static function (int|string $rowId, mixed $columnId, float $value = 0) use (&$cells): void {
			if (!is_numeric($rowId) || !is_numeric($columnId)) {
				return;
			}
			$rowId = (int)$rowId;
			$columnId = (int)$columnId;
			$key = $rowId . '-' . $columnId;
			$cell = $cells[$key] ?? ['rowId' => $rowId, 'columnId' => $columnId, 'count' => 0, 'sum' => 0.0];
			$cell['count']++;
			$cell['sum'] += $value;
			$cells[$key] = $cell;
		};

		foreach ($answersBySubmission as $answers) {
			foreach ($answers as $answer) {
				$rows = json_decode($answer->getText(), true);
				if (!is_array($rows)) {
					continue;
				}
				foreach ($rows as $rowId => $row) {
					if ($cellType === Constants::ANSWER_GRID_TYPE_RADIO) {
						$count($rowId, $row);
					} elseif ($cellType === Constants::ANSWER_GRID_TYPE_CHECKBOX && is_array($row)) {
						foreach ($row as $columnId) {
							$count($rowId, $columnId);
						}
					} elseif ($cellType === Constants::ANSWER_GRID_TYPE_NUMBER && is_array($row)) {
						foreach ($row as $columnId => $value) {
							if (is_numeric($value)) {
								$count($rowId, $columnId, (float)$value);
							}
						}
					}
				}
			}
		}
		return array_values($cells);
	}

	/**
	 * The answers of a submission, with their correlation IDs, and by the key of their question
	 *
	 * @param int $formId the form of the submission
	 * @param int $submissionId the submission
	 * @return array{answers: list<FormsAnswer>, answersByKey: array<string, list<mixed>>|\stdClass}
	 */
	public function getKeyedAnswers(int $formId, int $submissionId): array {
		$questions = $this->questionMapper->findByForm($formId);
		return $this->keyedAnswers($this->answerMapper->findBySubmission($submissionId), $this->getActiveQuestionIds($questions), $this->getAnswerKeys($questions));
	}

	/**
	 * Load specific submission
	 *
	 * @param integer $submissionId id of the submission
	 * @return array{
	 *     id: int,
	 *     formId: int,
	 *     userId: string,
	 *     timestamp: int,
	 *     answers: list<FormsAnswer>,
	 *     answersByKey: array<string, list<mixed>>|\stdClass,
	 * }
	 */
	public function getSubmission(int $submissionId): ?array {
		try {
			$submissionEntity = $this->submissionMapper->findById($submissionId);
			$submission = $submissionEntity->read();
			return $submission + $this->getKeyedAnswers($submission['formId'], $submission['id']);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Export Submissions to Cloud-Filesystem
	 *
	 * @param Form $form the form
	 * @param string $path The Cloud-Path to export to
	 * @param string $fileFormat Format to export to
	 * @param string $ownerId of the form creator
	 * @param bool $technicalKeys use the keys of questions and options as column headers and choice values
	 * @return File The written file
	 * @throws NotPermittedException
	 */
	public function writeFileToCloud(Form $form, string $path, string $fileFormat, ?string $ownerId = null, bool $technicalKeys = false): File {
		if (!isset(Constants::SUPPORTED_EXPORT_FORMATS[$fileFormat])) {
			throw new \InvalidArgumentException('Invalid file format');
		}

		$this->logger->debug('Export submissions for form: {hash} to Cloud at: /{path} in format {fileFormat}', [
			'hash' => $form->getHash(),
			'path' => $path,
			'fileFormat' => $fileFormat,
		]);

		$fileName = $this->formsService->getFileName($form, $fileFormat);

		/** @var \OCP\Files\Folder|File $node */
		$node = $this->rootFolder->getUserFolder($ownerId ?? $this->currentUser->getUID())->get($path);

		// If chosen path is a file with expected extension - overwrite it and use parent folder otherwise.
		if ($node instanceof File) {
			if ($node->getExtension() === $fileFormat) {
				$fileName = $node->getName();
			}
			/** @var \OCP\Files\Folder $node */
			$node = $node->getParent();
		}

		// Check if file exists, create otherwise.
		try {
			/** @var File $file */
			$file = $node->get($fileName);
		} catch (\OCP\Files\NotFoundException $e) {
			$node->newFile($fileName);
			/** @var File $file */
			$file = $node->get($fileName);
		}

		// Get Data
		$submissionsData = $this->getSubmissionsData($form, $fileFormat, $file, $technicalKeys);

		// Write the data to file
		try {
			$file->putContent($submissionsData);
		} catch (NotPermittedException $e) {
			$this->logger->warning('Failed to export Submissions: Not allowed to write to file');
			throw new OCSException('Not allowed to write to file.', previous: $e);
		}

		return $file;
	}

	/**
	 * Create/update file from Submissions to form
	 *
	 * @param Form $form Form to export
	 * @param string $fileFormat Format to export to
	 * @param File|null $file File with already exported submissions to append to
	 * @param bool $technicalKeys use the keys of questions and options (technical name or correlation ID) as column
	 *                            headers, joined with a dot, the keys of options as values of grid answers, and the
	 *                            answers of a choice, checkbox or dropdown question as the JSON list of its values in
	 *                            the answers by key
	 * @return string File content
	 */
	public function getSubmissionsData(Form $form, string $fileFormat, ?File $file = null, bool $technicalKeys = false): string {
		if (!isset(Constants::SUPPORTED_EXPORT_FORMATS[$fileFormat])) {
			throw new \InvalidArgumentException('Invalid file format');
		}

		$submissionEntities = [];
		try {
			$submissionEntities = $this->submissionMapper->findByForm($form->getId());
		} catch (DoesNotExistException) {
			// Just ignore, if no Data. Returns empty Submissions-Array
		}

		// Oldest first
		$submissionEntities = array_reverse($submissionEntities);

		$questions = $this->questionMapper->findByForm($form->getId());
		$questions = array_values(array_filter(
			$questions,
			static fn ($question): bool => !in_array(
				$question->getType(),
				Constants::ANSWER_TYPES_DISPLAY_ONLY,
				true,
			),
		));

		$activeQuestionIds = $this->getActiveQuestionIds($questions);

		$defaultTimeZone = $this->config->getSystemValueString('default_timezone', 'UTC');

		if (!$this->currentUser) {
			$userTimezone = $this->userConfig->getValueString($form->getOwnerId(), 'core', 'timezone', $defaultTimeZone);
		} else {
			$userTimezone = $this->userConfig->getValueString($this->currentUser->getUID(), 'core', 'timezone', $defaultTimeZone);
		}

		// Fetch all answers of the loaded submissions at once, grouped by submission
		$submissionIds = array_map(static fn (Submission $submission) => $submission->getId(), $submissionEntities);
		$answersBySubmission = [];
		foreach ($this->answerMapper->findBySubmissions($submissionIds) as $answer) {
			if (!isset($activeQuestionIds[$answer->getQuestionId()])) {
				continue;
			}
			$answersBySubmission[$answer->getSubmissionId()][] = $answer;
		}

		// Resolve each submitting user's display name only once
		$userDisplayNames = [];
		foreach (array_unique(array_map(static fn (Submission $submission) => $submission->getUserId(), $submissionEntities)) as $userId) {
			$userDisplayNames[$userId] = $this->userManager->getDisplayName($userId);
		}

		// Fetch all options of the form's questions at once, grouped by question
		$optionsByQuestion = [];
		$allOptions = $this->optionMapper->findByQuestions(array_keys($activeQuestionIds));
		foreach ($allOptions as $option) {
			$optionsByQuestion[$option->getQuestionId()][] = $option;
		}
		$answerKeys = $technicalKeys ? new AnswerKeys($questions, $allOptions) : null;
		$questionTitle = static fn (Question $question): string => $answerKeys?->questionKey($question->getId()) ?? $question->getText();
		$optionTitle = static fn (Option $option): string => $answerKeys?->optionKey($option->getId()) ?? $option->getText();
		$subTitle = static fn (Question $question, string ...$parts): string => $answerKeys !== null
			? implode('.', [$questionTitle($question), ...$parts])
			: $question->getText() . ' (' . implode(' - ', $parts) . ')';

		// Process initial header
		$header = [];
		$header[] = ['id' => 'submission_id', 'title' => $this->l10n->t('Submission ID')];
		$header[] = ['id' => 'user_id', 'title' => $this->l10n->t('User ID')];
		$header[] = ['id' => 'user_display_name', 'title' => $this->l10n->t('User display name')];
		$header[] = ['id' => 'timestamp', 'title' => $this->l10n->t('Timestamp')];
		/** @var array<int, Question> $questionPerQuestionId */
		$questionPerQuestionId = [];
		/** @var array<int, array<int, string>> $gridRowsPerQuestionId */
		$gridRowsPerQuestionId = [];
		/** @var array<int, array<int, string>> $gridColumnsPerQuestionId */
		$gridColumnsPerQuestionId = [];
		/** @var array<int, list<int>> $rankingOptionsPerQuestionId */
		$rankingOptionsPerQuestionId = [];
		/** @var array<int, int> $exportColumnCountPerQuestionId */
		$exportColumnCountPerQuestionId = [];
		/** @var array<int, list<int>> $datePollOptionsPerQuestionId */
		$datePollOptionsPerQuestionId = [];

		$optionPerOptionId = [];
		foreach ($questions as $question) {
			if ($question->getType() === Constants::ANSWER_TYPE_GRID) {
				$gridCellType = $question->getExtraSettings()['questionType'];
				$options = $optionsByQuestion[$question->getId()] ?? [];

				foreach ($options as $option) {
					$optionPerOptionId[$option->getId()] = $option;
					if ($option->getOptionType() === Constants::OPTION_TYPE_ROW) {
						$gridRowsPerQuestionId[$question->getId()][] = $option->getId();
					}
					if ($option->getOptionType() === Constants::OPTION_TYPE_COLUMN) {
						$gridColumnsPerQuestionId[$question->getId()][] = $option->getId();
					}
				}

				foreach ($gridRowsPerQuestionId[$question->getId()] as $rowId) {
					if ($gridCellType === Constants::ANSWER_GRID_TYPE_CHECKBOX || $gridCellType === Constants::ANSWER_GRID_TYPE_RADIO) {
						$header[] = ['id' => 'question-id-' . $question->getId() . '-' . $rowId, 'title' => $subTitle($question, $optionTitle($optionPerOptionId[$rowId]))];
					}

					if ($gridCellType === Constants::ANSWER_GRID_TYPE_NUMBER) {
						foreach ($gridColumnsPerQuestionId[$question->getId()] as $columnId) {
							$header[] = ['id' => 'question-id-' . $question->getId() . '-' . $rowId . '-' . $columnId, 'title' => $subTitle($question, $optionTitle($optionPerOptionId[$rowId]), $optionTitle($optionPerOptionId[$columnId]))];
						}
					}
				}

				$exportColumnCountPerQuestionId[$question->getId()] = count($gridRowsPerQuestionId[$question->getId()] ?? [])
					* ($gridCellType === Constants::ANSWER_GRID_TYPE_NUMBER ? count($gridColumnsPerQuestionId[$question->getId()] ?? []) : 1);
			} elseif ($question->getType() === Constants::ANSWER_TYPE_RANKING) {
				$options = $optionsByQuestion[$question->getId()] ?? [];
				foreach ($options as $option) {
					$optionPerOptionId[$option->getId()] = $option;
					$rankingOptionsPerQuestionId[$question->getId()][] = $option->getId();
				}
				$exportColumnCountPerQuestionId[$question->getId()] = count($rankingOptionsPerQuestionId[$question->getId()] ?? []);
				foreach ($rankingOptionsPerQuestionId[$question->getId()] as $optionId) {
					$header[] = ['id' => 'question-id-' . $question->getId() . '-' . $optionId, 'title' => $subTitle($question, $optionTitle($optionPerOptionId[$optionId]))];
				}
			} elseif ($question->getType() === Constants::ANSWER_TYPE_DATEPOLL) {
				$options = $optionsByQuestion[$question->getId()] ?? [];
				$datePollOptionsPerQuestionId[$question->getId()] = [];
				foreach ($options as $option) {
					$optionPerOptionId[$option->getId()] = $option;
					$datePollOptionsPerQuestionId[$question->getId()][] = $option->getId();
				}
				foreach ($datePollOptionsPerQuestionId[$question->getId()] as $optionId) {
					$header[] = ['id' => 'question-id-' . $question->getId() . '-' . $optionId, 'title' => $subTitle($question, $answerKeys !== null ? $optionTitle($optionPerOptionId[$optionId]) : $this->formsService->formatDatePollSlot($optionPerOptionId[$optionId]->getText(), $userTimezone))];
				}
				$exportColumnCountPerQuestionId[$question->getId()] = count($datePollOptionsPerQuestionId[$question->getId()]);
			} else {
				$header[] = ['id' => 'question-id-' . $question->getId(), 'title' => $questionTitle($question)];
			}

			$questionPerQuestionId[$question->getId()] = $question;
		}

		// Init dataset
		$data = [];

		// Process each answers
		foreach ($submissionEntities as $submission) {
			$row = [];

			$row[] = $submission->getId();

			// User
			$userId = $submission->getUserId();
			$displayName = $userDisplayNames[$userId] ?? null;
			if ($displayName === null) {
				// Give empty userId
				$row[] = '';
				// TRANSLATORS Shown on export if no Display-Name is available.
				$row[] = $this->l10n->t('Anonymous user');
			} else {
				$row[] = $userId;
				$row[] = $displayName;
			}

			// Date
			$submissionDate = date_timestamp_set(new DateTime(), $submission->getTimestamp())->setTimezone(new DateTimeZone($userTimezone));
			$row[] = $this->typedCellValue(ExcelDate::dateTimeToExcel($submissionDate), NumberFormat::DATE_TIME_INDEX, $submissionDate->format('c'));

			// Answers, make sure we keep the question order
			$answers = array_reduce($answersBySubmission[$submission->getId()] ?? [],
				function (array $carry, Answer $answer) use ($questionPerQuestionId, $gridRowsPerQuestionId, $gridColumnsPerQuestionId, $rankingOptionsPerQuestionId, $datePollOptionsPerQuestionId, $optionPerOptionId, $optionTitle) {
					$questionId = $answer->getQuestionId();
					$questionType = isset($questionPerQuestionId[$questionId]) ? $questionPerQuestionId[$questionId]->getType() : null;

					if ($questionType === Constants::ANSWER_TYPE_FILE) {
						if (array_key_exists($questionId, $carry)) {
							$carry[$questionId]['label'] .= "; \n" . $answer->getText();
						} else {
							$carry[$questionId] = [
								'label' => $answer->getText(),
								'url' => $answer->getFileId() === null
									? null
									: $this->urlGenerator->linkToRouteAbsolute('files.View.showFile', ['fileid' => $answer->getFileId()]),
							];
						}
					} elseif ($questionType === Constants::ANSWER_TYPE_GRID) {
						$gridCellType = isset($questionPerQuestionId[$questionId]) ? $questionPerQuestionId[$questionId]->getExtraSettings()['questionType'] : null;
						$answerText = json_decode($answer->getText(), true);
						$columns = [];
						foreach ($gridRowsPerQuestionId[$questionId] as $row) {
							if (empty($answerText[$row])) {
								$emptyCells = $gridCellType === Constants::ANSWER_GRID_TYPE_NUMBER ? count($gridColumnsPerQuestionId[$questionId] ?? []) : 1;
								array_push($columns, ...array_fill(0, $emptyCells, ''));
								continue;
							}

							if ($gridCellType === Constants::ANSWER_GRID_TYPE_RADIO) {
								$columns[] = isset($optionPerOptionId[$answerText[$row]]) ? $optionTitle($optionPerOptionId[$answerText[$row]]) : '';
							} elseif ($gridCellType === Constants::ANSWER_GRID_TYPE_CHECKBOX) {
								$columns[] = implode('; ', array_map(fn ($optionId) => $optionTitle($optionPerOptionId[$optionId]), array_filter($answerText[$row], fn ($optionId) => isset($optionPerOptionId[$optionId]))));
							} elseif ($gridCellType === Constants::ANSWER_GRID_TYPE_NUMBER) {
								// For number grids, we need to create a header for each cell in the grid
								foreach ($gridColumnsPerQuestionId[$questionId] as $column) {
									if (!isset($answerText[$row][$column]) || $answerText[$row][$column] === '') {
										$columns[] = '';
										continue;
									}

									$columns[] = $answerText[$row][$column];
								}
							}
						}
						$carry[$questionId] = ['columns' => $columns];
					} elseif ($questionType === Constants::ANSWER_TYPE_RANKING) {
						$rankedIds = json_decode($answer->getText(), true);
						$columns = [];
						foreach ($rankingOptionsPerQuestionId[$questionId] as $optionId) {
							$position = array_search($optionId, $rankedIds);
							$columns[] = $position !== false ? $position + 1 : '';
						}
						$carry[$questionId] = ['columns' => $columns];
					} elseif ($questionType === Constants::ANSWER_TYPE_DATEPOLL) {
						$votes = json_decode($answer->getText(), true);
						$columns = [];
						foreach ($datePollOptionsPerQuestionId[$questionId] ?? [] as $optionId) {
							$vote = is_array($votes) ? ($votes[$optionId] ?? '') : '';
							$columns[] = in_array($vote, Constants::DATEPOLL_VOTES, true) ? $vote : '';
						}
						$carry[$questionId] = ['columns' => $columns];
					} else {
						if (array_key_exists($questionId, $carry)) {
							$carry[$questionId] .= '; ' . $answer->getText();
						} else {
							$carry[$questionId] = $answer->getText();
						}
					}

					return $carry;
				}, []);

			$answersByKey = $answerKeys?->byKey($answersBySubmission[$submission->getId()] ?? []) ?? [];
			foreach ($questions as $question) {
				$answer = $answers[$question->getId()] ?? null;
				if ($answerKeys !== null && in_array($question->getType(), Constants::ANSWER_TYPES_OPTION_ID, true)) {
					$values = $answersByKey[$answerKeys->questionKey($question->getId())] ?? null;
					$answer = $values !== null ? json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null;
				}
				if ($answer === null && isset($exportColumnCountPerQuestionId[$question->getId()])) {
					$answer = ['columns' => array_fill(0, $exportColumnCountPerQuestionId[$question->getId()], '')];
				}
				$row[] = $this->answerExportValue($question, $answer);
			}

			$data[] = $row;
		}

		return $this->exportData($header, $data, $fileFormat, $file);
	}

	/**
	 * @param array<int, array{id: string, title: string}> $header
	 * @param list<non-empty-list<array{columns?: list<mixed|string>, label?: string, typedValue?: float|int, numberFormat?: int|null, stringValue?: string, url?: string}|mixed|null|string>> $data
	 */
	private function exportData(array $header, array $data, string $fileFormat, ?File $file = null): string {
		$content = null;
		if ($file) {
			try {
				$content = $file->getContent();
			} catch (\Exception $e) {
				$this->logger->warning('Failed to read existing linked file content: {msg}', ['msg' => $e->getMessage()]);
			}
		}

		// Ignore whitespace-only files (e.g. S3 single-space placeholder).
		if ($content !== null && trim($content) !== '') {
			$existentFile = $this->tempManager->getTemporaryFile($fileFormat);
			file_put_contents($existentFile, $content);
			$spreadsheet = IOFactory::load($existentFile);
		} else {
			$spreadsheet = new Spreadsheet();
		}

		$activeWorksheet = $spreadsheet->getSheet(0);

		// Set column IDs in a hidden row
		$activeWorksheet->getRowDimension(2)->setVisible(false);

		// Get existing header
		$existingHeaderIds = [];
		$highestColumn = $activeWorksheet->getHighestColumn();
		$highestColumnIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestColumn);
		for ($col = 1; $col <= $highestColumnIndex; $col++) {
			$id = self::getExistingCellValue($activeWorksheet, $col, 2);
			if ($id) {
				$existingHeaderIds[$id] = $col;
			}
		}

		$newHeaderIds = array_column($header, 'id');
		$newHeaderTitles = array_column($header, 'title');

		// Sync Columns
		$colsToDelete = array_diff(array_keys($existingHeaderIds), $newHeaderIds);
		// Sort columns to delete by index descending
		$colsToDeleteIndices = [];
		foreach ($colsToDelete as $colId) {
			if (isset($existingHeaderIds[$colId])) {
				$colsToDeleteIndices[] = $existingHeaderIds[$colId];
			}
		}
		rsort($colsToDeleteIndices);

		foreach ($colsToDeleteIndices as $colIndex) {
			$activeWorksheet->removeColumnByIndex($colIndex, 1);
		}

		// Write header
		foreach ($header as $columnIndex => $headerItem) {
			$activeWorksheet->setCellValue([$columnIndex + 1, 2], $headerItem['id']);
			$this->setCellValue($activeWorksheet, $columnIndex + 1, 1, $headerItem['title'], $fileFormat);
		}

		// Get existing submissions
		$existingSubmissionIds = [];
		$highestRow = $activeWorksheet->getHighestRow();
		$submissionIdColIndex = array_search('submission_id', $newHeaderIds);
		$submissionIdCol = $submissionIdColIndex !== false ? $submissionIdColIndex + 1 : 0;

		if ($submissionIdCol) {
			for ($row = 3; $row <= $highestRow; $row++) {
				$submissionId = self::getExistingCellValue($activeWorksheet, $submissionIdCol, $row);
				if ($submissionId) {
					$existingSubmissionIds[(string)$submissionId] = $row;
				}
			}
		}

		$newSubmissionIds = [];
		if ($submissionIdColIndex !== false) {
			$newSubmissionIds = array_map(strval(...), array_column($data, $submissionIdColIndex));
		}

		// Sync Rows
		$rowsToDelete = array_diff(array_keys($existingSubmissionIds), $newSubmissionIds);
		$deletedCount = 0;
		foreach ($rowsToDelete as $submissionId) {
			$rowIndex = $existingSubmissionIds[$submissionId];
			$activeWorksheet->removeRow($rowIndex - $deletedCount, 1);
			$deletedCount++;
		}

		// Re-map existing submission rows after deletion
		$existingSubmissionIds = [];
		$highestRow = $activeWorksheet->getHighestRow();
		if ($submissionIdCol) {
			for ($row = 3; $row <= $highestRow; $row++) {
				$submissionId = self::getExistingCellValue($activeWorksheet, $submissionIdCol, $row);
				if ($submissionId) {
					$existingSubmissionIds[(string)$submissionId] = $row;
				}
			}
		}

		// Update/Append data
		foreach ($data as $rowData) {
			$submissionId = (string)$rowData[$submissionIdColIndex];
			$row = $existingSubmissionIds[$submissionId] ?? null;

			$row ??= $activeWorksheet->getHighestRow() + 1;

			$dataIndex = 0;
			$columnIndex = 1;
			while ($dataIndex < count($rowData)) {
				$value = $rowData[$dataIndex];

				if (is_array($value) && isset($value['label'])) { // file question type
					$cell = $activeWorksheet->getCell([$columnIndex, $row])
						->setValueExplicit($fileFormat === 'csv' ? $this->escapeCSV($value['label']) : $value['label'], DataType::TYPE_STRING);
					if ($value['url'] !== null) {
						$cell->getHyperlink()->setUrl($value['url']);
					}
					$activeWorksheet->getStyle([$columnIndex, $row])
						->getAlignment()
						->setWrapText(true);
					$columnIndex++;
				} elseif (is_array($value) && isset($value['columns'])) { // grid question type
					foreach ($value['columns'] as $nestedValue) {
						$this->setCellValue($activeWorksheet, $columnIndex, $row, $nestedValue, $fileFormat);
						$columnIndex++;
					}
				} else {
					$this->setCellValue($activeWorksheet, $columnIndex, $row, $value, $fileFormat);
					$columnIndex++;
				}
				$dataIndex++;
			}
		}

		$exportedFile = $this->tempManager->getTemporaryFile($fileFormat);
		$writer = IOFactory::createWriter($spreadsheet, ucfirst($fileFormat));
		if ($writer instanceof Csv) {
			$writer->setUseBOM(true);
		}
		$writer->save($exportedFile);
		$spreadsheet->disconnectWorksheets();
		unset($writer, $spreadsheet, $activeWorksheet);

		$content = file_get_contents($exportedFile);
		if ($content === false) {
			throw new \RuntimeException('Could not read exported file');
		}
		return $content;
	}

	/**
	 * Read a cell value without creating the cell if it does not exist.
	 */
	private static function getExistingCellValue(Worksheet $worksheet, int $column, int $row): mixed {
		return $worksheet->cellExists([$column, $row]) ? $worksheet->getCell([$column, $row])->getValue() : null;
	}

	/**
	 * Escape a value for writing it to a CSV file.
	 * This is needed to ensure the CSV, when loaded into an spreadsheet application, does not execute potential formulas.
	 */
	private function escapeCSV(string $value): string {
		$BAD_CHARACTERS = ['=', '+', '-', '@', "\t", "\r"];
		if (strlen($value) > 0 && in_array(mb_str_split($value)[0], $BAD_CHARACTERS, true)) {
			// Escape the value by adding a leading single quote
			return "'$value";
		}
		return $value;
	}

	/**
	 * Whether the submit view shows the question to respondents: it needs a title, choice, dropdown, ranking and date poll questions need options, and grid questions need rows and columns
	 *
	 * @param array $question the question with its options
	 */
	private static function isShownToRespondents(array $question): bool {
		if (preg_match('/^[\t\n\x0B\f\r\p{Z}\x{FEFF}]*$/u', (string)($question['text'] ?? '')) === 1) {
			return false;
		}

		$optionTypes = array_map(static fn (mixed $option): mixed => is_array($option) ? ($option['optionType'] ?? null) : null, $question['options'] ?? []);
		return match ($question['type'] ?? null) {
			Constants::ANSWER_TYPE_MULTIPLE, Constants::ANSWER_TYPE_MULTIPLEUNIQUE, Constants::ANSWER_TYPE_DROPDOWN, Constants::ANSWER_TYPE_RANKING, Constants::ANSWER_TYPE_DATEPOLL => $optionTypes !== [],
			Constants::ANSWER_TYPE_GRID => in_array(Constants::OPTION_TYPE_ROW, $optionTypes, true) && in_array(Constants::OPTION_TYPE_COLUMN, $optionTypes, true),
			default => true,
		};
	}

	/**
	 * Whether the values of an answer hold anything: a non-empty text, an uploaded file with its token, a kept file, or a grid row with a value
	 *
	 * @param array $values the values of the answer
	 */
	private static function hasValues(array $values): bool {
		return array_filter($values, static function (mixed $value): bool {
			if ($value instanceof Answer) {
				return true;
			}

			if (is_array($value)) {
				if (isset($value['uploadedFileId'])) {
					return !empty($value['uploadedFileId']) && !empty($value['uploadToken']);
				}

				return !empty(array_filter($value, static fn ($subValue): bool => is_array($subValue) ? !empty(array_filter($subValue)) : $subValue !== ''));
			}

			return is_scalar($value) && (string)$value !== '';
		}) !== [];
	}

	/**
	 * Validate all answers against the questions
	 * Required questions the submit view does not show to respondents need no answer
	 * Only the questions on the path of the respondent are checked, answers to skipped questions are ignored
	 * An answer "Other" needs a text where the question has a jump for the answer "Other",
	 * and its text must fit the length limits of the question
	 * A checkbox question takes each option and the answer "Other" at most once
	 * A file answer lists new uploads (`uploadedFileId`, `uploadToken`) and stored files to keep (`fileId`).
	 * When editing, a file question left out keeps its stored files that still exist
	 *
	 * @param array $questions Array of the questions of the form
	 * @param array $answers Array of the submitted answers
	 * @param string $formOwnerId Owner of the form
	 * @param int $formId Id of the form being submitted
	 * @param ?int $submissionId Submission being edited, so its saved votes are not counted again
	 * @param Answer[] $storedAnswers the stored answers of the submission being edited
	 * @return array the answers by question id, without the answers to skipped questions; kept files are their stored Answer
	 * @throw \InvalidArgumentException if validation failed
	 */
	public function validateSubmission(array $questions, array $answers, string $formOwnerId, int $formId, ?int $submissionId = null, array $storedAnswers = []): array {
		$visibleQuestions = self::getQuestionsOnPath($questions, $answers);

		$storedFiles = [];
		foreach ($storedAnswers as $answer) {
			$fileId = $answer->getFileId();
			if ($fileId !== null) {
				$storedFiles[$answer->getQuestionId()][$fileId] = $answer;
			}
		}

		// Check by questions
		foreach ($visibleQuestions as $question) {
			$questionId = $question['id'];
			$questionAnswered = array_key_exists($questionId, $answers) && $answers[$questionId] !== [];

			if ($questionAnswered && !self::isListOfValues($question['type'], $answers[$questionId])) {
				throw new \InvalidArgumentException(sprintf('Invalid answer for question "%s".', $question['text']));
			}

			if ($question['type'] === Constants::ANSWER_TYPE_FILE) {
				$questionFiles = $storedFiles[$questionId] ?? [];
				if (array_key_exists($questionId, $answers)) {
					self::checkFilesCount($question, $answers[$questionId]);
					$answers[$questionId] = $this->resolveFileAnswers($question, $answers[$questionId], $questionFiles, $formOwnerId, $formId);
				} else {
					$keptFiles = array_values(array_filter($questionFiles, fn (Answer $answer): bool => $this->ownerHasFile($formOwnerId, $answer->getFileId())));
					if ($keptFiles !== []) {
						$answers[$questionId] = $keptFiles;
					}
				}
				$questionAnswered = ($answers[$questionId] ?? []) !== [];
			}

			if (in_array($question['type'], Constants::ANSWER_TYPES_DISPLAY_ONLY, true)) {
				if ($questionAnswered) {
					throw new \InvalidArgumentException(sprintf('Question "%s" does not take an answer.', $question['text']));
				}
				continue;
			}

			// Check if all required questions have an answer
			if (!empty($question['isRequired'])
				&& self::isShownToRespondents($question)
				&& (!$questionAnswered
				|| !self::hasValues($answers[$questionId])
				|| (!empty($question['extraSettings']['allowOtherAnswer']) && !array_filter($answers[$questionId], fn ($value) => $value !== Constants::QUESTION_EXTRASETTINGS_OTHER_PREFIX)))
			) {
				throw new \InvalidArgumentException(sprintf('Question "%s" is required.', $question['text']));
			}

			// Perform further checks only for answered questions
			if (!$questionAnswered) {
				continue;
			}

			// Check number of answers for multiple answers
			$answersCount = count($answers[$questionId]);
			if ($question['type'] === Constants::ANSWER_TYPE_MULTIPLE) {
				$minOptions = $question['extraSettings']['optionsLimitMin'] ?? -1;
				$maxOptions = $question['extraSettings']['optionsLimitMax'] ?? -1;
				// If number of answers is limited check the limits
				if (($minOptions > 0 && $answersCount < $minOptions)
					&& ($maxOptions > 0 && $answersCount > $maxOptions)) {
					throw new \InvalidArgumentException(sprintf('Question "%s" requires between %d and %d answers.', $question['text'], $minOptions, $maxOptions));
				} elseif ($minOptions > 0 && $answersCount < $minOptions) {
					throw new \InvalidArgumentException(sprintf('Question "%s" requires at least %d answers.', $question['text'], $minOptions));
				} elseif ($maxOptions > 0 && $answersCount > $maxOptions) {
					throw new \InvalidArgumentException(sprintf('Question "%s" requires at most %d answers.', $question['text'], $maxOptions));
				}
				$answerKeys = array_map(fn ($answer) => self::isOtherAnswer($question, $answer)
					? Constants::QUESTION_EXTRASETTINGS_OTHER_PREFIX
					: ($this->normalizeNumericOptionId($answer) ?? $answer), $answers[$questionId]);
				if (count(array_unique($answerKeys, SORT_REGULAR)) !== $answersCount) {
					throw new \InvalidArgumentException(sprintf('Question "%s" can only have each answer once.', $question['text']));
				}
			} elseif ($answersCount !== 2 && $question['type'] === Constants::ANSWER_TYPE_DATE && isset($question['extraSettings']['dateRange'])) {
				// Check if date range questions have exactly two answers
				throw new \InvalidArgumentException(sprintf('Question "%s" can only have two answers.', $question['text']));
			} elseif ($answersCount !== 2 && $question['type'] === Constants::ANSWER_TYPE_TIME && isset($question['extraSettings']['timeRange'])) {
				// Check if date range questions have exactly two answers
				throw new \InvalidArgumentException(sprintf('Question "%s" can only have two answers.', $question['text']));
			} elseif ($answersCount > 1
						&& $question['type'] !== Constants::ANSWER_TYPE_FILE
						&& $question['type'] !== Constants::ANSWER_TYPE_GRID
						&& $question['type'] !== Constants::ANSWER_TYPE_RANKING
						&& $question['type'] !== Constants::ANSWER_TYPE_DATEPOLL
						&& !($question['type'] === Constants::ANSWER_TYPE_DATE && isset($question['extraSettings']['dateRange'])
						|| $question['type'] === Constants::ANSWER_TYPE_TIME && isset($question['extraSettings']['timeRange']))) {
				// Check if non-multiple questions have not more than one answer
				throw new \InvalidArgumentException(sprintf('Question "%s" can only have one answer.', $question['text']));
			}

			/*
			 * Validate answers for date/time questions
			 * If a date range is specified, validate all answers in the range
			 * Otherwise, validate the single answer for the date/time question
			 */
			if (in_array($question['type'], Constants::ANSWER_TYPES_DATETIME)) {
				$this->validateDateTime($answers[$questionId], Constants::ANSWER_PHPDATETIME_FORMAT[$question['type']], $question['text'] ?? null, $question['extraSettings'] ?? null);
			}

			if ($question['type'] === Constants::ANSWER_TYPE_DATEPOLL) {
				$this->validateDatePoll($question, $answers[$questionId], $submissionId);
			}

			// Check if all answers are within the possible options
			if (in_array($question['type'], Constants::ANSWER_TYPES_PREDEFINED)) {
				// Normalize option IDs once for consistent comparison (DB may return ints, request may send strings)
				$optionIds = $this->normalizeOptionIds($question['options'] ?? []);

				foreach ($answers[$questionId] as $answer) {
					// Handle linear scale questions
					if ($question['type'] === Constants::ANSWER_TYPE_LINEARSCALE) {
						$optionsLowest = $question['extraSettings']['optionsLowest'] ?? 1;
						$optionsHighest = $question['extraSettings']['optionsHighest'] ?? 5;
						$value = $this->normalizeNumericOptionId($answer);
						if ($value === null || $value < $optionsLowest || $value > $optionsHighest) {
							throw new \InvalidArgumentException(sprintf('The answer for question "%s" must be a whole number from %d to %d, written without leading zeros or a decimal point.', $question['text'], $optionsLowest, $optionsHighest));
						}
					}
					// Check if all grid rows, columns and values match the configured grid subtype
					elseif ($question['type'] === Constants::ANSWER_TYPE_GRID) {
						$this->validateGridQuestion($question, $answers[$questionId]);
					} elseif (self::isOtherAnswer($question, $answer)) {
						$otherAnswerText = substr($answer, strlen(Constants::QUESTION_EXTRASETTINGS_OTHER_PREFIX));
						if ($otherAnswerText === '') {
							if (in_array(true, array_column(is_array($question['extraSettings']['goTo'] ?? null) ? $question['extraSettings']['goTo'] : [], 'other'), true)) {
								throw new \InvalidArgumentException(sprintf('The answer "Other" for question "%s" needs a text.', $question['text']));
							}
						}
						$this->validateLengthRestriction($question, $otherAnswerText);
					}
					// Search corresponding option, return false if non-existent
					else {
						$answerId = $this->normalizeNumericOptionId($answer);
						if ($answerId === null || !in_array($answerId, $optionIds, true)) {
							throw new \InvalidArgumentException(sprintf('Answer "%s" for question "%s" is not a valid option.', is_scalar($answer) ? (string)$answer : gettype($answer), $question['text']));
						}
					}
				}
			}

			// Handle custom validation of short answers, empty answers are not stored so skip validation for them
			if ($question['type'] === Constants::ANSWER_TYPE_SHORT
				&& $answers[$questionId][0] !== ''
				&& !$this->validateShortQuestion($question, $answers[$questionId][0])) {
				throw new \InvalidArgumentException(sprintf('Invalid input for question "%s".', $question['text']));
			}

			if (in_array($question['type'], [Constants::ANSWER_TYPE_SHORT, Constants::ANSWER_TYPE_LONG], true)
				&& $answers[$questionId][0] !== '') {
				$this->validateRestrictions($question, $answers[$questionId][0]);
			}

			// Handle ranking questions: answers must be a permutation of all option IDs
			if ($question['type'] === Constants::ANSWER_TYPE_RANKING) {
				$optionIds = array_map(intval(...), array_column($question['options'] ?? [], 'id'));
				$rankedIds = array_map(intval(...), $answers[$questionId]);

				sort($optionIds);
				sort($rankedIds);

				if ($rankedIds !== $optionIds) {
					throw new \InvalidArgumentException(sprintf('Ranking for question "%s" must include all options exactly once.', $question['text']));
				}
			}

			// Handle color questions
			if (
				$question['type'] === Constants::ANSWER_TYPE_COLOR
				&& $answers[$questionId][0] !== ''
				&& !preg_match('/^#[a-f0-9]{6}$/i', (string)$answers[$questionId][0])
			) {
				throw new \InvalidArgumentException(sprintf('Invalid color string for question "%s".', $question['text']));
			}

			// Handle file questions
			if ($question['type'] === Constants::ANSWER_TYPE_FILE) {
				self::checkFilesCount($question, $answers[$questionId]);
			}
		}

		// Check for excess answers
		foreach ($answers as $id => $answerArray) {
			// Search corresponding question, return false if not found
			if (!in_array($id, array_column($questions, 'id'), true)) {
				throw new \InvalidArgumentException(sprintf('Answer for non-existent question with ID %s.', $id));
			}
		}

		return array_intersect_key($answers, array_flip(array_column($visibleQuestions, 'id')));
	}

	/**
	 * The questions on the path of the respondent: from the first question, each question leads to the target of its
	 * answer in `goTo`, else to its `next` target, else to the following question, until the end of the form.
	 * A target that is not a later question of the form counts as the following question.
	 * Leaving a section towards the following question or the end of the form goes to the `next` target of the section instead, if it has one.
	 * At a question that has no answer yet and a jump per answer past the following question, the path leaves the section:
	 * to the `next` target of the section, else to the following section, else it ends.
	 *
	 * @param array $questions the questions of the form in their order, with their options
	 * @param array $answers the answers by question id
	 * @return list<array> the questions on the path, in their order
	 */
	public static function getVisibleQuestions(array $questions, array $answers): array {
		$questions = array_values($questions);
		$positions = array_flip(array_column($questions, 'correlationId'));
		$visibleQuestions = [];
		$sectionNext = null;

		$position = 0;
		while ($position < count($questions)) {
			$question = $questions[$position];
			$visibleQuestions[] = $question;
			$toPosition = static fn (mixed $target): ?int => JumpHelper::isCorrelationId($target) && isset($positions[$target]) && $positions[$target] > $position ? $positions[$target] : null;

			if (($question['type'] ?? null) === Constants::ANSWER_TYPE_SECTION) {
				$next = $question['extraSettings']['next'] ?? null;
				$sectionNext = is_string($next) ? $next : null;
			}
			$answer = $answers[$question['id']] ?? [];
			if (self::awaitsAnswer($question, $answer, $position, $positions, count($questions))) {
				if ($sectionNext === Constants::JUMP_TARGET_SUBMIT) {
					break;
				}
				$exit = $toPosition($sectionNext) ?? self::getFollowingSection($questions, $position);
				if ($exit === null) {
					break;
				}
				$position = $exit;
				continue;
			}
			$target = self::getJumpTarget($question, $answer);
			if ($target === Constants::JUMP_TARGET_SUBMIT) {
				break;
			}
			$targetPosition = $toPosition($target);
			if ($targetPosition === null && $sectionNext !== null
				&& ($position + 1 === count($questions) || ($questions[$position + 1]['type'] ?? null) === Constants::ANSWER_TYPE_SECTION)) {
				if ($sectionNext === Constants::JUMP_TARGET_SUBMIT) {
					break;
				}
				$targetPosition = $toPosition($sectionNext);
			}
			$position = $targetPosition ?? $position + 1;
		}

		return $visibleQuestions;
	}

	/**
	 * Validate the files of a file answer: uploads must belong to the question, kept files must be its stored files
	 *
	 * @param array $question the file question
	 * @param list<array> $values the files of the answer
	 * @param array<int, Answer> $storedFiles the stored answers to the question by file id
	 * @param string $formOwnerId the owner of the form
	 * @param int $formId the form id
	 * @return list<array|Answer> the uploads as given, and the stored Answer of each kept file
	 * @throws \InvalidArgumentException if a file is invalid or does not exist anymore
	 */
	private function resolveFileAnswers(array $question, array $values, array $storedFiles, string $formOwnerId, int $formId): array {
		$resolved = [];
		$keptFileIds = [];
		foreach ($values as $value) {
			if (isset($value['uploadedFileId'])) {
				try {
					$uploadedFile = $this->uploadedFileMapper->getForSubmission(
						(int)$value['uploadedFileId'],
						$formId,
						$question['id'],
						$value['uploadToken'] ?? '',
					);
				} catch (DoesNotExistException) {
					throw self::missingFileError($value['fileName'] ?? $value['uploadedFileId'], $question);
				}
				if ($this->rootFolder->getUserFolder($formOwnerId)->getById($uploadedFile->getFileId()) === []) {
					throw self::missingFileError($value['fileName'] ?? $value['uploadedFileId'], $question);
				}
				$resolved[] = $value;
			} elseif (isset($value['fileId'])) {
				$fileId = $this->normalizeNumericOptionId($value['fileId']);
				$stored = $fileId === null ? null : ($storedFiles[$fileId] ?? null);
				if ($stored === null || !$this->ownerHasFile($formOwnerId, $fileId)) {
					throw self::missingFileError($value['fileName'] ?? $value['fileId'], $question);
				}
				if (isset($keptFileIds[$fileId])) {
					throw new \InvalidArgumentException(sprintf('Question "%s" can only have each file once.', $question['text']));
				}
				$keptFileIds[$fileId] = true;
				$resolved[] = $stored;
			} else {
				throw new \InvalidArgumentException(sprintf('Invalid answer for question "%s".', $question['text']));
			}
		}
		return $resolved;
	}

	private function ownerHasFile(string $formOwnerId, int $fileId): bool {
		return $this->rootFolder->getUserFolder($formOwnerId)->getFirstNodeById($fileId) !== null;
	}

	/**
	 * @throws \InvalidArgumentException if the answer has more files than the question allows
	 */
	private static function checkFilesCount(array $question, array $files): void {
		$maxAllowedFilesCount = $question['extraSettings']['maxAllowedFilesCount'] ?? 0;
		if ($maxAllowedFilesCount > 0 && count($files) > $maxAllowedFilesCount) {
			throw new \InvalidArgumentException(sprintf('Too many files uploaded for question "%s". Maximum allowed: %d', $question['text'], $maxAllowedFilesCount));
		}
	}

	private static function missingFileError(mixed $fileName, array $question): \InvalidArgumentException {
		return new \InvalidArgumentException(sprintf('File "%s" for question "%s" not exists anymore. Please delete and re-upload the file.', $fileName, $question['text']));
	}

	/**
	 * The questions on the path of the respondent, see getVisibleQuestions(), where questions the submit view does not show neither decide nor end the path with their jumps per answer
	 *
	 * @param array $questions the questions of the form in their order
	 * @param array $answers the answers by question id
	 * @return list<array> the questions on the path, in their order
	 */
	private static function getQuestionsOnPath(array $questions, array $answers): array {
		foreach ($questions as $key => $question) {
			if (!self::isShownToRespondents($question)) {
				unset($questions[$key]['extraSettings']['goTo']);
			}
		}
		return self::getVisibleQuestions($questions, $answers);
	}

	/**
	 * The position of the first section after a position, if there is one
	 *
	 * @param list<array> $questions the questions of the form in their order
	 * @param int $position the position to look after
	 */
	private static function getFollowingSection(array $questions, int $position): ?int {
		for ($index = $position + 1; $index < count($questions); $index++) {
			if (($questions[$index]['type'] ?? null) === Constants::ANSWER_TYPE_SECTION) {
				return $index;
			}
		}
		return null;
	}

	/**
	 * Whether the path waits for the answer to a question: the question has a jump per answer past the following question and no answer yet.
	 * A jump of the answer "Other" only counts while the question allows the answer "Other".
	 *
	 * @param array $question the question
	 * @param mixed $answer the values of the answer to the question
	 * @param int $position the position of the question
	 * @param array<string, int> $positions the positions by question correlation ID
	 * @param int $count the number of questions
	 */
	private static function awaitsAnswer(array $question, mixed $answer, int $position, array $positions, int $count): bool {
		$goTo = $question['extraSettings']['goTo'] ?? null;
		if (!is_array($goTo) || !isset(FormsService::getAllowedExtraSettings((string)($question['type'] ?? ''))['goTo'])) {
			return false;
		}
		$jumpsPastFollowingQuestion = false;
		foreach ($goTo as $jump) {
			if (is_array($jump) && ($jump['other'] ?? false) === true && empty($question['extraSettings']['allowOtherAnswer'])) {
				continue;
			}
			$target = is_array($jump) ? ($jump['target'] ?? null) : null;
			if ($target === Constants::JUMP_TARGET_SUBMIT) {
				$targetPosition = $count;
			} elseif (JumpHelper::isCorrelationId($target) && isset($positions[$target])) {
				$targetPosition = $positions[$target];
			} else {
				continue;
			}
			if ($targetPosition > $position + 1) {
				$jumpsPastFollowingQuestion = true;
				break;
			}
		}
		if (!$jumpsPastFollowingQuestion) {
			return false;
		}
		$value = is_array($answer) && array_is_list($answer) ? ($answer[0] ?? null) : null;
		return !(is_int($value) || is_float($value) || is_string($value)) || (string)$value === '';
	}

	/**
	 * The jump target of a question for its answer: the target of the `goTo` entry matching the first value of the answer, else `next` on question types with `next` other than sections
	 *
	 * @param array $question the question, with its options
	 * @param mixed $answer the values of the answer to the question
	 * @return ?string the target, `null` for the following question
	 */
	private static function getJumpTarget(array $question, mixed $answer): ?string {
		$extraSettings = $question['extraSettings'] ?? [];
		$value = is_array($answer) && array_is_list($answer) ? ($answer[0] ?? null) : null;

		if (is_int($value) || is_float($value) || is_string($value)) {
			$options = is_array($question['options'] ?? null) ? $question['options'] : [];
			$option = array_column($options, 'correlationId', 'id')[(string)$value] ?? null;
			foreach (is_array($extraSettings['goTo'] ?? null) ? $extraSettings['goTo'] : [] as $jump) {
				if ((isset($jump['option']) && $jump['option'] === $option)
					|| (($jump['other'] ?? false) === true && self::isOtherAnswer($question, $value))
					|| (isset($jump['value']) && ctype_digit((string)$value) && (int)$value === $jump['value'])) {
					$target = $jump['target'] ?? null;
					return is_string($target) ? $target : null;
				}
			}
		}

		$type = (string)($question['type'] ?? '');
		$next = $type !== Constants::ANSWER_TYPE_SECTION && isset(FormsService::getAllowedExtraSettings($type)['next']) ? ($extraSettings['next'] ?? null) : null;
		return is_string($next) ? $next : null;
	}

	/**
	 * Each datepoll answer names a slot and votes yes, no, or maybe.
	 * Maybe is only valid when the question allows it.
	 *
	 * @param array $question the question with its options and settings
	 * @param array<int|string, mixed> $votes slot id => vote
	 * @param ?int $submissionId Submission being edited, so its saved votes are not counted again
	 */
	private function validateDatePoll(array $question, array $votes, ?int $submissionId = null): void {
		if ($votes === []) {
			return;
		}

		if (array_is_list($votes)) {
			throw new \InvalidArgumentException(sprintf('Question "%s" votes must name an option.', $question['text']));
		}

		$optionIds = $this->normalizeOptionIds($question['options'] ?? []);
		$allowMaybe = !empty($question['extraSettings']['allowMaybe']);
		$yesLimit = $question['extraSettings']['yesLimitPerPerson'] ?? null;
		$yesCount = 0;

		foreach ($votes as $optionId => $vote) {
			$normalizedId = $this->normalizeNumericOptionId($optionId);
			if ($normalizedId === null || !in_array($normalizedId, $optionIds, true)) {
				throw new \InvalidArgumentException(sprintf('One of the options for question "%s" was removed. Refresh the page before submitting your answer.', $question['text']));
			}

			if (!is_string($vote) || !in_array($vote, Constants::DATEPOLL_VOTES, true)) {
				throw new \InvalidArgumentException(sprintf('Answer for question "%s" must be yes, no, or maybe.', $question['text']));
			}

			if ($vote === Constants::DATEPOLL_VOTE_MAYBE && !$allowMaybe) {
				throw new \InvalidArgumentException(sprintf('Question "%s" does not allow maybe.', $question['text']));
			}

			if ($vote === Constants::DATEPOLL_VOTE_YES) {
				$yesCount++;
			}
		}

		// An empty limit means unlimited. no and maybe do not count.
		if (is_int($yesLimit) && $yesCount > $yesLimit) {
			throw new \InvalidArgumentException(sprintf('Question "%s" allows at most %d yes.', $question['text'], $yesLimit));
		}

		$slotLimit = $question['extraSettings']['yesLimitPerSlot'] ?? null;
		if (!is_int($slotLimit)) {
			return;
		}

		$yesOptionIds = [];
		foreach ($votes as $optionId => $vote) {
			if ($vote !== Constants::DATEPOLL_VOTE_YES) {
				continue;
			}

			$normalizedId = $this->normalizeNumericOptionId($optionId);
			if ($normalizedId !== null) {
				$yesOptionIds[] = $normalizedId;
			}
		}
		if ($yesOptionIds === []) {
			return;
		}

		$storedYesByOption = $this->countStoredDatePollYesByOption((int)$question['id'], $submissionId);
		foreach ($yesOptionIds as $normalizedId) {
			$storedYes = $storedYesByOption[$normalizedId] ?? 0;
			if ($storedYes >= $slotLimit) {
				throw new \InvalidArgumentException(sprintf('Option "%s" already has %d yes.', $this->datePollSlotText($question, $normalizedId), $slotLimit));
			}
		}
	}

	/**
	 * Count stored yes votes for every slot of one datepoll question.
	 *
	 * @return array<int, int> slot id => yes votes
	 */
	private function countStoredDatePollYesByOption(int $questionId, ?int $submissionId): array {
		$counts = [];

		foreach ($this->answerMapper->findByQuestion($questionId) as $answer) {
			if ($submissionId !== null && $answer->getSubmissionId() === $submissionId) {
				continue;
			}

			$storedVotes = json_decode((string)$answer->getText(), true);
			if (!is_array($storedVotes)) {
				continue;
			}

			foreach ($storedVotes as $storedOptionId => $storedVote) {
				$normalizedId = $this->normalizeNumericOptionId($storedOptionId);
				if ($normalizedId !== null && $storedVote === Constants::DATEPOLL_VOTE_YES) {
					$counts[$normalizedId] = ($counts[$normalizedId] ?? 0) + 1;
				}
			}
		}

		return $counts;
	}

	private function datePollSlotText(array $question, int $optionId): string {
		foreach ($question['options'] ?? [] as $option) {
			if ($this->normalizeNumericOptionId($option['id'] ?? null) === $optionId) {
				$text = trim((string)($option['text'] ?? ''));
				if ($text !== '') {
					return $text;
				}
			}
		}

		return (string)$optionId;
	}

	/**
	 * Count stored yes votes again after a submission is saved.
	 * The check before saving can let two people take the last yes. The submission that pushes a slot over its limit is rejected.
	 *
	 * @param array<int, array<string, mixed>> $questions Questions of the form, including options and extra settings
	 * @param int $submissionId The submission that was just saved
	 * @throws \InvalidArgumentException The submission voted yes on a slot that is now over its limit
	 */
	public function enforceDatePollSlotLimit(array $questions, int $submissionId): void {
		foreach ($questions as $question) {
			if (($question['type'] ?? null) !== Constants::ANSWER_TYPE_DATEPOLL) {
				continue;
			}

			$slotLimit = $question['extraSettings']['yesLimitPerSlot'] ?? null;
			if (!is_int($slotLimit)) {
				continue;
			}

			$counts = [];
			$ownYes = [];
			foreach ($this->answerMapper->findByQuestion((int)$question['id']) as $answer) {
				$storedVotes = json_decode((string)$answer->getText(), true);
				if (!is_array($storedVotes)) {
					continue;
				}

				foreach ($storedVotes as $storedOptionId => $storedVote) {
					$normalizedId = $this->normalizeNumericOptionId($storedOptionId);
					if ($normalizedId === null || $storedVote !== Constants::DATEPOLL_VOTE_YES) {
						continue;
					}

					$counts[$normalizedId] = ($counts[$normalizedId] ?? 0) + 1;
					if ($answer->getSubmissionId() === $submissionId) {
						$ownYes[$normalizedId] = true;
					}
				}
			}

			foreach (array_keys($ownYes) as $optionId) {
				if (($counts[$optionId] ?? 0) > $slotLimit) {
					throw new \InvalidArgumentException(sprintf('Option "%s" already has %d yes.', $this->datePollSlotText($question, $optionId), $slotLimit));
				}
			}
		}
	}

	/**
	 * Validate correct date/time formats
	 * @param array $answers Array with date from answer
	 * @param string $format String with the format to validate
	 * @param string|null $text String with the title of the question
	 * @param array|null $extraSettings Array with extra settings for validation
	 */
	private function validateDateTime(array $answers, string $format, ?string $text = null, ?array $extraSettings = null): void {
		$previousDate = null;

		foreach ($answers as $dateStr) {
			$d = DateTime::createFromFormat($format, $dateStr);
			if (!$d || $d->format($format) !== $dateStr) {
				throw new \InvalidArgumentException(sprintf('Invalid date/time format for question "%s".', $text));
			}

			if ($previousDate !== null && $d < $previousDate) {
				throw new \InvalidArgumentException(sprintf('Date/time values for question "%s" must be in ascending order.', $text));
			}
			$previousDate = $d;

			if ($extraSettings) {
				$dateMin = isset($extraSettings['dateMin'])
					? (is_numeric($extraSettings['dateMin'])
						? DateTime::createFromFormat('!Y-m-d', (new DateTime('@' . (int)$extraSettings['dateMin']))
							->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'))
						: DateTime::createFromFormat('!' . $format, $extraSettings['dateMin']))
					: null;
				$dateMax = isset($extraSettings['dateMax'])
					? (is_numeric($extraSettings['dateMax'])
						? DateTime::createFromFormat('!Y-m-d', (new DateTime('@' . (int)$extraSettings['dateMax']))
							->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'))
						: DateTime::createFromFormat('!' . $format, $extraSettings['dateMax']))
					: null;
				$timeMin = isset($extraSettings['timeMin'])
					? DateTime::createFromFormat($format, $extraSettings['timeMin'])
					: null;
				$timeMax = isset($extraSettings['timeMax'])
					? DateTime::createFromFormat($format, $extraSettings['timeMax'])
					: null;

				$compareDate = ($dateMin !== null || $dateMax !== null)
					? (DateTime::createFromFormat('!' . $format, $dateStr) ?: $d)
					: $d;

				if (($dateMin instanceof \DateTimeInterface && $compareDate < $dateMin)
					|| ($dateMax instanceof \DateTimeInterface && $compareDate > $dateMax)
					|| ($timeMin instanceof \DateTimeInterface && $d < $timeMin)
					|| ($timeMax instanceof \DateTimeInterface && $d > $timeMax)
				) {
					throw new \InvalidArgumentException(sprintf('Date/time is not in the allowed range for question "%s".', $text));
				}
			}
		}
	}

	/**
	 * Validate short question answers if special validation types are set
	 */
	private function validateShortQuestion(array $question, string $data): bool {
		if (!isset($question['extraSettings']) || !isset($question['extraSettings']['validationType'])) {
			// No type defined, so fallback to 'text' => no special handling
			return true;
		}

		switch ($question['extraSettings']['validationType']) {
			case 'email':
				return $this->emailValidator->isValid($data);
			case 'number':
				return is_numeric($data) && is_finite((float)$data);
			case 'url':
				$url = parse_url($data);
				return is_array($url)
					&& in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true)
					&& preg_match('/^\S+$/u', $url['host'] ?? '') === 1;
			case 'phone':
				// some special characters are used (depending on the locale)
				$sanitized = str_replace([' ', '(', ')', '.', '/', '-', 'x'], '', $data);
				// allow leading + for international numbers
				if (str_starts_with($sanitized, '+')) {
					$sanitized = substr($sanitized, 1);
				}
				return preg_match('/^[0-9]{3,}$/', $sanitized) === 1;
			case 'regex':
				// empty regex matches everything
				if (!isset($question['extraSettings']['validationRegex'])) {
					return true;
				}
				return preg_match($question['extraSettings']['validationRegex'], $data) === 1;
			default:
				$this->logger->error('Invalid input type for question detected, please report this issue!', ['validationType' => $question['extraSettings']['validationType']]);
				// The result is just a non-validated text on the results, but not a fully declined submission. So no need to throw but simply return false here.
				return false;
		}
	}

	/**
	 * Check a text answer against the length limits of its question
	 *
	 * @param array $question the question
	 * @param string $answer the answer text
	 * @throws \InvalidArgumentException if the answer breaks the length limits
	 */
	private function validateLengthRestriction(array $question, string $answer): void {
		$lengthMin = $question['extraSettings']['lengthMin'] ?? null;
		$lengthMax = $question['extraSettings']['lengthMax'] ?? Constants::MAX_STRING_LENGTHS['answerText'];
		$length = mb_strlen($answer);
		if (($lengthMin !== null && $length < $lengthMin) || $length > $lengthMax) {
			throw new \InvalidArgumentException(sprintf('The answer for question "%s" must be from %d to %d characters long.', $question['text'], $lengthMin ?? 1, $lengthMax));
		}
	}

	/**
	 * Check a text answer against the length limits, the number restriction and the
	 * required or forbidden text of its question
	 *
	 * @param array $question the question
	 * @param string $answer the answer text
	 * @throws \InvalidArgumentException if the answer breaks one of the restrictions
	 */
	private function validateRestrictions(array $question, string $answer): void {
		$this->validateLengthRestriction($question, $answer);

		$numberMin = $question['extraSettings']['numberMin'] ?? null;
		$numberMax = $question['extraSettings']['numberMax'] ?? null;
		if (($numberMin !== null || $numberMax !== null) && is_numeric($answer)) {
			$inRange = ($numberMin === null || +$answer >= $numberMin) && ($numberMax === null || +$answer <= $numberMax);
			$exclude = ($question['extraSettings']['numberExclude'] ?? false) === true;
			if ($inRange === $exclude) {
				throw new \InvalidArgumentException(match (true) {
					$numberMin !== null && $numberMax !== null && $numberMin == $numberMax => sprintf($exclude ? 'The answer for question "%s" must not be %s.' : 'The answer for question "%s" must be %s.', $question['text'], $numberMin),
					$exclude && $numberMax === null => sprintf('The answer for question "%s" must be a number less than %s.', $question['text'], $numberMin),
					$exclude && $numberMin === null => sprintf('The answer for question "%s" must be a number greater than %s.', $question['text'], $numberMax),
					$exclude => sprintf('The answer for question "%s" must be a number outside %s to %s.', $question['text'], $numberMin, $numberMax),
					default => sprintf('The answer for question "%s" must be a number from %s to %s.', $question['text'], $numberMin ?? '-∞', $numberMax ?? '∞'),
				});
			}
		}
		if (($question['extraSettings']['numberInteger'] ?? false) === true && is_numeric($answer) && (!is_finite(+$answer) || floor(+$answer) != +$answer)) {
			throw new \InvalidArgumentException(sprintf('The answer for question "%s" must be a whole number.', $question['text']));
		}

		$textContains = $question['extraSettings']['textContains'] ?? null;
		if ($textContains !== null && mb_stripos($answer, $textContains) === false) {
			throw new \InvalidArgumentException(sprintf('The answer for question "%s" must contain "%s".', $question['text'], $textContains));
		}
		$textNotContains = $question['extraSettings']['textNotContains'] ?? null;
		if ($textNotContains !== null && mb_stripos($answer, $textNotContains) !== false) {
			throw new \InvalidArgumentException(sprintf('The answer for question "%s" must not contain "%s".', $question['text'], $textNotContains));
		}
	}

	private function validateGridQuestion(array $question, array $answers): void {
		$rowIds = $this->normalizeOptionIds($question['options'] ?? [], Constants::OPTION_TYPE_ROW);
		$columnIds = $this->normalizeOptionIds($question['options'] ?? [], Constants::OPTION_TYPE_COLUMN);
		$gridType = $question['extraSettings']['questionType'] ?? null;

		foreach ($answers as $rowId => $rowAnswer) {
			$normalizedRowId = $this->normalizeNumericOptionId($rowId);
			if ($normalizedRowId === null || !in_array($normalizedRowId, $rowIds, true)) {
				throw new \InvalidArgumentException(sprintf('Row "%s" for question "%s" is not a valid option.', $rowId, $question['text']));
			}

			if ($gridType === Constants::ANSWER_GRID_TYPE_RADIO) {
				$selectedColumnIds = [$rowAnswer];
			} elseif ($gridType === Constants::ANSWER_GRID_TYPE_CHECKBOX) {
				$selectedColumnIds = is_array($rowAnswer) ? $rowAnswer : [];
				if (!is_array($rowAnswer)) {
					throw new \InvalidArgumentException(sprintf('Invalid answer for question "%s".', $question['text']));
				}
			} elseif ($gridType === Constants::ANSWER_GRID_TYPE_NUMBER) {
				if (!is_array($rowAnswer)) {
					throw new \InvalidArgumentException(sprintf('Invalid answer for question "%s".', $question['text']));
				}

				foreach ($rowAnswer as $columnId => $value) {
					$normalizedColumnId = $this->normalizeNumericOptionId($columnId);
					if ($normalizedColumnId === null || !in_array($normalizedColumnId, $columnIds, true)) {
						throw new \InvalidArgumentException(sprintf('Column "%s" for question "%s" is not a valid option.', $columnId, $question['text']));
					}
					if ($value !== '' && (!is_numeric($value) || !is_finite((float)$value))) {
						throw new \InvalidArgumentException(sprintf('Answer "%s" for question "%s" must be a number.', is_scalar($value) ? (string)$value : gettype($value), $question['text']));
					}
					$this->validateLengthRestriction($question, (string)$value);
				}
				continue;
			} else {
				throw new \InvalidArgumentException(sprintf('Invalid grid type for question "%s".', $question['text']));
			}

			foreach ($selectedColumnIds as $columnId) {
				if (!in_array($this->normalizeNumericOptionId($columnId), $columnIds, true)) {
					throw new \InvalidArgumentException(sprintf('Column "%s" for question "%s" is not a valid option.', is_scalar($columnId) ? (string)$columnId : gettype($columnId), $question['text']));
				}
			}
		}
	}

	/**
	 * Whether the value is the answer "Other" of a question that allows it
	 *
	 * @param array $question the question
	 * @param mixed $answer a value of the answer
	 */
	public static function isOtherAnswer(array $question, mixed $answer): bool {
		return !empty($question['extraSettings']['allowOtherAnswer'])
			&& is_string($answer)
			&& str_starts_with($answer, Constants::QUESTION_EXTRASETTINGS_OTHER_PREFIX);
	}

	/**
	 * Whether the answer is a list of values: texts or numbers, uploaded files for file questions, or an object with the values by row for grid questions
	 *
	 * @param string $questionType the question type
	 * @param mixed $answer the answer
	 */
	private static function isListOfValues(string $questionType, mixed $answer): bool {
		if ($questionType === Constants::ANSWER_TYPE_GRID || $questionType === Constants::ANSWER_TYPE_DATEPOLL) {
			return is_array($answer);
		}
		if (!is_array($answer) || !array_is_list($answer)) {
			return false;
		}
		foreach ($answer as $value) {
			if ($questionType === Constants::ANSWER_TYPE_FILE ? !is_array($value) : !is_scalar($value)) {
				return false;
			}
		}
		return true;
	}

	private function normalizeNumericOptionId(mixed $value): ?int {
		if (is_int($value)) {
			return $value;
		}

		if (is_string($value) && ctype_digit($value) && (string)(int)$value === $value) {
			return (int)$value;
		}

		return null;
	}

	/**
	 * @param array<int, array{id?: mixed, optionType?: string}> $options
	 * @return list<int>
	 */
	private function normalizeOptionIds(array $options, ?string $optionType = null): array {
		$normalizedIds = [];

		foreach ($options as $option) {
			if ($optionType !== null && (($option['optionType'] ?? null) !== $optionType)) {
				continue;
			}

			$normalizedId = $this->normalizeNumericOptionId($option['id'] ?? null);
			if ($normalizedId !== null) {
				$normalizedIds[] = $normalizedId;
			}
		}

		return $normalizedIds;
	}

	/**
	 * Wrap a value so spreadsheet exports store it with a real cell type instead
	 * of text. $numberFormat is a built-in Excel format index applied to the cell,
	 * $stringValue is the plain-text representation used for CSV.
	 *
	 * @return array{typedValue: float|int, numberFormat: int|null, stringValue: string}
	 */
	private function typedCellValue(float|int $typedValue, ?int $numberFormat, string $stringValue): array {
		return ['typedValue' => $typedValue, 'numberFormat' => $numberFormat, 'stringValue' => $stringValue];
	}

	/**
	 * Convert an answer to a typed cell value where the question type maps to a
	 * spreadsheet type (number, date, time). Answers that cannot be converted -
	 * e.g. date ranges joined into a single string - keep their text form.
	 */
	private function answerExportValue(Question $question, mixed $answer): mixed {
		if (!is_string($answer) || $answer === '') {
			return $answer;
		}

		$questionType = $question->getType();
		if ($questionType === Constants::ANSWER_TYPE_SHORT) {
			return ($question->getExtraSettings()['validationType'] ?? null) === 'number' && is_numeric($answer) && is_finite((float)$answer)
				? $this->typedCellValue(+$answer, null, $answer)
				: $answer;
		}

		if ($questionType !== Constants::ANSWER_TYPE_DATE && $questionType !== Constants::ANSWER_TYPE_TIME) {
			return $answer;
		}

		$answerFormat = Constants::ANSWER_PHPDATETIME_FORMAT[$questionType];
		$dateTime = DateTime::createFromFormat('!' . $answerFormat, $answer, new DateTimeZone('UTC'));
		if ($dateTime === false || $dateTime->format($answerFormat) !== $answer) {
			return $answer;
		}

		if ($questionType === Constants::ANSWER_TYPE_DATE) {
			return $this->typedCellValue(ExcelDate::dateTimeToExcel($dateTime), NumberFormat::SHORT_DATE_INDEX, $answer);
		}

		// A time of day is stored as the fraction of a day
		$secondsOfDay = (int)$dateTime->format('H') * 3600 + (int)$dateTime->format('i') * 60 + (int)$dateTime->format('s');
		return $this->typedCellValue($secondsOfDay / 86400, self::NUMBER_FORMAT_TIME_INDEX, $answer);
	}

	private function setCellValue(Worksheet $activeWorksheet, int $column, int $row, mixed $value, string $fileFormat): void {
		// Typed values get a matching cell type/format for spreadsheet formats,
		// while CSV keeps their plain-text representation.
		if (is_array($value) && isset($value['typedValue'])) {
			if ($fileFormat === 'csv') {
				$activeWorksheet->getCell([$column, $row])
					->setValueExplicit($this->escapeCSV($value['stringValue']), DataType::TYPE_STRING);
			} else {
				$activeWorksheet->setCellValue([$column, $row], $value['typedValue']);
				if ($value['numberFormat'] !== null) {
					$activeWorksheet->getStyle([$column, $row])
						->getNumberFormat()
						->setBuiltInFormatCode($value['numberFormat']);
				}
			}
			return;
		}

		if (!is_string($value)) {
			$activeWorksheet->setCellValue([$column, $row], $value);
			return;
		}

		// CSV is escaped (not typed) to neutralise formula-triggering values when opened in a spreadsheet app.
		if ($fileFormat === 'csv') {
			$activeWorksheet->getCell([$column, $row])
				->setValueExplicit($this->escapeCSV($value), DataType::TYPE_STRING);
			return;
		}

		// Store numeric-looking answers (e.g. Radio labels "1"–"5") as numbers so they can be aggregated.
		// The round-trip check keeps values whose canonical numeric form would differ (leading-zero phone
		// numbers, "1e5", oversized ids, ...) as text, and the leading-character check preserves the
		// anti-formula protection for values starting with '=', '+', '-' or '@'.
		if (is_numeric($value)
			&& !in_array($value[0], ['=', '+', '-', '@'], true)
			&& (string)(+$value) === $value) {
			$activeWorksheet->setCellValue([$column, $row], +$value);
			return;
		}

		// Explicitly type as string so values that start with '=' are not interpreted as formulas.
		$activeWorksheet->getCell([$column, $row])
			->setValueExplicit($value, DataType::TYPE_STRING);
	}
}
