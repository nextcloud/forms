/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { AxiosResponse } from '@nextcloud/axios'
import type { NoticeBlock } from '../components/FormImportNoticeDialog.vue'
import type { FormsForm, FormsFormUpdate } from '../types/Entities.d.ts'

import axios, { isAxiosError } from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { emit as emitEvent } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import FormFilePartsDialog from '../components/FormFilePartsDialog.vue'
import FormImportNoticeDialog from '../components/FormImportNoticeDialog.vue'
import FormUpdateDialog from '../components/FormUpdateDialog.vue'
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

		saveFile(response)
	} catch (error) {
		logger.error(`Unable to export form ${formId}`, { error })
		showError(t('forms', 'Unable to export form'))
	}
}

/**
 * Download the form file without the optional parts
 *
 * @param formId The id of the form.
 */
export async function downloadForm(formId: number): Promise<void> {
	try {
		saveFile(await fetchFile(formId, []))
	} catch (error) {
		logger.error(`Unable to export form ${formId}`, { error })
		showError(t('forms', 'Unable to export form'))
	}
}

/**
 * @param response The response with the form file.
 */
function saveFile(response: AxiosResponse<Blob>): void {
	const link = document.createElement('a')
	link.href = URL.createObjectURL(response.data)
	link.download = getFileName(
		String(response.headers['content-disposition'] ?? ''),
	)
	link.click()
	URL.revokeObjectURL(link.href)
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
	const file = await chooseFile()
	if (!file) {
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
 * Let the user choose a form file, show what changes and update the form
 *
 * @param formId The id of the form.
 */
export async function updateForm(formId: number): Promise<void> {
	const file = await chooseFile()
	if (!file) {
		return
	}

	try {
		const content = await file.text()
		const preview = OcsResponse2Data<FormsFormUpdate>(
			await axios.post(getUpdateUrl(formId), { content, dryRun: true }),
		)
		if (
			await spawnDialog(FormUpdateDialog, {
				formId,
				content,
				preview,
			})
		) {
			emitEvent('forms:updated-from-file', formId)
			showSuccess(t('forms', 'Form updated'))
		}
	} catch (error) {
		showUpdateError(formId, error)
	}
}

/**
 * Update a form from a form file the user has seen a preview of
 *
 * @param formId The id of the form.
 * @param content The content of the form file.
 * @param fingerprint The fingerprint of the preview.
 * @param confirmRemovals Whether the user confirmed the removals.
 * @return True if the form was updated, a new preview if it has changed since the last one, or null if the update failed.
 */
export async function applyUpdate(
	formId: number,
	content: string,
	fingerprint: string,
	confirmRemovals: boolean,
): Promise<true | FormsFormUpdate | null> {
	try {
		await axios.post(getUpdateUrl(formId), {
			content,
			fingerprint,
			confirmRemovals,
		})
		return true
	} catch (error) {
		if (
			isAxiosError(error)
			&& error.response
			&& [409, 412].includes(error.response.status)
		) {
			return OcsResponse2Data<FormsFormUpdate>(error.response)
		}
		showUpdateError(formId, error)
		return null
	}
}

/**
 * @param formId The id of the form.
 * @return The endpoint that updates the form from a file.
 */
function getUpdateUrl(formId: number): string {
	return generateOcsUrl('apps/forms/api/v3/forms/{formId}/import', { formId })
}

/**
 * @param formId The id of the form.
 * @param error Why it could not be updated.
 */
function showUpdateError(formId: number, error: unknown): void {
	logger.error(`Unable to update form ${formId} from a file`, { error })
	showError(getInvalidFileReason(error) || t('forms', 'Unable to update form'))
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
 * @return The chosen file, or null if the user cancelled or the file is too large.
 */
async function chooseFile(): Promise<File | null> {
	const file = await pickFile()
	if (file && file.size > maxFileSize) {
		showError(t('forms', 'The file is larger than {size} MB.', { size: 5 }))
		return null
	}
	return file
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
 * @return The names of the settings that a server can refuse or an update can change, by their path in a form file.
 */
export function getSettingNames(): Map<string, string> {
	return new Map([
		['form.title', t('forms', 'Title')],
		['form.description', t('forms', 'Description')],
		['form.isAnonymous', t('forms', 'Store responses anonymously')],
		['form.submitMultiple', t('forms', 'Allow multiple responses per person')],
		['form.allowEditSubmissions', t('forms', 'Allow editing own responses')],
		['form.maxSubmissions', t('forms', 'Limit number of responses')],
		['form.showExpiration', t('forms', 'Show expiration date on form')],
		['form.shuffleQuestions', t('forms', 'Shuffle question order')],
		['form.showProgressBar', t('forms', 'Show progress bar')],
		['form.color', t('forms', 'Color')],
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
 * @param droppedKeys The paths of the settings the server left out.
 * @return Their names by the reason.
 */
export function getOmissions(droppedKeys: string[]): NoticeBlock[] {
	const settingNames = getSettingNames()
	return [
		{
			heading: t('forms', 'Not available or not allowed on this server'),
			items: droppedKeys.flatMap((key) => settingNames.get(key) ?? []),
		},
		{
			heading: t('forms', 'Unknown settings of a newer version of Forms'),
			items: droppedKeys.filter((key) => !settingNames.has(key)),
		},
	]
}

/**
 * Tell the user what the server left out
 *
 * @param imported The response of the import.
 */
function reportOmissions(imported: ImportedForm): void {
	const { droppedKeys, skippedLabels } = imported
	const blocks = [
		...getOmissions(droppedKeys),
		{
			heading: t('forms', 'Labels that could not be added'),
			items: skippedLabels,
		},
	].filter(({ items }) => items.length)
	if (blocks.length) {
		spawnDialog(FormImportNoticeDialog, { blocks })
	}
}
