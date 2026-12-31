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

const lastSaves = new Map<string, Promise<unknown>>()

/**
 * Keep a preference for the account, once its value saved before is stored.
 *
 * @param configKey The key the account keeps it under.
 * @param configValue The value.
 */
export async function savePreference(
	configKey: string,
	configValue: string,
): Promise<void> {
	const save = (lastSaves.get(configKey) ?? Promise.resolve())
		.catch(() => {})
		.then(() =>
			axios.post(
				generateOcsUrl(
					'apps/provisioning_api/api/v1/config/users/{appId}/{configKey}',
					{ appId: 'forms', configKey },
				),
				{ configValue },
			),
		)
	lastSaves.set(configKey, save)
	await save
}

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
		await savePreference(configKey, preference.value ? '1' : '0')
	} catch (error) {
		logger.error(`Error while saving the preference ${configKey}`, { error })
		showError(t('forms', 'Could not save the view'))
	}
}
