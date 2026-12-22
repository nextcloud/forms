/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FormsForm } from '../types/Entities.d.ts'

import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, ref } from 'vue'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'

const appConfig = loadState<{
	allowTrash?: boolean
	trashRetentionDays?: number
	allowPermanentDelete?: boolean
}>('forms', 'appConfig', {})

/** Whether deleting a form moves it to the trash */
export const trashEnabled = ref(appConfig.allowTrash !== false)

/** Whether forms can be deleted permanently without moving them to the trash first; always while the trash is off */
export const permanentDeleteEnabled = computed(
	() => !trashEnabled.value || appConfig.allowPermanentDelete !== false,
)

/** Days a form stays in the trash before it is deleted permanently */
export const trashRetentionDays = appConfig.trashRetentionDays ?? 30

/**
 * The time at which a form in the trash is deleted permanently.
 *
 * @param form The form in the trash.
 * @return The date, or null if the form is not in the trash.
 */
export function permanentDeletionDate(
	form: Pick<FormsForm, 'deletedAt'>,
): Date | null {
	if (!form.deletedAt) {
		return null
	}
	return new Date((form.deletedAt + trashRetentionDays * 86400) * 1000)
}

/**
 * Load the forms of the current user that are in the trash.
 *
 * @return The forms, most recently trashed first.
 */
export async function loadTrashedForms(): Promise<FormsForm[]> {
	const response = await axios.get(
		generateOcsUrl('apps/forms/api/v3/forms?type=trashed'),
	)
	return OcsResponse2Data<FormsForm[]>(response)
}

/**
 * Take a form out of the trash.
 *
 * @param id The id of the form.
 * @return The restored form, as listed in the navigation.
 */
export async function restoreForm(id: number): Promise<FormsForm> {
	const response = await axios.post(
		generateOcsUrl('apps/forms/api/v3/forms/{id}/restore', { id }),
	)
	return OcsResponse2Data<FormsForm>(response)
}

/**
 * Delete a form permanently, also if it is in the trash.
 *
 * @param id The id of the form.
 */
export async function deleteFormPermanently(id: number): Promise<void> {
	await axios.delete(generateOcsUrl('apps/forms/api/v3/forms/{id}', { id }), {
		params: { permanent: true },
	})
}
