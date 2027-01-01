/*!
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { AxiosRequestConfig } from '@nextcloud/axios'
import type { OCSResponse } from '@nextcloud/typings/ocs'
import type { ComputedRef, Ref } from 'vue'
import type { FormsForm } from '../types/Entities.d.ts'

import { getCurrentUser } from '@nextcloud/auth'
import axios, { isAxiosError, isCancel } from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { emit as emitEvent } from '@nextcloud/event-bus'
import { t } from '@nextcloud/l10n'
import moment from '@nextcloud/moment'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, nextTick, ref } from 'vue'
import { LARGE_FORM_NOTE_MS, LARGE_FORM_QUESTIONS } from '../models/Constants.ts'
import CancelableRequest from '../utils/CancelableRequest.ts'
import { getRefusal } from '../utils/getRefusal.ts'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'
import SetWindowTitle from '../utils/SetWindowTitle.ts'
import { useTeamPage } from './useTeamPage.ts'

export interface ViewFormLike {
	id: number
	hash: string
	title: string
	description: string
	lockedBy?: string | null
	lockedUntil?: number | null
	[key: string]: unknown
}

export interface UseViewFormOptions {
	form: () => FormsForm | ViewFormLike | Record<string, unknown>
	emit: ((event: 'open-sharing', hash: string) => void)
		& ((event: 'update:form', form: FormsForm | ViewFormLike) => void)
	titleRef?: { value: { focus?: () => void } | null }
}

export interface UseViewFormResult {
	isLoadingForm: Ref<boolean>
	hasLoadingFailed: Ref<boolean>
	formTitle: ComputedRef<string>
	isFormLocked: ComputedRef<boolean>
	onShareForm: () => void
	fetchFullForm: (id: number) => Promise<void>
	saveFormProperty: (key: string) => Promise<void>
	saveFormPropertyValue: (key: string, value: unknown) => Promise<void>
	focusTitle: () => void
	updateWindowTitle: () => void
}

/**
 * Shared view helpers previously provided via ViewsMixin.
 *
 * @param options View state and emit dependencies.
 */
export function useViewForm(options: UseViewFormOptions): UseViewFormResult {
	const isLoadingForm = ref(true)
	const hasLoadingFailed = ref(false)
	const teamPage = useTeamPage()
	let cancelFetchFullForm: (reason?: string) => void = () => {}

	const getForm = (): ViewFormLike => options.form() as ViewFormLike

	const formTitle = computed(() => {
		const form = getForm()
		if (form.title) {
			return form.title
		}
		return t('forms', 'New form')
	})

	const isFormLocked = computed(() => {
		const form = getForm()
		return (
			form.lockedUntil === 0
			|| (Number(form.lockedUntil || 0) > moment().unix()
				&& form.lockedBy !== getCurrentUser()?.uid)
		)
	})

	const focusTitle = () => {
		nextTick(() => {
			options.titleRef?.value?.focus?.()
		})
	}

	const updateWindowTitle = () => {
		if (!teamPage) {
			SetWindowTitle(formTitle.value)
		}
	}

	const onShareForm = () => {
		options.emit('open-sharing', getForm().hash)
	}

	const fetchFullForm = async (id: number): Promise<void> => {
		isLoadingForm.value = true
		hasLoadingFailed.value = false
		cancelFetchFullForm('New request pending.')

		logger.debug(`Loading form ${id}`)

		const { request, cancel } = CancelableRequest<OCSResponse<FormsForm>>(
			function (url: string, requestOptions?: AxiosRequestConfig) {
				return axios.get<OCSResponse<FormsForm>>(url, requestOptions)
			},
		)
		cancelFetchFullForm = cancel

		try {
			const form =
				teamPage?.takeLoadedForm()
				?? OcsResponse2Data(
					await request(
						generateOcsUrl('apps/forms/api/v3/forms/{id}', { id }),
					),
				)
			options.emit('update:form', form)
			if (form.questions.length >= LARGE_FORM_QUESTIONS) {
				await new Promise((resolve) => {
					setTimeout(resolve, LARGE_FORM_NOTE_MS)
				})
				if (cancelFetchFullForm !== cancel) {
					return
				}
			}
			isLoadingForm.value = false
		} catch (error) {
			if (isCancel(error)) {
				logger.debug(`The request for form ${id} has been canceled`, {
					error,
				})
			} else {
				logger.error(`Unexpected error fetching form ${id}`, {
					error,
				})
				const isGone =
					isAxiosError(error)
					&& [403, 404].includes(error.response?.status ?? 0)
				showError(
					isGone
						? t(
								'forms',
								'This form does not exist or you do not have access to it',
							)
						: t('forms', 'An error occurred while loading the form'),
				)
				if (isGone) {
					emitEvent('forms:gone', id)
				}
				isLoadingForm.value = Boolean(getForm().partial)
				hasLoadingFailed.value = isLoadingForm.value && !isGone
			}
		} finally {
			if (!teamPage || !getForm().title) {
				focusTitle()
			}
		}
	}

	const saveFormPropertyValue = async (
		key: string,
		value: unknown,
	): Promise<void> => {
		const form = getForm()
		try {
			await axios.patch(
				generateOcsUrl('apps/forms/api/v3/forms/{id}', {
					id: form.id,
				}),
				{
					keyValuePairs: {
						[key]: value,
					},
				},
			)
			emitEvent('forms:last-updated:set', form.id)
		} catch (error) {
			logger.error('Error saving form property', { error })
			showError(getRefusal(error) ?? t('forms', 'Error while saving form'))
		}
	}

	const saveFormProperty = async (key: string): Promise<void> => {
		const form = getForm()
		await saveFormPropertyValue(key, form[key])
	}

	return {
		isLoadingForm,
		hasLoadingFailed,
		formTitle,
		isFormLocked,
		onShareForm,
		fetchFullForm,
		saveFormProperty,
		saveFormPropertyValue,
		focusTitle,
		updateWindowTitle,
	}
}
