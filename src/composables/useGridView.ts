/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { ref } from 'vue'
import logger from '../utils/Logger.ts'

/** Whether forms lists show as a grid, kept for the account */
export const gridView = ref(loadState<boolean>('forms', 'gridView', false))

/**
 * Switch forms lists between the grid and the list, and keep the choice for the account.
 */
export async function toggleGridView(): Promise<void> {
	gridView.value = !gridView.value
	try {
		await axios.post(
			generateOcsUrl(
				'apps/provisioning_api/api/v1/config/users/{appId}/{configKey}',
				{ appId: 'forms', configKey: 'grid_view' },
			),
			{ configValue: gridView.value ? '1' : '0' },
		)
	} catch (error) {
		logger.error('Error while saving the view of forms lists', { error })
		showError(t('forms', 'Could not save the view'))
	}
}
