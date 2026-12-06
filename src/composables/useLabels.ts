/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FormsForm, FormsLabel } from '../types/Entities.d.ts'

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, ref, toRaw } from 'vue'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'

const nameMaxLength = loadState<Record<string, number>>(
	'forms',
	'maxStringLengths',
).labelName

const labels = ref<FormsLabel[]>([])

const customLabels = computed(() =>
	labels.value.filter((label) => label.type === 'custom'),
)

const formLabelRequests = new Map<number, Promise<void>>()

/**
 * Whether another label of the user has this name, ignoring case.
 *
 * @param name The trimmed name.
 * @param except The label that is renamed.
 * @return True if the name is taken.
 */
function isNameTaken(name: string, except?: FormsLabel): boolean {
	const folded = name.toLocaleLowerCase()
	return customLabels.value.some(
		(label) => label !== except && label.name.toLocaleLowerCase() === folded,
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
 * Store the order of the labels and built-in sections on the server, reload them if that fails.
 */
async function saveOrder(): Promise<void> {
	try {
		await axios.put(generateOcsUrl('apps/forms/api/v3/labels/order'), {
			labelIds: labels.value.map((label) => label.id),
		})
	} catch (error) {
		logger.error('Error while changing the order of the labels', { error })
		showError(t('forms', 'Could not change the order of the labels'))
		await loadLabels()
	}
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
 */
async function renameLabel(label: FormsLabel, name: string): Promise<void> {
	const trimmed = name.trim()
	if (trimmed === label.name || !checkName(trimmed, label)) {
		return
	}
	try {
		await axios.patch(
			generateOcsUrl('apps/forms/api/v3/labels/{id}', { id: label.id }),
			{ name: trimmed },
		)
		label.name = trimmed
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
 * Collapse or expand the section of a label or built-in section.
 *
 * @param label The label.
 * @param collapsed Whether the section is collapsed.
 */
async function setLabelCollapsed(
	label: FormsLabel,
	collapsed: boolean,
): Promise<void> {
	label.collapsed = collapsed
	try {
		await axios.put(
			generateOcsUrl('apps/forms/api/v3/labels/{id}/collapsed', {
				id: label.id,
			}),
			{ collapsed },
		)
	} catch (error) {
		logger.error('Error while collapsing a section', { error })
		showError(t('forms', 'Could not save whether the section is collapsed'))
		label.collapsed = !collapsed
	}
}

/**
 * Move a label to the place of another one; labels in between move by one place.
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
 * requests of one form are sent one after another, and a failed one is undone unless
 * the labels were changed again meanwhile.
 *
 * @param form The form.
 * @param labelIds The ids of the labels the form gets.
 */
async function setFormLabels(form: FormsForm, labelIds: number[]): Promise<void> {
	const previous = form.labels ?? []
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
			} catch (error) {
				logger.error('Error while changing the labels of a form', { error })
				showError(t('forms', 'Could not change the labels of the form'))
				if (toRaw(form.labels) === labelIds) {
					form.labels = previous
				}
			}
		},
	)
	formLabelRequests.set(form.id, request)
	await request
	if (formLabelRequests.get(form.id) === request) {
		formLabelRequests.delete(form.id)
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
