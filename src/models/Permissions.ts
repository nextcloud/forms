/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// !!! Keep in Sync with lib/Constants.php !!!
const PERMISSION_EDIT = 'edit'
const PERMISSION_RESULTS = 'results'
const PERMISSION_RESULTS_DELETE = 'results_delete'
const PERMISSION_SUBMIT = 'submit'
/** Internal permission to mark public link shares as embeddable */
const PERMISSION_EMBED = 'embed'
/** Public link shares only: anyone with the link may see the summary of the results */
const PERMISSION_RESULTS_SUMMARY = 'results_summary'
/** Public link shares only, together with the summary: anyone with the link may see the individual responses */
const PERMISSION_RESULTS_RESPONSES = 'results_responses'
const PERMISSION_ALL = [
	PERMISSION_EDIT,
	PERMISSION_RESULTS,
	PERMISSION_RESULTS_DELETE,
	PERMISSION_SUBMIT,
] as const

export const PERMISSION_TYPES = {
	PERMISSION_EDIT,
	PERMISSION_RESULTS,
	PERMISSION_RESULTS_DELETE,
	PERMISSION_SUBMIT,
	PERMISSION_EMBED,
	PERMISSION_RESULTS_SUMMARY,
	PERMISSION_RESULTS_RESPONSES,
	PERMISSION_ALL: [...PERMISSION_ALL],
}
