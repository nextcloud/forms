<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\AuditLog;

/**
 * Operations Forms writes to the admin audit log, in the form `app.entity.action`
 *
 * The values are matched by log consumers (filters, alert rules, SIEM imports),
 * so changing one is a breaking change for them. Case names may be renamed.
 */
enum Operation: string {
	case FormCreated = 'forms.form.created';
	case FormDeleted = 'forms.form.deleted';
	case FormTrashed = 'forms.form.trashed';
	case FormRestored = 'forms.form.restored';
	case FormOwnerTransferred = 'forms.form.owner_transferred';
	case FormTeamChanged = 'forms.form.team_changed';
	case FormAccessUpdated = 'forms.form_access.updated';
	case FormStateChanged = 'forms.form_state.changed';
	case FormSettingsUpdated = 'forms.form_settings.updated';
	case ResultsFileLinked = 'forms.results_file.linked';
	case ShareCreated = 'forms.share.created';
	case ShareUpdated = 'forms.share.updated';
	case ShareDeleted = 'forms.share.deleted';
	case ShareRefused = 'forms.share.refused';
	case ResultsDownloaded = 'forms.results.downloaded';
	case ResultsExported = 'forms.results.exported';
	case SubmissionUpdated = 'forms.submission.updated';
	case SubmissionDeleted = 'forms.submission.deleted';
	case SubmissionsDeletedAll = 'forms.submissions.deleted_all';
	case SubmissionsDeletedBefore = 'forms.submissions.deleted_before';
	case ConfigUpdated = 'forms.config.updated';
	case HeaderImageUploaded = 'forms.header_image.uploaded';
	case HeaderImageReplaced = 'forms.header_image.replaced';
	case HeaderImageDeleted = 'forms.header_image.deleted';

	/**
	 * Short description of when the operation is logged, used for the documentation
	 */
	public function description(): string {
		return match ($this) {
			self::FormCreated => 'A form was created, either empty, as a copy of another form, by an account import or from a form file',
			self::FormDeleted => 'A form was deleted permanently with its questions, shares, submissions and uploaded files, by a user, together with its deleted owner or after its time in the trash',
			self::FormTrashed => 'A form was moved to the trash, from which it is deleted permanently after the configured number of days',
			self::FormRestored => 'A form was restored from the trash',
			self::FormOwnerTransferred => 'The ownership of a form was transferred to another user',
			self::FormTeamChanged => 'A form was moved from a user to a team, from a team to a user or to another team',
			self::FormAccessUpdated => 'A form was opened to or closed for all users of the instance',
			self::FormStateChanged => 'A form was closed, archived or reopened',
			self::FormSettingsUpdated => 'The response settings of a form (anonymity, multiple or editable submissions, expiration, submission limit) were changed',
			self::ResultsFileLinked => 'The results of a form were linked to a spreadsheet file, which is then kept in sync with the submissions',
			self::ShareCreated => 'A form was shared with a user, group or team or by public link, with its permissions',
			self::ShareUpdated => 'The permissions, the custom public link token, the read-only answers or the creator of a form share were changed',
			self::ShareDeleted => 'A form share was deleted, by someone managing the form, through the share review, together with its form or the user, group or team it was for, or as the form was moved',
			self::ShareRefused => 'A user who may share a form tried to change a share they may not change, or to grant a permission they do not have',
			self::ResultsDownloaded => 'All submissions of a form were downloaded as a CSV, ODS or XLSX file',
			self::ResultsExported => 'All submissions of a form were exported to a file in the cloud',
			self::SubmissionUpdated => 'The answers of a submission were replaced',
			self::SubmissionDeleted => 'A submission was deleted',
			self::SubmissionsDeletedAll => 'All submissions of a form were deleted',
			self::SubmissionsDeletedBefore => 'The submissions of a form older than a given time were deleted',
			self::ConfigUpdated => 'An admin setting of Forms (sharing, form creation, confirmation emails, comments, hidden header images) was changed',
			self::HeaderImageUploaded => 'An admin added an image to the header image library',
			self::HeaderImageReplaced => 'An admin replaced the file of an uploaded image of the header image library, which every form showing it shows from then on',
			self::HeaderImageDeleted => 'An admin deleted an uploaded image of the header image library, which removes it from every form showing it',
		};
	}
}
