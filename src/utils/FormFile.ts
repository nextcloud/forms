/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FormsForm } from '../types/Entities.d.ts'

import axios, { isAxiosError } from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import FormFilePartsDialog from '../components/FormFilePartsDialog.vue'
import FormImportNoticeDialog from '../components/FormImportNoticeDialog.vue'
import logger from './Logger.ts'
import OcsResponse2Data from './OcsResponse2Data.ts'

/** Largest form file the server accepts, in bytes */
const maxFileSize = 5 * 1024 * 1024

/** The optional parts of a form file with the keys that hold them */
const partKeys = {
	confirmationMail: [
		'confirmationEmailEnabled',
		'confirmationEmailSubject',
		'confirmationEmailBody',
		'confirmationEmailQuestion',
	],
	datesAndAccess: ['opens', 'expires', 'access'],
	labels: ['labels'],
}

export type FormFilePart = keyof typeof partKeys

export const allParts = Object.keys(partKeys) as FormFilePart[]

interface ImportedForm {
	form: FormsForm
	labels: number[]
	droppedKeys: string[]
	skippedLabels: string[]
}

/**
 * Ask which of the optional parts with content to export and download the form file
 *
 * @param formId The id of the form.
 */
export async function exportForm(formId: number): Promise<void> {
	try {
		let response = await fetchFile(formId, allParts)
		const availableParts = getParts(parseForm(await response.data.text()))
		const parts = await chooseParts(availableParts, {
			name: t('forms', 'Export form'),
			description: t(
				'forms',
				'The file contains the questions and settings of the form, but no responses and shares. Choose what else to include.',
			),
			confirmLabel: t('forms', 'Export'),
		})
		if (!parts) {
			return
		}
		if (availableParts.length) {
			response = await fetchFile(formId, parts)
		}

		const { data, headers } = response
		const link = document.createElement('a')
		link.href = URL.createObjectURL(data)
		link.download = getFileName(String(headers['content-disposition'] ?? ''))
		link.click()
		URL.revokeObjectURL(link.href)
	} catch (error) {
		logger.error(`Unable to export form ${formId}`, { error })
		showError(t('forms', 'Unable to export form'))
	}
}

/**
 * Ask which of the optional parts to use, unless there are none
 *
 * @param parts The parts to choose from.
 * @param texts The texts of the dialog.
 * @param texts.name The title.
 * @param texts.description What the choice is about.
 * @param texts.confirmLabel The label of the button that confirms it.
 * @param disallowedParts The parts that are shown but cannot be chosen.
 * @return The chosen parts, or null if the user cancelled.
 */
export async function chooseParts(
	parts: FormFilePart[],
	texts: { name: string; description: string; confirmLabel: string },
	disallowedParts: FormFilePart[] = [],
): Promise<FormFilePart[] | null> {
	if (!parts.length) {
		return []
	}
	return (
		(await spawnDialog(FormFilePartsDialog, {
			...texts,
			parts,
			disallowedParts,
		})) ?? null
	)
}

/**
 * @param formId The id of the form.
 * @param parts The optional parts to include.
 * @return The response with the form file.
 */
export function fetchFile(formId: number, parts: FormFilePart[]) {
	return axios.get<Blob>(
		generateOcsUrl('apps/forms/api/v3/forms/{formId}/export', { formId }),
		{ params: toFlags(parts), responseType: 'blob' },
	)
}

/**
 * Let the user choose a form file and create a form from it
 *
 * @param onStart Called once the user made all choices and the import starts.
 * @return The created form with its labels, or null if none was created.
 */
export async function importForm(onStart: () => void): Promise<FormsForm | null> {
	const file = await pickFile()
	if (!file) {
		return null
	}
	if (file.size > maxFileSize) {
		showError(t('forms', 'The file is larger than {size} MB.', { size: 5 }))
		return null
	}

	try {
		const content = await file.text()
		const form = parseForm(content)
		const parts = await chooseParts(
			getParts(form),
			{
				name: t('forms', 'Import form'),
				description: t(
					'forms',
					'The file contains more than the questions and settings of the form. Choose what else to import.',
				),
				confirmLabel: t('forms', 'Import'),
			},
			getDisallowedParts(form),
		)
		if (!parts) {
			return null
		}

		onStart()
		return await createFormFromFile(
			generateOcsUrl('apps/forms/api/v3/forms/import'),
			{ content, ...toFlags(parts) },
		)
	} catch (error) {
		logger.error('Unable to import form', { error })
		showError(getInvalidFileReason(error) || t('forms', 'Unable to import form'))
		return null
	}
}

/**
 * @param error The error of a request that reads a form file.
 * @return Why the server refused the file, empty for any other error.
 */
