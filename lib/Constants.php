<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms;

use OCP\Share\IShare;

class Constants {
	/**
	 * Used AppConfig Keys
	 */
	public const CONFIG_KEY_ALLOWPERMITALL = 'allowPermitAll';
	public const CONFIG_KEY_ALLOWPUBLICLINK = 'allowPublicLink';
	public const CONFIG_KEY_ALLOWCUSTOMPUBLICTOKEN = 'allowCustomPublicShareTokens';
	public const CONFIG_KEY_ALLOWSHOWTOALL = 'allowShowToAll';
	public const CONFIG_KEY_CREATIONALLOWEDGROUPS = 'creationAllowedGroups';
	public const CONFIG_KEY_RESTRICTCREATION = 'restrictCreation';
	public const CONFIG_KEY_ALLOWCONFIRMATIONEMAIL = 'allowConfirmationEmail';
	public const CONFIG_KEY_CONFIRMATIONEMAILRATELIMIT = 'confirmationEmailRateLimit';
	public const CONFIG_KEY_ALLOWCOMMENTS = 'allowComments';
	public const CONFIG_KEY_ALLOWRESULTWEBHOOK = 'allowResultWebhook';
	public const CONFIG_KEY_RESULTWEBHOOKALLOWEDHOSTS = 'resultWebhookAllowedHosts';
	public const CONFIG_KEY_RESULTWEBHOOKALLOWEDGROUPS = 'resultWebhookAllowedGroups';
	public const CONFIG_KEY_RESULTWEBHOOKTIMEOUT = 'resultWebhookTimeout';
	public const CONFIG_KEYS = [
		self::CONFIG_KEY_ALLOWPERMITALL,
		self::CONFIG_KEY_ALLOWPUBLICLINK,
		self::CONFIG_KEY_ALLOWCUSTOMPUBLICTOKEN,
		self::CONFIG_KEY_ALLOWSHOWTOALL,
		self::CONFIG_KEY_CREATIONALLOWEDGROUPS,
		self::CONFIG_KEY_RESTRICTCREATION,
		self::CONFIG_KEY_ALLOWCONFIRMATIONEMAIL,
		self::CONFIG_KEY_CONFIRMATIONEMAILRATELIMIT,
		self::CONFIG_KEY_ALLOWCOMMENTS,
		self::CONFIG_KEY_ALLOWRESULTWEBHOOK,
		self::CONFIG_KEY_RESULTWEBHOOKALLOWEDHOSTS,
		self::CONFIG_KEY_RESULTWEBHOOKALLOWEDGROUPS,
		self::CONFIG_KEY_RESULTWEBHOOKTIMEOUT,
	];
	public const CONFIG_KEY_TYPES = [
		self::CONFIG_KEY_ALLOWPERMITALL => 'bool',
		self::CONFIG_KEY_ALLOWPUBLICLINK => 'bool',
		self::CONFIG_KEY_ALLOWCUSTOMPUBLICTOKEN => 'bool',
		self::CONFIG_KEY_ALLOWSHOWTOALL => 'bool',
		self::CONFIG_KEY_RESTRICTCREATION => 'bool',
		self::CONFIG_KEY_ALLOWCONFIRMATIONEMAIL => 'bool',
		self::CONFIG_KEY_CREATIONALLOWEDGROUPS => 'array',
		self::CONFIG_KEY_CONFIRMATIONEMAILRATELIMIT => 'int',
		self::CONFIG_KEY_ALLOWCOMMENTS => 'bool',
		self::CONFIG_KEY_ALLOWRESULTWEBHOOK => 'bool',
		self::CONFIG_KEY_RESULTWEBHOOKALLOWEDHOSTS => 'array',
		self::CONFIG_KEY_RESULTWEBHOOKALLOWEDGROUPS => 'array',
		self::CONFIG_KEY_RESULTWEBHOOKTIMEOUT => 'int',
	];

