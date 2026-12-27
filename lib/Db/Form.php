<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Db;

use OCA\Forms\Constants;
use OCA\Forms\ResponseDefinitions;
use OCP\AppFramework\Db\Entity;

/**
 * @psalm-import-type FormsAccess from ResponseDefinitions
 * @psalm-import-type FormsHeaderImage from ResponseDefinitions
 * @method string getHash()
 * @method void setHash(string $value)
 * @method string getTitle()
 * @method void setTitle(string $value)
 * @method string getDescription()
 * @method void setDescription(string $value)
 * @method string getOwnerId()
 * @method void setOwnerId(string $value)
 * @method string|null getTeamId()
 * @method void setTeamId(string|null $value)
 * @method string|null getCreatedBy()
 * @method void setCreatedBy(string|null $value)
 * @method int|null getFileId()
 * @method void setFileId(int|null $value)
 * @method string|null getFileFormat()
 * @method void setFileFormat(string|null $value)
 * @method bool|null getFileTechnicalKeys()
 * @method void setFileTechnicalKeys(bool|null $value)
 * @method int getCreated()
 * @method void setCreated(int $value)
 * @method int getExpires()
 * @method void setExpires(int $value)
 * @method int getOpens()
 * @method void setOpens(int $value)
 * @method int getIsAnonymous()
 * @method void setIsAnonymous(bool $value)
 * @method int getSubmitMultiple()
 * @method void setSubmitMultiple(bool $value)
 * @method int getAllowEditSubmissions()
 * @method void setAllowEditSubmissions(bool $value)
 * @method int getShowExpiration()
 * @method void setShowExpiration(bool $value)
 * @method int getLastUpdated()
 * @method void setLastUpdated(int $value)
 * @method string|null getSubmissionMessage()
 * @method void setSubmissionMessage(string|null $value)
 * @method int getState()
 * @psalm-method 0|1|2 getState()
 * @method void setState(int|null $value)
 * @psalm-method void setState(0|1|2|null $value)
 * @method int getAccessEnum()
 * @method void setAccessEnum(int $value)
 * @method string getLockedBy()
 * @method void setLockedBy(string|null $value)
 * @method int getLockedUntil()
 * @method int|null getMaxSubmissions()
 * @method void setMaxSubmissions(int|null $value)
 * @method void setLockedUntil(int|null $value)
 * @method bool getConfirmationEmailEnabled()
 * @method void setConfirmationEmailEnabled(bool $value)
 * @method string|null getConfirmationEmailSubject()
 * @method void setConfirmationEmailSubject(string|null $value)
 * @method string|null getConfirmationEmailBody()
 * @method void setConfirmationEmailBody(string|null $value)
 * @method int|null getConfirmationEmailQuestionId()
 * @method void setConfirmationEmailQuestionId(int|null $value)
 * @method bool getAllowComments()
 * @method void setAllowComments(bool $value)
 * @method bool getShuffleQuestions()
 * @method void setShuffleQuestions(bool $value)
 * @method bool getShowProgressBar()
 * @method void setShowProgressBar(bool $value)
 * @method string|null getHeaderImageJson()
 * @method void setHeaderImageJson(string|null $value)
 * @method int|null getDeletedAt()
 * @method void setDeletedAt(int|null $value)
 * @method string|null getColor()
 * @method void setColor(string|null $value)
 */
