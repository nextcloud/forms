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
	public const CONFIG_KEY_ALLOWTRASH = 'allowTrash';
	public const CONFIG_KEY_TRASHRETENTIONDAYS = 'trashRetentionDays';
	public const CONFIG_KEY_ALLOWPERMANENTDELETE = 'allowPermanentDelete';
	public const CONFIG_KEY_HIDDENHEADERIMAGES = 'hiddenHeaderImages';
	public const CONFIG_KEY_ALLOWSHIPPEDHEADERIMAGES = 'allowShippedHeaderImages';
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
		self::CONFIG_KEY_ALLOWTRASH,
		self::CONFIG_KEY_TRASHRETENTIONDAYS,
		self::CONFIG_KEY_ALLOWPERMANENTDELETE,
		self::CONFIG_KEY_HIDDENHEADERIMAGES,
		self::CONFIG_KEY_ALLOWSHIPPEDHEADERIMAGES,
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
		self::CONFIG_KEY_ALLOWTRASH => 'bool',
		self::CONFIG_KEY_TRASHRETENTIONDAYS => 'int',
		self::CONFIG_KEY_ALLOWPERMANENTDELETE => 'bool',
		self::CONFIG_KEY_HIDDENHEADERIMAGES => 'array',
		self::CONFIG_KEY_ALLOWSHIPPEDHEADERIMAGES => 'bool',
	];

	/**
	 * Days a form stays in the trash before it is deleted permanently, unless configured otherwise
	 */
	public const TRASH_RETENTION_DAYS_DEFAULT = 30;
	public const TRASH_RETENTION_DAYS_MIN = 1;
	public const TRASH_RETENTION_DAYS_MAX = 3650;

	/**
	 * Who deleted a form permanently, logged in the audit log
	 */
	public const FORM_DELETE_CAUSE_USER = 'user';
	public const FORM_DELETE_CAUSE_RETENTION = 'retention';
	public const FORM_DELETE_CAUSE_OWNER_DELETED = 'owner_deleted';
	public const FORM_DELETE_CAUSE_TEAM_DELETED = 'team_deleted';

	/** User preference of whether forms lists show as a grid, '1', or as a list, '0' */
	public const USER_CONFIG_GRID_VIEW = 'grid_view';

	/** User preference of whether the overview hides the templates, '1', or shows them, '0' */
	public const USER_CONFIG_HIDE_TEMPLATES = 'hide_templates';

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
		'questionName' => 200,
		'optionText' => 1024,
		'answerText' => 4096,
		'labelName' => 64,
		'headerImageUrl' => 2048,
		'headerImageAlt' => 1024,
	];

	/**
	 * Largest number that fits an integer column of every supported database
	 */
	public const MAX_INTEGER = 2147483647;

	/**
	 * Most labels a user can create, and give to one form
	 */
	public const MAX_LABELS_PER_USER = 100;
	public const MAX_LABELS_PER_FORM = 20;

	/**
	 * Largest form file in bytes, and most questions of a form created from one
	 */
	public const MAX_FORM_FILE_SIZE = 5 * 1024 * 1024;
	public const MAX_IMPORTED_QUESTIONS = 1000;
	public const MAX_IMPORTED_OPTIONS = 10000;

	/** Most templates offered for a new form */
	public const MAX_TEMPLATES = 100;

	/** Most files read to find templates, as some may be no valid form files */
	public const MAX_TEMPLATE_FILES = 200;

	/**
	 * Header image library: the image types admins can upload with their file extensions, the limits for storing an
	 * upload, the width of the smaller copy the picker shows, and the most characters of a file name and of a title
	 */
	public const HEADER_IMAGE_UPLOAD_TYPES = [
		'image/jpeg' => ['jpg', 'jpeg'],
		'image/png' => ['png'],
		'image/gif' => ['gif'],
		'image/webp' => ['webp'],
	];
	public const HEADER_IMAGE_UPLOAD_MAX_WIDTH = 4096;
	public const HEADER_IMAGE_UPLOAD_MAX_PIXELS = 25_000_000;
	public const HEADER_IMAGE_UPLOAD_JPEG_QUALITY = 90;
	public const HEADER_IMAGE_PREVIEW_WIDTH = 800;
	public const HEADER_IMAGE_NAME_MAX_LENGTH = 200;
	public const HEADER_IMAGE_TITLE_MAX_LENGTH = 200;

	/**
	 * Most questions one request can copy
	 */
	public const MAX_COPIED_QUESTIONS = 1000;

	/**
	 * Types of the rows of a user's navigation sections: their own labels, and the
	 * built-in sections that only keep their position and collapsed state
	 */
	public const LABEL_TYPE_CUSTOM = 'custom';
	public const LABEL_TYPE_FAVORITES = 'favorites';
	public const LABEL_TYPE_OWNED = 'owned';
	public const LABEL_TYPE_SHARED = 'shared';
	public const LABEL_TYPES_BUILT_IN = [
		self::LABEL_TYPE_FAVORITES,
		self::LABEL_TYPE_OWNED,
		self::LABEL_TYPE_SHARED,
	];

	/**
	 * State flags of a form
	 */
	public const FORM_STATE_ACTIVE = 0;
	public const FORM_STATE_CLOSED = 1;
	public const FORM_STATE_ARCHIVED = 2;

	/**
	 * Names of the form states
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
	 * !! Keep in sync with src/models/AnswerTypes.ts !!
	 */

	// Available AnswerTypes
	public const ANSWER_TYPE_COLOR = 'color';
	public const ANSWER_TYPE_CONTENT = 'content';
	public const ANSWER_TYPE_DATE = 'date';
	public const ANSWER_TYPE_DATEPOLL = 'datepoll';
	public const ANSWER_TYPE_DATETIME = 'datetime';
	public const ANSWER_TYPE_DROPDOWN = 'dropdown';
	public const ANSWER_TYPE_FILE = 'file';
	public const ANSWER_TYPE_GRID = 'grid';
	public const ANSWER_TYPE_LINEARSCALE = 'linearscale';
	public const ANSWER_TYPE_LONG = 'long';
	public const ANSWER_TYPE_MULTIPLE = 'multiple';
	public const ANSWER_TYPE_MULTIPLEUNIQUE = 'multiple_unique';
	public const ANSWER_TYPE_RANKING = 'ranking';
	public const ANSWER_TYPE_SECTION = 'section';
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
		self::ANSWER_TYPE_DATEPOLL => [self::OPTION_TYPE_CHOICE],
		self::ANSWER_TYPE_GRID => [self::OPTION_TYPE_ROW, self::OPTION_TYPE_COLUMN],
	];

	// All AnswerTypes
	public const ANSWER_TYPES = [
		self::ANSWER_TYPE_COLOR,
		self::ANSWER_TYPE_CONTENT,
		self::ANSWER_TYPE_DATE,
		self::ANSWER_TYPE_DATEPOLL,
		self::ANSWER_TYPE_DATETIME,
		self::ANSWER_TYPE_DROPDOWN,
		self::ANSWER_TYPE_FILE,
		self::ANSWER_TYPE_GRID,
		self::ANSWER_TYPE_LINEARSCALE,
		self::ANSWER_TYPE_LONG,
		self::ANSWER_TYPE_MULTIPLE,
		self::ANSWER_TYPE_MULTIPLEUNIQUE,
		self::ANSWER_TYPE_RANKING,
		self::ANSWER_TYPE_SECTION,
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

	/**
	 * Question types whose answers store the chosen option
	 */
	public const ANSWER_TYPES_OPTION_ID = [
		self::ANSWER_TYPE_DROPDOWN,
		self::ANSWER_TYPE_MULTIPLE,
		self::ANSWER_TYPE_MULTIPLEUNIQUE,
	];

	// AnswerTypes for date/time questions
	public const ANSWER_TYPES_DATETIME = [
		self::ANSWER_TYPE_DATE,
		self::ANSWER_TYPE_DATETIME,
		self::ANSWER_TYPE_TIME
	];

	/**
	 * Question types that are shown but never answered, so they are skipped when
	 * validating a submission and left out of exports.
	 */
	public const ANSWER_TYPES_DISPLAY_ONLY = [
		self::ANSWER_TYPE_CONTENT,
		self::ANSWER_TYPE_SECTION,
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

	// Keys that can be updated on a form
	public const UPDATABLE_FORM_KEYS = [
		'title',
		'description',
		'access',
		'opens',
		'expires',
		'isAnonymous',
		'submitMultiple',
		'allowEditSubmissions',
		'showExpiration',
		'submissionMessage',
		'maxSubmissions',
		'confirmationEmailEnabled',
		'confirmationEmailSubject',
		'confirmationEmailBody',
		'confirmationEmailQuestionId',
		'allowComments',
		'shuffleQuestions',
		'showProgressBar',
		'headerImage',
		'state',
		'lockedUntil',
		'ownerId',
		'teamId',
		'path',
		'fileId',
		'fileFormat',
		'fileTechnicalKeys',
	];

	// Keys that can be updated on a question
	public const UPDATABLE_QUESTION_KEYS = [
		'type',
		'isRequired',
		'text',
		'name',
		'description',
		'extraSettings',
	];

	// Keys that can be updated on a option
	public const UPDATABLE_OPTION_KEYS = [
		'text',
		'name',
		'order',
		'optionType',
		'media',
	];

	/**
	 * Question types whose options may show an image
	 */
	public const ANSWER_TYPES_OPTION_MEDIA = [
		self::ANSWER_TYPE_MULTIPLE,
		self::ANSWER_TYPE_MULTIPLEUNIQUE,
	];

	// Allowed short input types
	public const SHORT_INPUT_TYPES = [
		'phone',
		'email',
		'regex',
		'number',
		'url',
	];

	// This are allowed extra settings
	public const EXTRA_SETTINGS_DROPDOWN = [
		'allowOtherAnswer' => ['boolean'],
		'shuffleOptions' => ['boolean'],
		'goTo' => ['array'],
	];

	public const EXTRA_SETTINGS_MULTIPLE = [
		'allowOtherAnswer' => ['boolean'],
		'lengthMax' => ['integer'],
		'lengthMin' => ['integer'],
		'optionsLimitMax' => ['integer'],
		'optionsLimitMin' => ['integer'],
		'shuffleOptions' => ['boolean'],
		'next' => ['string'],
	];

	public const EXTRA_SETTINGS_MULTIPLEUNIQUE = [
		'allowOtherAnswer' => ['boolean'],
		'lengthMax' => ['integer'],
		'lengthMin' => ['integer'],
		'optionsLimitMax' => ['integer'],
		'optionsLimitMin' => ['integer'],
		'shuffleOptions' => ['boolean'],
		'goTo' => ['array'],
	];

	public const EXTRA_SETTINGS_SHORT = [
		'lengthMax' => ['integer'],
		'lengthMin' => ['integer'],
		'numberExclude' => ['boolean'],
		'numberInteger' => ['boolean'],
		'numberMax' => ['integer', 'double'],
		'numberMin' => ['integer', 'double'],
		'textContains' => ['string'],
		'textNotContains' => ['string'],
		'validationType' => ['string'],
		'validationRegex' => ['string'],
		'next' => ['string'],
	];

	public const EXTRA_SETTINGS_LONG = [
		'lengthMax' => ['integer'],
		'lengthMin' => ['integer'],
		'next' => ['string'],
	];

	public const EXTRA_SETTINGS_FILE = [
		'allowedFileTypes' => ['array'],
		'allowedFileExtensions' => ['array'],
		'maxAllowedFilesCount' => ['integer'],
		'maxFileSize' => ['integer'],
		'next' => ['string'],
	];

	public const EXTRA_SETTINGS_DATEPOLL = [
		'allowMaybe' => ['boolean'],
		'yesLimitPerPerson' => ['integer', 'NULL'],
		'yesLimitPerSlot' => ['integer', 'NULL'],
		'timeZone' => ['string'],
		'allDay' => ['boolean'],
		'next' => ['string'],
	];

	public const DATEPOLL_VOTE_YES = 'yes';
	public const DATEPOLL_VOTE_NO = 'no';
	public const DATEPOLL_VOTE_MAYBE = 'maybe';
	public const DATEPOLL_VOTES = [
		self::DATEPOLL_VOTE_YES,
		self::DATEPOLL_VOTE_NO,
		self::DATEPOLL_VOTE_MAYBE,
	];

	public const EXTRA_SETTINGS_DATE = [
		'dateMax' => ['string', 'integer', 'NULL'],
		'dateMin' => ['string', 'integer', 'NULL'],
		'dateRange' => ['boolean', 'NULL'],
		'next' => ['string'],
	];

	public const EXTRA_SETTINGS_TIME = [
		'timeMax' => ['string', 'NULL'],
		'timeMin' => ['string', 'NULL'],
		'timeRange' => ['boolean', 'NULL'],
		'next' => ['string'],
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
		'goTo' => ['array'],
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
		'next' => ['string'],
	];

	/**
	 * A content block shows a title, a description and optionally one image, video or audio item; it takes no answer.
	 */
	public const EXTRA_SETTINGS_CONTENT = [
		'next' => ['string'],
	];

	/**
	 * Extra settings of every question type: one image, video or audio item shown below the description, and whether
	 * the form hides the question from respondents
	 */
	public const EXTRA_SETTINGS_ALL_TYPES = [
		'media' => ['array', 'NULL'],
		'hidden' => ['boolean'],
	];

	/**
	 * Keys of the extra setting `media` with the allowed types of their values; `type` is set by the server, and
	 * `editable` is only sent to editors and not stored.
	 */
	public const EXTRA_SETTINGS_MEDIA = [
		'url' => ['string', 'NULL'],
		'alt' => ['string', 'NULL'],
		'type' => ['string', 'NULL'],
		'editable' => ['boolean', 'NULL'],
	];

	public const EXTRA_SETTINGS_RANKING = [
		'shuffleOptions' => ['boolean'],
		'next' => ['string'],
	];

	public const EXTRA_SETTINGS_COLOR = [
		'next' => ['string'],
	];

	public const EXTRA_SETTINGS_SECTION = [
		'next' => ['string'],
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

	public const MEDIA_TYPE_IMAGE = 'image';
	public const MEDIA_TYPE_VIDEO = 'video';
	public const MEDIA_TYPE_AUDIO = 'audio';

	/**
	 * Types of media the server detects for the address in the extra setting `media`.
	 */
	public const MEDIA_TYPES = [
		self::MEDIA_TYPE_IMAGE,
		self::MEDIA_TYPE_VIDEO,
		self::MEDIA_TYPE_AUDIO,
	];

	/**
	 * Origins of the video players that media may load after the respondent agrees.
	 */
	public const VIDEO_PLAYER_ORIGINS = [
		'https://www.youtube-nocookie.com',
		'https://player.vimeo.com',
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
	/** Public link shares only: anyone with the link may see the summary of the results */
	public const PERMISSION_RESULTS_SUMMARY = 'results_summary';
	/** Public link shares only, together with the results summary: anyone with the link may see the individual responses */
	public const PERMISSION_RESULTS_RESPONSES = 'results_responses';

	public const PERMISSION_ALL = [
		self::PERMISSION_EDIT,
		self::PERMISSION_EMBED,
		self::PERMISSION_RESULTS,
		self::PERMISSION_RESULTS_DELETE,
		self::PERMISSION_RESULTS_RESPONSES,
		self::PERMISSION_RESULTS_SUMMARY,
		self::PERMISSION_SUBMIT,
	];

	/** What members of a team may do with a form of the team, moderators may also delete results and admins do everything the owner may do */
	public const PERMISSIONS_TEAM_MEMBER = [
		self::PERMISSION_EDIT,
		self::PERMISSION_EMBED,
		self::PERMISSION_RESULTS,
		self::PERMISSION_RESULTS_RESPONSES,
		self::PERMISSION_RESULTS_SUMMARY,
		self::PERMISSION_SUBMIT,
	];

	/** Lowest level of each role in a team, see OCA\Circles\Model\Member */
	public const TEAM_LEVEL_MEMBER = 1;
	public const TEAM_LEVEL_MODERATOR = 4;
	public const TEAM_LEVEL_ADMIN = 8;

	/** Actions on a form that FormsService::getFormIfAllowed() checks besides the permissions */
	public const FORM_ACTION_SHARE = 'share';
	public const FORM_ACTION_TRASH = 'trash';

	/**
	 * !! Keep in sync with src/FormsEmptyContent.vue !!
	 * InitialStates for emptyContent to render as...
	 */
	public const EMPTY_EXPIRED = 'expired';
	public const EMPTY_NOTFOUND = 'notfound';
	public const EMPTY_NOTYETOPEN = 'notyetopen';
	public const EMPTY_TRASHED = 'trashed';
	public const EMPTY_UNAVAILABLE = 'unavailable';

	/**
	 * Constants related to extra settings for questions
	 */
	public const QUESTION_EXTRASETTINGS_OTHER_PREFIX = 'system-other-answer:';
	public const JUMP_TARGET_SUBMIT = 'submit';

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