	/**
	 * Result webhook limits. The timeout is in seconds and covers connecting and the whole request.
	 */
	public const RESULT_WEBHOOK_DEFAULT_TIMEOUT = 5;
	public const RESULT_WEBHOOK_MAX_TIMEOUT = 15;
	public const RESULT_WEBHOOK_MAX_RESPONSE_BYTES = 65536;
	public const RESULT_WEBHOOK_MAX_MESSAGE_BYTES = 8192;
	/** Seconds a respondent has to fetch the result before a background job calls the webhook instead */
	public const RESULT_WEBHOOK_TOKEN_TTL = 120;

	/**
	 * Outcome of a result webhook call: it processed the submission, accepted it to process it
	 * further on its own (HTTP 202), or failed. `pending` while an earlier request is still waiting.
	 */
	public const RESULT_STATUS_PROCESSED = 'processed';
	public const RESULT_STATUS_STARTED = 'started';
	public const RESULT_STATUS_FAILED = 'failed';
	public const RESULT_STATUS_PENDING = 'pending';

	public const PUBLIC_SHARE_TOKEN_MIN_LENGTH = 1;
	public const PUBLIC_SHARE_TOKEN_MAX_LENGTH = 256;
	public const PUBLIC_SHARE_HASH_REQUIREMENT = '[a-zA-Z0-9]{' . self::PUBLIC_SHARE_TOKEN_MIN_LENGTH . ',' . self::PUBLIC_SHARE_TOKEN_MAX_LENGTH . '}';

	/**
	 * Maximum String lengths, the database is set to store.
	 */
	public const MAX_STRING_LENGTHS = [
		'formTitle' => 256,
		'formDescription' => 8192,
		'submissionMessage' => 2048,
		'confirmationEmailSubject' => 255,
		'confirmationEmailBody' => 8192,
		'questionText' => 2048,
		'questionDescription' => 4096,
		'optionText' => 1024,
		'answerText' => 4096,
		'resultWebhookUrl' => 2048,
		'resultWebhookSecret' => 255,
	];

	/**
	 * State flags of a form
	 */
	public const FORM_STATE_ACTIVE = 0;
	public const FORM_STATE_CLOSED = 1;
	public const FORM_STATE_ARCHIVED = 2;

	/**
	 * Names of the form states, used in the audit log
	 */
	public const FORM_STATE_NAMES = [
		self::FORM_STATE_ACTIVE => 'active',
		self::FORM_STATE_CLOSED => 'closed',
		self::FORM_STATE_ARCHIVED => 'archived',
	];

	/**
	 * Access flags of a form
	 */
	public const FORM_ACCESS_NOPUBLICSHARE = 0;
	public const FORM_ACCESS_PERMITALLUSERS = 1;
	public const FORM_ACCESS_SHOWTOALLUSERS = 2;
	/** @deprecated 5.0.0 still needed for Migrations */
	public const FORM_ACCESS_LEGACYLINK = 3;
	public const FORM_ACCESS_ARRAY_PERMIT = [
		self::FORM_ACCESS_PERMITALLUSERS,
	];
	public const FORM_ACCESS_ARRAY_SHOWN = [
		self::FORM_ACCESS_SHOWTOALLUSERS,
	];

	/**
	 * !! Keep in sync with src/models/AnswerTypes.js !!
	 */

	// Available AnswerTypes
	public const ANSWER_TYPE_COLOR = 'color';
	public const ANSWER_TYPE_DATE = 'date';
	public const ANSWER_TYPE_DATETIME = 'datetime';
	public const ANSWER_TYPE_DROPDOWN = 'dropdown';
	public const ANSWER_TYPE_FILE = 'file';
	public const ANSWER_TYPE_GRID = 'grid';
	public const ANSWER_TYPE_LINEARSCALE = 'linearscale';
	public const ANSWER_TYPE_LONG = 'long';
	public const ANSWER_TYPE_MULTIPLE = 'multiple';
	public const ANSWER_TYPE_MULTIPLEUNIQUE = 'multiple_unique';
	public const ANSWER_TYPE_RANKING = 'ranking';
	public const ANSWER_TYPE_SHORT = 'short';
	public const ANSWER_TYPE_TIME = 'time';

	public const ANSWER_GRID_TYPE_CHECKBOX = 'checkbox';
	public const ANSWER_GRID_TYPE_NUMBER = 'number';
	public const ANSWER_GRID_TYPE_RADIO = 'radio';

