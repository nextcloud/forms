/*!
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { AxiosRequestConfig } from '@nextcloud/axios'
import type { OCSResponse } from '@nextcloud/typings/ocs'
import type { ComputedRef, Ref } from 'vue'
import type { FormsForm } from '../types/Entities.d.ts'

import { getCurrentUser } from '@nextcloud/auth'
import axios, { isCancel } from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { emit as emitEvent } from '@nextcloud/event-bus'
import { t } from '@nextcloud/l10n'
import moment from '@nextcloud/moment'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, nextTick, ref } from 'vue'
import { LARGE_FORM_NOTE_MS, LARGE_FORM_QUESTIONS } from '../models/Constants.ts'
import CancelableRequest from '../utils/CancelableRequest.ts'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'
import { queueQuestionRequest } from './useQuestion.ts'

/**
 * Queues the changes of the recipient of the confirmation email, no question has this id
 */
const RECIPIENT_QUEUE_ID = 0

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
	formTitle: ComputedRef<string>
	isFormLocked: ComputedRef<boolean>
	onShareForm: () => void
	fetchFullForm: (id: number) => Promise<void>
	saveFormProperty: (key: string) => Promise<void>
	saveFormPropertyValue: (key: string, value: unknown) => Promise<boolean>
	focusTitle: () => void
}

/**
 * Shared view helpers previously provided via ViewsMixin.
 *
 * @param options View state and emit dependencies.
 */
export function useViewForm(options: UseViewFormOptions): UseViewFormResult {
	const isLoadingForm = ref(true)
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

	const onShareForm = () => {
		options.emit('open-sharing', getForm().hash)
	}

	const fetchFullForm = async (id: number): Promise<void> => {
		isLoadingForm.value = true
		cancelFetchFullForm('New request pending.')

		logger.debug(`Loading form ${id}`)

		const { request, cancel } = CancelableRequest<OCSResponse<FormsForm>>(
			function (url: string, requestOptions?: AxiosRequestConfig) {
				return axios.get<OCSResponse<FormsForm>>(url, requestOptions)
			},
		)
		cancelFetchFullForm = cancel

		try {
			const response = await request(
				generateOcsUrl('apps/forms/api/v3/forms/{id}', { id }),
			)
			const form = OcsResponse2Data(response)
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
				isLoadingForm.value = false
			}
		} finally {
			focusTitle()
		}
	}

	/**
	 * Save a property of the form, and tell the user if that fails. Changes of the recipient of the confirmation
	 * email are saved one after another, each once the open changes of its question are saved.
	 *
	 * @param key the name of the property
	 * @param value its new value
	 * @return whether it was saved
	 */
	const saveFormPropertyValue = async (
		key: string,
		value: unknown,
	): Promise<boolean> => {
		const form = getForm()
		try {
			const save = () =>
				axios.patch(
					generateOcsUrl('apps/forms/api/v3/forms/{id}', {
						id: form.id,
					}),
					{
						keyValuePairs: {
							[key]: value,
						},
					},
				)
			await (key === 'confirmationEmailQuestionId'
				? queueQuestionRequest([RECIPIENT_QUEUE_ID, Number(value)], save)
				: save())
			emitEvent('forms:last-updated:set', form.id)
			return true
		} catch (error) {
			logger.error('Error saving form property', { error })
			showError(t('forms', 'Error while saving form'))
			return false
		}
	}

	const saveFormProperty = async (key: string): Promise<void> => {
		const form = getForm()
		await saveFormPropertyValue(key, form[key])
	}

	return {
		isLoadingForm,
		formTitle,
		isFormLocked,
		onShareForm,
		fetchFullForm,
		saveFormProperty,
		saveFormPropertyValue,
		focusTitle,
	}
}
