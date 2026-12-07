/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FormsForm, FormsLabel } from '../types/Entities.d.ts'

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, ref } from 'vue'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'

/** Most characters a label name can have */
export const nameMaxLength = loadState<Record<string, number>>(
	'forms',
	'maxStringLengths',
).labelName

const maxLabels = loadState<{ perUser: number; perForm: number }>(
	'forms',
	'maxLabels',
)

/** Most labels a user can have */
export const maxLabelsPerUser = maxLabels.perUser

/** Most labels a user can give to one form */
export const maxLabelsPerForm = maxLabels.perForm

const labels = ref<FormsLabel[]>([])

const customLabels = computed(() =>
	labels.value.filter((label) => label.type === 'custom'),
)

const formLabelRequests = new Map<number, Promise<void>>()

const savedFormLabels = new Map<number, number[]>()

const collapsedRequests = new Map<number, Promise<void>>()

const savedCollapsed = new Map<number, boolean>()

let orderRequest = Promise.resolve()
let orderVersion = 0

/**
 * Whether another label of the user has this name, ignoring case.
 *
 * @param name The trimmed name.
 * @param except The label that is renamed.
 * @return True if the name is taken.
 */
function isNameTaken(name: string, except?: FormsLabel): boolean {
	const folded = name.toLowerCase()
	return customLabels.value.some(
		(label) => label !== except && label.name.toLowerCase() === folded,
	)
}

/**
 * Check a label name and tell the user why it cannot be used.
 *
 * @param name The trimmed name.
 * @param except The label that is renamed.
 * @return True if the name can be used.
 */
function checkName(name: string, except?: FormsLabel): boolean {
	if (name === '') {
		showError(t('forms', 'Label names cannot be empty'))
		return false
	}
	if ([...name].length > nameMaxLength) {
		showError(
			t('forms', 'Label names can have at most {count} characters', {
				count: nameMaxLength,
			}),
		)
		return false
	}
	if (isNameTaken(name, except)) {
		showError(
			t(
				'forms',
				'A label named "{name}" already exists',
				{ name },
				{ escape: false, sanitize: false },
			),
		)
		return false
	}
	return true
}

/**
 * Store the order of the labels and built-in sections on the server. Requests are sent one
 * after another and only the latest order is sent; the labels are reloaded if storing it fails.
 */
function saveOrder(): Promise<void> {
	const version = ++orderVersion
	orderRequest = orderRequest.then(async () => {
		if (version !== orderVersion) {
			return
		}
		try {
			await axios.put(generateOcsUrl('apps/forms/api/v3/labels/order'), {
				labelIds: labels.value.map((label) => label.id),
			})
		} catch (error) {
			logger.error('Error while changing the order of the labels', { error })
			showError(t('forms', 'Could not change the order of the labels'))
			if (version === orderVersion) {
				await loadLabels()
			}
		}
	})
	return orderRequest
}

/**
 * Load the labels and built-in sections of the current user in their order.
 */
async function loadLabels(): Promise<void> {
	try {
		labels.value = OcsResponse2Data<FormsLabel[]>(
			await axios.get(generateOcsUrl('apps/forms/api/v3/labels')),
		)
	} catch (error) {
		logger.error('Error while loading the labels', { error })
		showError(t('forms', 'An error occurred while loading the labels'))
	}
}

/**
 * Create a label, placed after the user's last label, or after Favorites for the first one.
 *
 * @param name The name of the label.
 * @return The new label, or null if it was not created.
 */
async function createLabel(name: string): Promise<FormsLabel | null> {
	const trimmed = name.trim()
	if (!checkName(trimmed)) {
		return null
	}
	if (customLabels.value.length >= maxLabelsPerUser) {
		showError(
			t('forms', 'You can have at most {count} labels', {
				count: maxLabelsPerUser,
			}),
		)
		return null
	}
	try {
		const label = OcsResponse2Data<FormsLabel>(
			await axios.post(generateOcsUrl('apps/forms/api/v3/labels'), {
				name: trimmed,
			}),
		)
		if (labels.value.every((other) => other.type === 'custom')) {
			await loadLabels()
			return label
		}
		const anchor = labels.value
			.map((other) => other.type)
			.lastIndexOf(customLabels.value.length > 0 ? 'custom' : 'favorites')
		labels.value.splice(anchor + 1, 0, label)
		return label
	} catch (error) {
		logger.error('Error while creating a label', { error })
		showError(
			t(
				'forms',
				'Could not create the label "{name}"',
				{ name: trimmed },
				{ escape: false, sanitize: false },
			),
		)
		return null
	}
}

/**
 * Rename a label.
 *
 * @param label The label.
 * @param name The new name.
 * @return False if the label could not be renamed.
 */