class Form extends Entity {
	protected string $hash = '';
	protected ?string $title = null;
	protected ?string $description = null;
	protected string $ownerId = '';
	protected ?string $teamId = null;
	protected ?string $createdBy = null;
	protected ?int $fileId = null;
	protected ?string $fileFormat = null;
	protected ?bool $fileTechnicalKeys = false;
	protected ?int $accessEnum = null;
	protected ?int $created = null;
	protected ?int $expires = 0;
	protected int $opens = 0;
	protected ?bool $isAnonymous = false;
	protected ?bool $submitMultiple = false;
	protected ?bool $allowEditSubmissions = false;
	protected ?bool $showExpiration = false;
	protected ?string $submissionMessage = null;
	protected ?int $lastUpdated = 0;
	protected int $state = 0;
	protected ?string $lockedBy = null;
	protected ?int $lockedUntil = null;
	protected ?int $maxSubmissions = null;
	protected ?bool $confirmationEmailEnabled = false;
	protected ?string $confirmationEmailSubject = null;
	protected ?string $confirmationEmailBody = null;
	protected ?int $confirmationEmailQuestionId = null;
	protected ?bool $allowComments = false;
	protected ?bool $shuffleQuestions = false;
	protected ?bool $showProgressBar = false;
	protected ?string $headerImageJson = null;
	protected ?int $deletedAt = null;
	protected ?string $color = null;