	public const ANSWER_LINEARSCALE_TYPE_RATING = 'rating';
	public const ANSWER_LINEARSCALE_TYPE_PROMOTER = 'promoter';

	// Option types
	public const OPTION_TYPE_CHOICE = 'choice';
	public const OPTION_TYPE_ROW = 'row';
	public const OPTION_TYPE_COLUMN = 'column';

	/**
	 * The option types each question type takes; question types not listed take no options
	 */
	public const OPTION_TYPES_PER_ANSWER_TYPE = [
		self::ANSWER_TYPE_DROPDOWN => [self::OPTION_TYPE_CHOICE],
		self::ANSWER_TYPE_MULTIPLE => [self::OPTION_TYPE_CHOICE],
		self::ANSWER_TYPE_MULTIPLEUNIQUE => [self::OPTION_TYPE_CHOICE],
		self::ANSWER_TYPE_RANKING => [self::OPTION_TYPE_CHOICE],
		self::ANSWER_TYPE_GRID => [self::OPTION_TYPE_ROW, self::OPTION_TYPE_COLUMN],
	];

	// All AnswerTypes
	public const ANSWER_TYPES = [
		self::ANSWER_TYPE_COLOR,
		self::ANSWER_TYPE_DATE,
		self::ANSWER_TYPE_DATETIME,
		self::ANSWER_TYPE_DROPDOWN,
		self::ANSWER_TYPE_FILE,
		self::ANSWER_TYPE_GRID,
		self::ANSWER_TYPE_LINEARSCALE,
		self::ANSWER_TYPE_LONG,
		self::ANSWER_TYPE_MULTIPLE,
		self::ANSWER_TYPE_MULTIPLEUNIQUE,
		self::ANSWER_TYPE_RANKING,
		self::ANSWER_TYPE_SHORT,
		self::ANSWER_TYPE_TIME,
	];

	// AnswerTypes, that need/have predefined Options
	public const ANSWER_TYPES_PREDEFINED = [
		self::ANSWER_TYPE_DROPDOWN,
		self::ANSWER_TYPE_LINEARSCALE,
		self::ANSWER_TYPE_GRID,
		self::ANSWER_TYPE_MULTIPLE,
		self::ANSWER_TYPE_MULTIPLEUNIQUE,
		self::ANSWER_TYPE_RANKING,
	];

	// AnswerTypes for date/time questions
	public const ANSWER_TYPES_DATETIME = [
		self::ANSWER_TYPE_DATE,
		self::ANSWER_TYPE_DATETIME,
		self::ANSWER_TYPE_TIME
	];

	// Formats for AnswerTypes date/datetime/time
	public const ANSWER_PHPDATETIME_FORMAT = [
		self::ANSWER_TYPE_DATE => 'Y-m-d',
		self::ANSWER_TYPE_DATETIME => 'Y-m-d H:i',
		self::ANSWER_TYPE_TIME => 'H:i'
	];

	/**
	 * !! Keep in sync with src/models/ValidationTypes.js !!
	 */

	// Allowed short input types
	public const SHORT_INPUT_TYPES = [
		'phone',
		'email',
		'regex',
		'number'
	];

	// This are allowed extra settings
	public const EXTRA_SETTINGS_DROPDOWN = [
		'allowOtherAnswer' => ['boolean'],
		'shuffleOptions' => ['boolean'],
	];

	public const EXTRA_SETTINGS_MULTIPLE = [
		'allowOtherAnswer' => ['boolean'],
		'optionsLimitMax' => ['integer'],
		'optionsLimitMin' => ['integer'],
		'shuffleOptions' => ['boolean'],
	];

	public const EXTRA_SETTINGS_SHORT = [
		'validationType' => ['string'],
		'validationRegex' => ['string'],
	];

	public const EXTRA_SETTINGS_FILE = [
		'allowedFileTypes' => ['array'],
		'allowedFileExtensions' => ['array'],
		'maxAllowedFilesCount' => ['integer'],
		'maxFileSize' => ['integer'],
	];

	public const EXTRA_SETTINGS_DATE = [
		'dateMax' => ['string', 'integer', 'NULL'],
		'dateMin' => ['string', 'integer', 'NULL'],
		'dateRange' => ['boolean', 'NULL'],
	];

