/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { loadState } from '@nextcloud/initial-state'
import { ref } from 'vue'
import { togglePreference } from '../utils/TogglePreference.ts'

/** Whether the overview hides the templates, kept for the account */
export const hideTemplates = ref(loadState<boolean>('forms', 'hideTemplates', false))

/**
 * Hide the templates in the overview or show them again, and keep the choice for the account.
 */
export async function toggleHideTemplates(): Promise<void> {
	await togglePreference(hideTemplates, 'hide_templates')
}