export function getInvalidFileReason(error: unknown): string {
	return isAxiosError(error) && error.response?.status === 400
		? (error.response.data?.ocs?.meta?.message ?? '')
		: ''
}

/**
 * Create a form from a form file and tell the user what was left out
 *
 * @param url The endpoint that creates the form.
 * @param data The API parameters.
 * @return The created form with its labels.
 */
export async function createFormFromFile(
	url: string,
	data: object,
): Promise<FormsForm> {
	const imported = OcsResponse2Data<ImportedForm>(await axios.post(url, data))
	reportOmissions(imported)
	return { ...imported.form, labels: imported.labels }
}

/**
 * @return The chosen file, or null if the user cancelled.
 */
function pickFile(): Promise<File | null> {
	return new Promise((resolve) => {
		const input = document.createElement('input')
		input.type = 'file'
		input.accept = '.json,application/json'
		input.addEventListener('change', () => resolve(input.files?.[0] ?? null))
		input.addEventListener('cancel', () => resolve(null))
		input.click()
	})
}

/**
 * @param value A value of a form file.
 * @return Whether it, or anything in it, is set to something other than empty, zero or false.
 */
function hasContent(value: unknown): boolean {
	return typeof value === 'object' && value !== null
		? Object.values(value).some(hasContent)
		: Boolean(value)
}

/**
 * @param content The content of a form file.
 * @return The form in the file, empty if the file is invalid.
 */
export function parseForm(content: string): Record<string, unknown> {
	try {
		return JSON.parse(content)?.form ?? {}
	} catch {
		return {}
	}
}

/**
 * @param form The form in a form file.
 * @return The optional parts with content.
 */
export function getParts(form: Record<string, unknown>): FormFilePart[] {
	return allParts.filter((part) =>
		partKeys[part].some((key) => hasContent(form[key])),
	)
}

/**
 * @param form The form in a form file.
 * @return The optional parts that the administrator does not allow.
 */
export function getDisallowedParts(form: Record<string, unknown>): FormFilePart[] {
	const { allowConfirmationEmail } = loadState<{
		allowConfirmationEmail?: boolean
	}>('forms', 'appConfig', {})
	return form.confirmationEmailEnabled && !allowConfirmationEmail
		? ['confirmationMail']
		: []
}

/**
 * @param parts The chosen parts.
 * @return The API parameters.
 */
export function toFlags(parts: FormFilePart[]): Partial<Record<FormFilePart, true>> {
	return Object.fromEntries(parts.map((part) => [part, true]))
}

/**
 * @param disposition The Content-Disposition header.
 * @return The file name in it.
 */
function getFileName(disposition: string): string {
	const encoded = disposition.match(/filename\*=utf-8''([^;]+)/i)?.[1]
	if (encoded) {
		return decodeURIComponent(encoded)
	}
	const quoted = disposition.match(/filename="((?:\\.|[^"\\])*)"/i)?.[1]
	return (
		quoted?.replace(/\\(.)/g, '$1')
		?? disposition.match(/filename=([^";]+)/i)?.[1]
		?? 'form.form.json'
	)
}

/**
 * @return The names of the settings a server can refuse, by their path in a form file.
 */
function getSettingNames(): Map<string, string> {
	return new Map([
		['form.access', t('forms', 'Access of all accounts')],
		['form.allowComments', t('forms', 'Comments')],
		['form.confirmationEmailEnabled', t('forms', 'Confirmation email')],
		[
			'form.confirmationEmailQuestion',
			t('forms', 'Recipient of the confirmation email'),
		],
		['form.headerImage', t('forms', 'Header image')],
		['form.opens', t('forms', 'Opening date')],
		['form.questions.extraSettings.media', t('forms', 'Media of questions')],
		[
			'form.questions.extraSettings.timeZone',
			t('forms', 'Time zone of date polls'),
		],
		['form.questions.options.media', t('forms', 'Media of answer options')],
		['form.submissionMessage', t('forms', 'Custom submission message')],
	])
}

/**
 * Tell the user what the server left out
 *
 * @param imported The response of the import.
 */
function reportOmissions(imported: ImportedForm): void {
	const { droppedKeys, skippedLabels } = imported
	const settingNames = getSettingNames()
	const blocks = [
		{
			heading: t('forms', 'Not available or not allowed on this server'),
			items: droppedKeys.flatMap((key) => settingNames.get(key) ?? []),
		},
		{
			heading: t('forms', 'Unknown settings of a newer version of Forms'),
			items: droppedKeys.filter((key) => !settingNames.has(key)),
		},
		{
			heading: t('forms', 'Labels that could not be added'),
			items: skippedLabels,
		},
	].filter(({ items }) => items.length)
	if (blocks.length) {
		spawnDialog(FormImportNoticeDialog, { blocks })
	}
}
