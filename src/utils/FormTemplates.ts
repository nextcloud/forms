/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FormsForm, FormsTemplate } from '../types/Entities.d.ts'

import axios, { isAxiosError } from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import TemplatePicker from '../components/TemplatePicker.vue'
import {
	allParts,
	chooseParts,
	createFormFromFile,
	fetchFile,
	getDisallowedParts,
	getInvalidFileReason,
	getParts,
	parseForm,
	toFlags,
} from './FormFile.ts'
import logger from './Logger.ts'
import OcsResponse2Data from './OcsResponse2Data.ts'

/**
 * Load the templates of the user
 *
 * @param limit Load only this many, the most recently changed ones first.
 */
export async function loadTemplates(limit?: number): Promise<FormsTemplate[]> {
	const response = await axios.get(generateOcsUrl('apps/forms/api/v3/templates'), {
		params: { limit },
	})
	return OcsResponse2Data<FormsTemplate[]>(response)
}

/**
 * Let the user choose a template for a new form, if there are any or they cannot be loaded
 *
 * @param onLoaded Called once the templates are loaded or loading them failed.
 * @return The template, 'blank' for a form without one, or null if the user cancelled.
 */
export async function chooseTemplate(
	onLoaded: () => void,
): Promise<FormsTemplate | 'blank' | null> {
	let templates: FormsTemplate[] = []
	let failed = false
	try {
		templates = await loadTemplates()
	} catch (error) {
		failed = true
		logger.error('Unable to load the form templates', { error })
		showError(t('forms', 'Unable to load the templates'))
	}
	onLoaded()
	if (!templates.length && !failed) {
		return 'blank'
	}
	return (await spawnDialog(TemplatePicker, { templates })) ?? null
}

/**
 * Create a form from a template, asking which of its optional parts to apply
 *
 * @param template The template.
 * @param onStart Called once the user made all choices and the form is created.
 * @return The created form with its labels, or null if none was created.
 */
export async function createFormFromTemplate(
	template: FormsTemplate,
	onStart: () => void,
): Promise<FormsForm | null> {
	const parts = await chooseParts(
		template.parts,
		{
			name: t('forms', 'New form'),
			description: t(
				'forms',
				'The template contains more than the questions and settings of the form. Choose what else to apply.',
			),
			confirmLabel: t('forms', 'Create form'),
		},
		getDisallowedParts({
			confirmationEmailEnabled: template.parts.includes('confirmationMail'),
		}),
	)
	if (!parts) {
		return null
	}
	onStart()

	try {
		return await createFormFromFile(
			generateOcsUrl('apps/forms/api/v3/templates/{id}/forms', {
				id: template.id,
			}),
			toFlags(parts),
		)
	} catch (error) {
		logger.error(`Unable to create a form from template ${template.id}`, {
			error,
		})
		if (
			isAxiosError(error)
			&& [400, 404].includes(error.response?.status ?? 0)
		) {
			emit('forms:templates:changed', undefined)
		}
		showError(
			getInvalidFileReason(error)
				|| t('forms', 'Unable to create a form from this template'),
		)
		return null
	}
}

/**
 * Ask which of the optional parts with content to include and save the form as a template
 *
 * @param formId The id of the form.
 */
export async function saveAsTemplate(formId: number): Promise<void> {
	try {
		const { data } = await fetchFile(formId, allParts)
		const parts = await chooseParts(getParts(parseForm(await data.text())), {
			name: t('forms', 'Save as template'),
			description: t(
				'forms',
				'The template contains the questions and settings of the form, but no responses and shares. Choose what else to include.',
			),
			confirmLabel: t('forms', 'Save'),
		})
		if (!parts) {
			return
		}

		const response = await axios.post(
			generateOcsUrl('apps/forms/api/v3/forms/{formId}/template', { formId }),
			toFlags(parts),
		)
		const { path } = OcsResponse2Data<{ path: string }>(response)
		emit('forms:templates:changed', undefined)
		showSuccess(
			t(
				'forms',
				'Template saved to {path}',
				{ path: `\u2068${path}\u2069` },
				{ escape: false, sanitize: false },
			),
		)
	} catch (error) {
		logger.error(`Unable to save form ${formId} as a template`, { error })
		showError(t('forms', 'Unable to save the form as a template'))
	}
}
