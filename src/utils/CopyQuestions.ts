/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FormsForm } from '../types/Entities.d.ts'

import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { PERMISSION_TYPES } from '../models/Permissions.ts'
import OcsResponse2Data from './OcsResponse2Data.ts'
import { QUESTION_TYPE_SECTION } from './Sections.ts'

/**
 * Most questions one request can copy, as `Constants::MAX_COPIED_QUESTIONS` on the server
 */
export const MAX_COPIED_QUESTIONS = 1000

/**
 * Load the forms the current user owns and the forms shared with them for editing
 */
export async function loadEditableForms(): Promise<FormsForm[]> {
	const [owned, shared] = await Promise.all(
		['owned', 'shared'].map((type) =>
			axios.get(
				generateOcsUrl('apps/forms/api/v3/forms?type={type}', { type }),
			),
		),
	)
	return [
		...(OcsResponse2Data<FormsForm[]>(owned) ?? []),
		...(OcsResponse2Data<FormsForm[]>(shared) ?? []).filter((form) =>
			form.permissions?.includes(PERMISSION_TYPES.PERMISSION_EDIT),
		),
	]
}

/**
 * The sections of a form to paste into, with their index among the questions of the form
 *
 * @param questions the questions of the form, in their order
 */
export function getSectionChoices(
	questions: { type: string; text: string }[],
): { index: number; label: string }[] {
	return questions
		.map((question, index) => ({ question, index }))
		.filter(({ question }) => question.type === QUESTION_TYPE_SECTION)
		.map(({ question, index }) => ({
			index,
			label: question.text || t('forms', 'Untitled section'),
		}))
}

/**
 * The 1-based position at the end of a section, `null` for the end of the form
 *
 * @param sections the sections of the form, see getSectionChoices()
 * @param index the index of the section among the questions of the form
 */
export function getEndOfSection(
	sections: { index: number }[],
	index: number,
): number | null {
	const next = sections.find((section) => section.index > index)
	return next ? next.index + 1 : null
}

/**
 * The adjustments the server made to copied questions, from the `X-Forms-Adjusted` header
 *
 * @param response the response of the copy request
 * @param response.headers its headers
 */
export function getAdjustments(response: {
	headers: Record<string, unknown>
}): Set<string> {
	return new Set(
		String(response.headers['x-forms-adjusted'] ?? '')
			.split(',')
			.map((member) => member.split('=')[0].trim()),
	)
}
