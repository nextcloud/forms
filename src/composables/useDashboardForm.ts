/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { ref } from 'vue'
import logger from '../utils/Logger.ts'
import { savePreference } from '../utils/TogglePreference.ts'

/** Id of the form whose responses the dashboard shows, `0` for none, or `null` if the user has no dashboard */
export const dashboardFormId = ref(
	loadState<number | null>('forms', 'dashboardFormId', null),
)

let storedFormId = dashboardFormId.value
let changes = 0

/**
 * Show the responses to a form on the dashboard, in place of those to another form, or no longer show them.
 *
 * @param formId The form.
 * @param show Whether the dashboard shows its responses.
 */
export async function showFormOnDashboard(
	formId: number,
	show: boolean,
): Promise<void> {
	const change = ++changes
	const chosenFormId = show ? formId : 0
	dashboardFormId.value = chosenFormId
	try {
		await savePreference('dashboard_form', String(chosenFormId))
		storedFormId = chosenFormId
		if (show && change === changes) {
			showSuccess(
				t(
					'forms',
					'The dashboard widget now shows the responses to this form. Turn it on under "Customize" on the dashboard.',
				),
			)
		}
	} catch (error) {
		logger.error('Error while saving the form for the dashboard', { error })
		if (change === changes) {
			dashboardFormId.value = storedFormId
			showError(t('forms', 'Could not change the dashboard widget'))
		}
	}
}