	public const EXTRA_SETTINGS_TIME = [
		'timeMax' => ['string', 'NULL'],
		'timeMin' => ['string', 'NULL'],
		'timeRange' => ['boolean', 'NULL'],
	];

	// should be in sync with FileTypes.js
	public const EXTRA_SETTINGS_ALLOWED_FILE_TYPES = [
		'image',
		'x-office/document',
		'x-office/presentation',
		'x-office/spreadsheet',
	];

	public const EXTRA_SETTINGS_LINEARSCALE = [
		'optionsLowest' => ['integer', 'NULL'],
		'optionsHighest' => ['integer', 'NULL'],
		'optionsLabelLowest' => ['string', 'NULL'],
		'optionsLabelHighest' => ['string', 'NULL'],
		'questionType' => ['string'],
		'ratingIcon' => ['string', 'NULL'],
	];

	public const RATING_ICONS = [
		'star',
		'heart',
		'thumb',
	];

	public const EXTRA_SETTINGS_GRID = [
		'columns' => ['array'],
		'questionType' => ['string'],
		'rows' => ['array'],
	];

	public const EXTRA_SETTINGS_RANKING = [
		'shuffleOptions' => ['boolean'],
	];

	public const EXTRA_SETTINGS_GRID_QUESTION_TYPE = [
		self::ANSWER_GRID_TYPE_CHECKBOX,
		self::ANSWER_GRID_TYPE_NUMBER,
		self::ANSWER_GRID_TYPE_RADIO,
	];

	public const EXTRA_SETTINGS_LINEARSCALE_QUESTION_TYPE = [
		self::ANSWER_LINEARSCALE_TYPE_RATING,
		self::ANSWER_LINEARSCALE_TYPE_PROMOTER,
	];

	/**
	 * The fixed range of a linear scale with the promoter score sub type
	 */
	public const LINEARSCALE_PROMOTER_RANGE = [
		'optionsLowest' => 0,
		'optionsHighest' => 10,
	];

	/**
	 * !! Keep in sync with src/mixins/ShareTypes.js !!
	 */
	public const SHARE_TYPES_USED = [
		IShare::TYPE_CIRCLE,
		IShare::TYPE_GROUP,
		IShare::TYPE_LINK,
		IShare::TYPE_USER,
	];

	/**
	 * !! Keep in sync with src/mixins/PermissionTypes.js !!
	 * Permission values equal the route names, thus making it easy on frontend to evaluate.
	 */
	// Define Form Permissions
	public const PERMISSION_EDIT = 'edit';
	public const PERMISSION_RESULTS = 'results';
	public const PERMISSION_RESULTS_DELETE = 'results_delete';
	public const PERMISSION_SUBMIT = 'submit';
	/** Special internal permissions to allow embedding a form (share) into external websites */
	public const PERMISSION_EMBED = 'embed';

	public const PERMISSION_ALL = [
		self::PERMISSION_EDIT,
		self::PERMISSION_EMBED,
		self::PERMISSION_RESULTS,
		self::PERMISSION_RESULTS_DELETE,
		self::PERMISSION_SUBMIT,
	];

	/**
	 * !! Keep in sync with src/FormsEmptyContent.vue !!
	 * InitialStates for emptyContent to render as...
	 */
	public const EMPTY_EXPIRED = 'expired';
	public const EMPTY_NOTFOUND = 'notfound';
	public const EMPTY_NOTYETOPEN = 'notyetopen';

	/**
	 * Constants related to extra settings for questions
	 */
	public const QUESTION_EXTRASETTINGS_OTHER_PREFIX = 'system-other-answer:';

	/**
	 * Maximum number of submissions returned per paginated API request.
	 */
	public const SUBMISSIONS_LIMIT_MAX = 1000;

	public const SUPPORTED_EXPORT_FORMATS = [
		'csv' => 'text/csv',
		'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
		'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
	];

	public const DEFAULT_FILE_FORMAT = 'csv';

	public const UNSUBMITTED_FILES_FOLDER = self::FILES_FOLDER . '/unsubmitted';

	public const FILES_FOLDER = 'Forms';
}
