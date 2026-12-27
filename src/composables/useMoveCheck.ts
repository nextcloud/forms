/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FormsForm } from '../types/Entities.d.ts'

import axios, { isAxiosError } from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { watch } from 'vue'
import { isMovingFiles } from '../utils/isMovingFiles.ts'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'

/** Milliseconds between two checks whether the files of a form are moved */
const checkInterval = 30000

/**
 * Check regularly, while the page is visible, whether the files of the shown form are moved, until they are or the form is not accessible any longer
 *
 * @param getForm gives the shown form, if any
 * @param onMoved gets the form once its files are moved
 */
export function useMoveCheck(
	getForm: () => Partial<FormsForm> | null,
	onMoved: (form: FormsForm) => void,
): void {
	watch(
		() => {
			const form = getForm()
			return form && isMovingFiles(form) ? form.id : undefined
		},
		(id, _, onCleanup) => {
			if (id === undefined) {
				return
			}
			const timer = setInterval(async () => {
				if (document.hidden) {
					return
				}
				try {
					const form = OcsResponse2Data<FormsForm>(
						await axios.get(
							generateOcsUrl('apps/forms/api/v3/forms/{id}', { id }),
						),
					)
					if (!isMovingFiles(form) && getForm()?.id === id) {
						onMoved(form)
					}
				} catch (error) {
					logger.error(`Could not load form ${id}`, { error })
					if (
						isAxiosError(error)
						&& [403, 404].includes(error.response?.status ?? 0)
					) {
						clearInterval(timer)
					}
				}
			}, checkInterval)
			onCleanup(() => clearInterval(timer))
		},
		{ immediate: true },
	)
}
