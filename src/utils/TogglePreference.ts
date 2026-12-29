/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Ref } from 'vue'

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import logger from './Logger.ts'

/**
 * Switch a view preference on or off, and keep the choice for the account.
 *
 * @param preference Whether the preference is on.
 * @param configKey The key the account keeps it under.
 */
export async function togglePreference(
	preference: Ref<boolean>,
	configKey: string,
): Promise<void> {
	preference.value = !preference.value
	try {
		await axios.post(
			generateOcsUrl(
				'apps/provisioning_api/api/v1/config/users/{appId}/{configKey}',
				{ appId: 'forms', configKey },
			),
			{ configValue: preference.value ? '1' : '0' },
		)
	} catch (error) {
		logger.error(`Error while saving the preference ${configKey}`, { error })
		showError(t('forms', 'Could not save the view'))
	}
}
