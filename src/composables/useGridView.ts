/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { loadState } from '@nextcloud/initial-state'
import { ref } from 'vue'
import { togglePreference } from '../utils/TogglePreference.ts'

/** Whether forms lists show as a grid, kept for the account */
export const gridView = ref(loadState<boolean>('forms', 'gridView', false))

/**
 * Switch forms lists between the grid and the list, and keep the choice for the account.
 */
export async function toggleGridView(): Promise<void> {
	await togglePreference(gridView, 'grid_view')
}
