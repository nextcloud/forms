<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Service;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\FormMapper;
use OCA\Forms\Db\Option;
use OCA\Forms\Db\OptionMapper;
use OCA\Forms\Db\Question;
use OCA\Forms\Db\QuestionMapper;
use OCA\Forms\Helper\JumpHelper;
use OCA\Forms\Helper\TechnicalNameHelper;
use OCA\Forms\Model\ImportedForm;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;
use OCP\Security\Bruteforce\MaxDelayReached;

/**
 * Turns a form with its questions and options into an array and creates a form from such an array
 */
class FormSerializer {
	use TTransactional;

	public function __construct(
		private readonly FormMapper $formMapper,
		private readonly QuestionMapper $questionMapper,
		private readonly OptionMapper $optionMapper,
		private readonly FormsService $formsService,
		private readonly MediaService $mediaService,
		private readonly FormColorService $formColorService,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * The form with its questions and options, without its id, hash, owner and team. Questions and options keep their ids,
	 * as answers and `confirmationEmailQuestionId` refer to them. `isRequired` is the stored value, without the effect of a
	 * minimum number of options.
	 *
	 * @return array<string, mixed>
	 */
	public function serialize(Form $form): array {
		$formData = $form->read();
		$formData['questions'] = $this->formsService->getQuestions($form->getId());

		unset($formData['id'], $formData['hash'], $formData['ownerId'], $formData['teamId']);
		$isRequired = [];
		foreach ($this->questionMapper->findByForm($form->getId()) as $question) {
			$isRequired[$question->getId()] = (bool)$question->getIsRequired();
		}
		foreach ($formData['questions'] as $questionKey => $question) {
			$formData['questions'][$questionKey]['isRequired'] = $isRequired[$question['id']] ?? false;
			unset($formData['questions'][$questionKey]['formId']);
			foreach (array_keys($question['options']) as $optionKey) {
				unset($formData['questions'][$questionKey]['options'][$optionKey]['questionId']);
			}
		}

		return $formData;
	}

	/**
	 * Create a form with its questions and options. Correlation IDs and technical names are kept if they are valid and
	 * unique within the form, jumps if they are possible in it, and media and the header image if they are valid here.
	 * Either the whole form is created or nothing.
	 *
	 * @param array<string, mixed> $formData a form as returned by {@see serialize()}
	 * @param string $ownerId the user id of the owner
	 * @param ?\Closure(ImportedForm): void $afterInsert what to store with the form in the same transaction
	 */
	public function deserialize(array $formData, string $ownerId, ?\Closure $afterInsert = null): ImportedForm {
		$ignored = [];
		$formData = $this->withDetectedMedia($formData, $ignored);

		$form = new Form();
		$form->setHash($this->formsService->generateFormHash());
		$form->setTitle($formData['title']);
		$form->setDescription($formData['description']);
		$form->setOwnerId($ownerId);
		$form->setAccess($formData['access']);
		$form->setExpires($formData['expires']);
		$opens = (int)($formData['opens'] ?? 0);
		if ($opens !== 0 && !FormsService::areFormDatesValid($opens, (int)$formData['expires'])) {
			$ignored[] = 'opens';
			$opens = 0;
		}
		$form->setOpens($opens);
		$form->setIsAnonymous($formData['isAnonymous']);
		$form->setSubmitMultiple($formData['submitMultiple']);
		$form->setAllowEditSubmissions($formData['allowEditSubmissions']);
		$form->setShowExpiration($formData['showExpiration']);
		$submissionMessage = $formData['submissionMessage'] ?? null;
		if ($submissionMessage !== null && mb_strlen($submissionMessage) > Constants::MAX_STRING_LENGTHS['submissionMessage']) {
			$ignored[] = 'submissionMessage';
			$submissionMessage = null;
		}
		$form->setSubmissionMessage($submissionMessage);
		$form->setMaxSubmissions($formData['maxSubmissions'] ?? null);
		$form->setConfirmationEmailEnabled($formData['confirmationEmailEnabled'] ?? false);
		$form->setConfirmationEmailSubject($formData['confirmationEmailSubject'] ?? null);
		$form->setConfirmationEmailBody($formData['confirmationEmailBody'] ?? null);
		$form->setAllowComments($formData['allowComments'] ?? false);
		$form->setShuffleQuestions($formData['shuffleQuestions'] ?? false);
		$form->setShowProgressBar($formData['showProgressBar'] ?? false);
		$form->setState(in_array($formData['state'] ?? null, array_keys(Constants::FORM_STATE_NAMES), true) ? $formData['state'] : Constants::FORM_STATE_ACTIVE);
		$form->setDeletedAt(isset($formData['deletedAt']) ? (int)$formData['deletedAt'] : null);
		$form->setHeaderImage($formData['headerImage'] ?? null);
		$color = $formData['color'] ?? null;
		if ($form->getHeaderImage() === null && is_string($color) && preg_match('/^#[0-9a-f]{6}$/D', $color) === 1) {
			$form->setColor($color);
		} else {
			$this->formColorService->updateColor($form);
		}

		return $this->atomic(function () use ($form, $formData, $ignored, $afterInsert): ImportedForm {
			$imported = $this->insert($form, $formData, $ignored);
			if ($afterInsert !== null) {
				$afterInsert($imported);
			}
			return $imported;
		}, $this->db);
	}

	/**
	 * @param Form $form the form to insert
	 * @param array<string, mixed> $formData the serialized form
	 * @param list<string> $ignored
	 */
	private function insert(Form $form, array $formData, array $ignored): ImportedForm {
		$this->formMapper->insert($form);

		$questions = [];
		$questionIds = [];
		$questionNames = [];
		$correlationIds = [];
		$optionIds = [];
		$optionIdsByText = [];
		$optionIdsByCorrelationId = [];
		$optionCorrelationIds = [];
		foreach ($formData['questions'] as $questionData) {
			$question = $this->createQuestion($questionData, $form->getId(), $questionNames, $correlationIds);
			$questions[] = $question;
			$questionIds[$questionData['id']] = $question->getId();

			$questionOptions = [];
			$optionNames = [];
			foreach ($questionData['options'] as $optionData) {
				$option = $this->createOption($optionData, $question, $optionNames, $correlationIds);
				$questionOptions[] = (string)$option->getCorrelationId();
				if (in_array($questionData['type'], Constants::ANSWER_TYPES_OPTION_ID, true)) {
					$optionIdsByText[$question->getId()][(string)$option->getText()] ??= $option->getId();
					if ($option->getCorrelationId() !== null) {
						$optionIdsByCorrelationId[$question->getId()][$option->getCorrelationId()] = $option->getId();
					}
				}
				if (isset($optionData['id'])) {
					$optionIds[$optionData['id']] = $option->getId();
				}
			}
			$optionCorrelationIds[] = $questionOptions;
		}

		foreach (JumpHelper::removeInvalidJumpsOfCopies($questions, $optionCorrelationIds) as $question) {
			$this->questionMapper->update($question);
		}

		if (($formData['confirmationEmailQuestionId'] ?? null) !== null
			&& isset($questionIds[$formData['confirmationEmailQuestionId']])) {
			$form->setConfirmationEmailQuestionId($questionIds[$formData['confirmationEmailQuestionId']]);
			$this->formMapper->update($form);
		}

		return new ImportedForm($form, $questionIds, $optionIds, $optionIdsByText, $optionIdsByCorrelationId, $ignored);
	}

	/**
	 * The serialized form with the types of its media detected, without invalid media and without the media and header
	 * image that could not be looked up because of too many unknown share links
	 *
	 * @param array<string, mixed> $formData
	 * @param list<string> $ignored extended by the keys left out
	 * @return array<string, mixed>
	 */
	private function withDetectedMedia(array $formData, array &$ignored): array {
		$types = [];
		if (isset($formData['headerImage']) && !$this->isHeaderImageValid($formData['headerImage'])) {
			$ignored[] = 'headerImage';
			$formData['headerImage'] = null;
		}
		foreach ($formData['questions'] as $questionKey => $question) {
			if (array_key_exists('media', $question['extraSettings'])) {
				$media = $this->detectMedia($question['extraSettings']['media'], $types, 'questions.extraSettings.media', $ignored);
				if ($media === null) {
					unset($formData['questions'][$questionKey]['extraSettings']['media']);
				} else {
					$formData['questions'][$questionKey]['extraSettings']['media'] = $media;
				}
			}
			$optionMedia = in_array($question['type'], Constants::ANSWER_TYPES_OPTION_MEDIA, true);
			foreach ($question['options'] as $optionKey => $option) {
				if (isset($option['media'])) {
					$formData['questions'][$questionKey]['options'][$optionKey]['media'] = $optionMedia
						? $this->detectMedia($option['media'], $types, 'questions.options.media', $ignored)
						: null;
				}
			}
		}
		return $formData;
	}

	private function isHeaderImageValid(mixed $headerImage): bool {
		try {
			return $this->mediaService->isHeaderImageValid($headerImage);
		} catch (MaxDelayReached) {
			return false;
		}
	}

	/**
	 * @param array<string, array{?string}> $types the types of the addresses looked up so far
	 * @param string $key what to add to the ignored keys if the media was not looked up, or had a type and cannot be shown here
	 * @param list<string> $ignored
	 * @return ?array<string, mixed> the media with its type, or null if it is invalid or was not looked up
	 */
	private function detectMedia(mixed $media, array &$types, string $key, array &$ignored): ?array {
		if (!is_array($media) || !FormsService::isMediaValid($media)) {
			return null;
		}
		try {
			$types[$media['url'] ?? ''] ??= [$this->mediaService->withDetectedType(['media' => $media])['media']['type'] ?? null];
			$detected = array_replace($media, ['type' => $types[$media['url'] ?? ''][0]]);
			unset($detected['editable']);
		} catch (MaxDelayReached) {
			$detected = null;
		}
		if (($detected['type'] ?? null) === null && ($detected === null || isset($media['type'])) && !in_array($key, $ignored, true)) {
			$ignored[] = $key;
		}
		return $detected;
	}

	/**
	 * @param array<string, mixed> $questionData the serialized question
	 * @param array<string, true> $names names of the other questions, extended by the one of this question
	 * @param array<string, true> $correlationIds correlation IDs used in the form, extended by the one of this question
	 */
	private function createQuestion(array $questionData, int $formId, array &$names, array &$correlationIds): Question {
		$question = new Question();
		$question->setCorrelationId(self::importedCorrelationId($questionData['correlationId'] ?? null, $correlationIds));
		$question->setFormId($formId);
		$question->setOrder($questionData['order']);
		$question->setType($questionData['type']);
		$question->setIsRequired($questionData['isRequired']);
		$question->setText($questionData['text']);
		$question->setName(self::importedName($questionData['name'] ?? null, $names));
		$question->setDescription($questionData['description']);
		$question->setExtraSettings($questionData['extraSettings']);

		$this->questionMapper->insert($question);
		return $question;
	}

	/**
	 * @param array<string, mixed> $optionData the serialized option
	 * @param array<string, true> $names names of the other options of the question, extended by the one of this option
	 * @param array<string, true> $correlationIds correlation IDs used in the form, extended by the one of this option
	 */
	private function createOption(array $optionData, Question $question, array &$names, array &$correlationIds): Option {
		$option = new Option();
		$option->setCorrelationId(self::importedCorrelationId($optionData['correlationId'] ?? null, $correlationIds));
		$option->setQuestionId($question->getId());
		$option->setText($optionData['text']);
		$option->setName($question->getType() === Constants::ANSWER_TYPE_DATEPOLL ? '' : self::importedName($optionData['name'] ?? null, $names, TechnicalNameHelper::RESERVED_OPTION_NAMES));
		$option->setOrder($optionData['order'] ?? null);
		$option->setOptionType($optionData['optionType'] ?? null);
		if (isset($optionData['media'])) {
			$option->setMedia($optionData['media']);
		}

		$this->optionMapper->insert($option);
		return $option;
	}

	/**
	 * @param array<string, true> $taken names already used among the siblings, extended by the returned one
	 * @param list<string> $reserved names that are not allowed
	 * @return string the serialized technical name, or empty if it is no string, breaks the rule, is reserved or already used
	 */
	private static function importedName(mixed $name, array &$taken, array $reserved = []): string {
		if (!is_string($name) || !TechnicalNameHelper::isValid($name) || isset($taken[$name]) || in_array($name, $reserved, true)) {
			return '';
		}
		$taken[$name] = true;
		return $name;
	}

	/**
	 * @param array<string, true> $seen correlation IDs already used in the form, extended by the returned one
	 * @return string|null the serialized correlation ID, or null so that a new one is assigned if it is no correlation ID,
	 *                     the nil UUID or already used in the form
	 */
	private static function importedCorrelationId(mixed $correlationId, array &$seen): ?string {
		if (!JumpHelper::isCorrelationId($correlationId) || $correlationId === '00000000-0000-0000-0000-000000000000' || isset($seen[$correlationId])) {
			return null;
		}
		$seen[$correlationId] = true;
		return $correlationId;
	}
}