async function renameLabel(label: FormsLabel, name: string): Promise<boolean> {
	const trimmed = name.trim()
	if (trimmed === label.name) {
		return true
	}
	if (!checkName(trimmed, label)) {
		return false
	}
	try {
		await axios.patch(
			generateOcsUrl('apps/forms/api/v3/labels/{id}', { id: label.id }),
			{ name: trimmed },
		)
		label.name = trimmed
		return true
	} catch (error) {
		logger.error('Error while renaming a label', { error })
		showError(
			t(
				'forms',
				'Could not rename the label "{name}"',
				{ name: label.name },
				{ escape: false, sanitize: false },
			),
		)
		return false
	}
}

/**
 * Delete a label; the server takes it off all forms.
 *
 * @param label The label.
 * @return True if the label was deleted.
 */
async function deleteLabel(label: FormsLabel): Promise<boolean> {
	try {
		await axios.delete(
			generateOcsUrl('apps/forms/api/v3/labels/{id}', { id: label.id }),
		)
		labels.value = labels.value.filter((other) => other.id !== label.id)
		return true
	} catch (error) {
		logger.error('Error while deleting a label', { error })
		showError(
			t(
				'forms',
				'Could not delete the label "{name}"',
				{ name: label.name },
				{ escape: false, sanitize: false },
			),
		)
		return false
	}
}

/**
 * Collapse or expand the section of a label or built-in section. The requests of one
 * section are sent one after another, and if the last one fails the section gets back
 * the state last stored.
 *
 * @param label The label.
 * @param collapsed Whether the section is collapsed.
 */
async function setLabelCollapsed(
	label: FormsLabel,
	collapsed: boolean,
): Promise<void> {
	if (!collapsedRequests.has(label.id)) {
		savedCollapsed.set(label.id, label.collapsed)
	}
	label.collapsed = collapsed
	const request = (collapsedRequests.get(label.id) ?? Promise.resolve()).then(
		async () => {
			try {
				await axios.put(
					generateOcsUrl('apps/forms/api/v3/labels/{id}/collapsed', {
						id: label.id,
					}),
					{ collapsed },
				)
				savedCollapsed.set(label.id, collapsed)
			} catch (error) {
				logger.error('Error while collapsing a section', { error })
				showError(
					t('forms', 'Could not save whether the section is collapsed'),
				)
				const current = labels.value.find((other) => other.id === label.id)
				if (current && collapsedRequests.get(label.id) === request) {
					current.collapsed = savedCollapsed.get(label.id) ?? !collapsed
				}
			}
		},
	)
	collapsedRequests.set(label.id, request)
	await request
	if (collapsedRequests.get(label.id) === request) {
		collapsedRequests.delete(label.id)
		savedCollapsed.delete(label.id)
	}
}

/**
 * Move a label to the place of another one; labels in between move by one place. The
 * labels are reordered at once, the returned promise settles once the order is stored.
 *
 * @param label The label to move.
 * @param target The label whose place it takes.
 */
async function moveLabel(label: FormsLabel, target: FormsLabel): Promise<void> {
	const from = labels.value.indexOf(label)
	const to = labels.value.indexOf(target)
	if (from < 0 || to < 0 || from === to) {
		return
	}
	const reordered = [...labels.value]
	reordered.splice(from, 1)
	reordered.splice(to, 0, label)
	labels.value = reordered
	await saveOrder()
}

/**
 * Replace the labels of the current user on a form. The form shows them at once; the
 * requests of one form are sent one after another, and if the last one fails the form
 * gets back the labels last stored.
 *
 * @param form The form.
 * @param labelIds The ids of the labels the form gets.
 */
async function setFormLabels(form: FormsForm, labelIds: number[]): Promise<void> {
	if (!formLabelRequests.has(form.id)) {
		savedFormLabels.set(form.id, form.labels ?? [])
	}
	form.labels = labelIds
	const request = (formLabelRequests.get(form.id) ?? Promise.resolve()).then(
		async () => {
			try {
				await axios.put(
					generateOcsUrl('apps/forms/api/v3/forms/{id}/labels', {
						id: form.id,
					}),
					{ labelIds },
				)
				savedFormLabels.set(form.id, labelIds)
			} catch (error) {
				logger.error('Error while changing the labels of a form', { error })
				showError(t('forms', 'Could not change the labels of the form'))
				if (formLabelRequests.get(form.id) === request) {
					form.labels = savedFormLabels.get(form.id) ?? []
				}
			}
		},
	)
	formLabelRequests.set(form.id, request)
	await request
	if (formLabelRequests.get(form.id) === request) {
		formLabelRequests.delete(form.id)
		savedFormLabels.delete(form.id)
	}
}

/**
 * The labels of the current user and the actions on them, shared by the whole app.
 */
export function useLabels() {
	return {
		labels,
		customLabels,
		loadLabels,
		createLabel,
		renameLabel,
		deleteLabel,
		moveLabel,
		setLabelCollapsed,
		setFormLabels,
	}
}