	/**
	 * Form constructor.
	 */
	public function __construct() {
		$this->addType('hash', 'string');
		$this->addType('title', 'string');
		$this->addType('description', 'string');
		$this->addType('ownerId', 'string');
		$this->addType('teamId', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('fileId', 'integer');
		$this->addType('fileFormat', 'string');
		$this->addType('fileTechnicalKeys', 'boolean');
		$this->addType('accessEnum', 'integer');
		$this->addType('created', 'integer');
		$this->addType('expires', 'integer');
		$this->addType('opens', 'integer');
		$this->addType('isAnonymous', 'boolean');
		$this->addType('submitMultiple', 'boolean');
		$this->addType('allowEditSubmissions', 'boolean');
		$this->addType('showExpiration', 'boolean');
		$this->addType('lastUpdated', 'integer');
		$this->addType('state', 'integer');
		$this->addType('lockedBy', 'string');
		$this->addType('lockedUntil', 'integer');
		$this->addType('maxSubmissions', 'integer');
		$this->addType('confirmationEmailEnabled', 'boolean');
		$this->addType('confirmationEmailSubject', 'string');
		$this->addType('confirmationEmailBody', 'string');
		$this->addType('confirmationEmailQuestionId', 'integer');
		$this->addType('allowComments', 'boolean');
		$this->addType('shuffleQuestions', 'boolean');
		$this->addType('showProgressBar', 'boolean');
		$this->addType('headerImageJson', 'string');
		$this->addType('deletedAt', 'integer');
		$this->addType('color', 'string');
	}

	/**
	 * Lock the form until its files have been moved to where it stores them now. Nobody holds this lock, so no user can lift it.
	 */
	public function lockForMovingFiles(): void {
		$this->setLockedBy(null);
		$this->setLockedUntil(0);
	}

	/**
	 * Whether the files of the form still have to be moved to where it stores them now
	 */
	public function isMovingFiles(): bool {
		return $this->getLockedUntil() === 0 && $this->getLockedBy() === null;
	}

	/**
	 * @return ?FormsHeaderImage the header image, or null for none
	 */
	public function getHeaderImage(): ?array {
		$json = $this->getHeaderImageJson();
		return $json ? json_decode($json, true, 512, JSON_THROW_ON_ERROR) : null;
	}

	/**
	 * @param ?FormsHeaderImage $headerImage the header image, or null for none
	 */
	public function setHeaderImage(?array $headerImage): void {
		$this->setHeaderImageJson($headerImage === null ? null : json_encode($headerImage, JSON_THROW_ON_ERROR));
	}

	// JSON-Decoding of access-column.

	/**
	 * @return FormsAccess
	 */
	public function getAccess(): array {
		$accessEnum = $this->getAccessEnum();
		$access = [];

		switch ($accessEnum) {
			case Constants::FORM_ACCESS_NOPUBLICSHARE:
				$access['permitAllUsers'] = false;
				$access['showToAllUsers'] = false;
				break;
			case Constants::FORM_ACCESS_PERMITALLUSERS:
				$access['permitAllUsers'] = true;
				$access['showToAllUsers'] = false;
				break;
			case Constants::FORM_ACCESS_SHOWTOALLUSERS:
				$access['permitAllUsers'] = true;
				$access['showToAllUsers'] = true;
				break;
		}

		return $access;
	}

	// JSON-Encoding of access-column.

	/**
	 * @param FormsAccess $access
	 */
	public function setAccess(array $access): void {
		// No further permissions -> 0
		// Permit all users, but don't show in navigation -> 1
		// Permit all users and show in navigation -> 2
		if (!$access['permitAllUsers']) {
			// no permit means no public share
			$value = Constants::FORM_ACCESS_NOPUBLICSHARE;
		} elseif ($access['showToAllUsers']) {
			// permit all + show to all
			$value = Constants::FORM_ACCESS_SHOWTOALLUSERS;
		} else {
			// only permit all but not shown to all
			$value = Constants::FORM_ACCESS_PERMITALLUSERS;
		}

		$this->setAccessEnum($value);
	}

	/**
	 * @return array{
	 *   id: int,
	 *   hash: string,
	 *   title: string,
	 *   description: string,
	 *   ownerId: string,
	 *   teamId: ?string,
	 *   fileId: ?int,
	 *   fileFormat: ?string,
	 *   fileTechnicalKeys: bool,
	 *   created: int,
	 *   access: FormsAccess,
	 *   expires: int,
	 *   opens: int,
	 *   isAnonymous: bool,
	 *   submitMultiple: bool,
	 *   allowEditSubmissions: bool,
	 *   showExpiration: bool,
	 *   lastUpdated: int,
	 *   submissionMessage: ?string,
	 *   state: 0|1|2,
	 *   lockedBy: ?string,
	 *   lockedUntil: ?int,
	 *   maxSubmissions: ?int,
	 *   confirmationEmailEnabled: bool,
	 *   confirmationEmailSubject: ?string,
	 *   confirmationEmailBody: ?string,
	 *   confirmationEmailQuestionId: ?int,
	 *   allowComments: bool,
	 *   shuffleQuestions: bool,
	 *   showProgressBar: bool,
	 *   headerImage: ?FormsHeaderImage,
	 *   deletedAt: ?int,
	 *   color: ?string,
	 *  }
	 */
	public function read() {
		return [
			'id' => $this->getId(),
			'hash' => $this->getHash(),
			'title' => (string)$this->getTitle(),
			'description' => (string)$this->getDescription(),
			'ownerId' => $this->getOwnerId(),
			'teamId' => $this->getTeamId(),
			'fileId' => $this->getFileId(),
			'fileFormat' => $this->getFileFormat(),
			'fileTechnicalKeys' => (bool)$this->getFileTechnicalKeys(),
			'created' => $this->getCreated(),
			'access' => $this->getAccess(),
			'expires' => (int)$this->getExpires(),
			'opens' => (int)$this->getOpens(),
			'isAnonymous' => (bool)$this->getIsAnonymous(),
			'submitMultiple' => (bool)$this->getSubmitMultiple(),
			'allowEditSubmissions' => (bool)$this->getAllowEditSubmissions(),
			'showExpiration' => (bool)$this->getShowExpiration(),
			'lastUpdated' => (int)$this->getLastUpdated(),
			'submissionMessage' => $this->getSubmissionMessage(),
			'state' => $this->getState(),
			'lockedBy' => $this->getLockedBy(),
			'lockedUntil' => $this->getLockedUntil(),
			'maxSubmissions' => $this->getMaxSubmissions(),
			'confirmationEmailEnabled' => (bool)$this->getConfirmationEmailEnabled(),
			'confirmationEmailSubject' => $this->getConfirmationEmailSubject(),
			'confirmationEmailBody' => $this->getConfirmationEmailBody(),
			'confirmationEmailQuestionId' => $this->getConfirmationEmailQuestionId(),
			'allowComments' => (bool)$this->getAllowComments(),
			'shuffleQuestions' => (bool)$this->getShuffleQuestions(),
			'showProgressBar' => (bool)$this->getShowProgressBar(),
			'headerImage' => $this->getHeaderImage(),
			'deletedAt' => $this->getDeletedAt(),
			'color' => $this->getColor(),
		];
	}
}
