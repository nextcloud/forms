/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from '@nextcloud/l10n'

export const TECHNICAL_NAME_MAX_LENGTH = 200
export const SUGGESTED_NAME_MAX_LENGTH = 40

/**
 * Why a technical name cannot be used, or an empty string if it can; an empty name means no name
 *
 * @param name the technical name
 * @param taken names used by the other questions of the form, or the other options of the question
 * @param reserved names that may not be used
 */
export function technicalNameError(
	name: string,
	taken: string[] = [],
	reserved: string[] = [],
): string {
	if (name === '') {
		return ''
	}
	if (name.length > TECHNICAL_NAME_MAX_LENGTH || !/^[a-z][a-z0-9_]*$/.test(name)) {
		return t(
			'forms',
			'Technical name must start with a lowercase letter and only contain lowercase letters, numbers, and underscores.',
		)
	}
	if (reserved.includes(name)) {
		return t('forms', 'The technical name "{name}" is reserved.', { name })
	}
	if (taken.includes(name)) {
		return t('forms', 'This technical name is already used.')
	}
	return ''
}

/**
 * Suggest a technical name from the text of a question or option: Latin letters without accents and numbers, the other
 * characters joined to underscores, starting with a letter, at most {@link SUGGESTED_NAME_MAX_LENGTH} characters and
 * with the first free suffix `_2`, `_3`, … if the name is taken
 *
 * @param text the text of the question or option
 * @param taken names used by the other questions of the form, or the other options of the question
 * @param reserved names that may not be used
 * @return the suggested name, or an empty string if the text has no letter to start one
 */
export function suggestTechnicalName(
	text: string,
	taken: string[] = [],
	reserved: string[] = [],
): string {
	const base = text
		.normalize('NFKD')
		.replace(/\p{M}/gu, '')
		.replace(/ß/g, 'ss')
		.toLowerCase()
		.replace(/[^a-z0-9]+/g, '_')
		.replace(/^[^a-z]+/, '')
		.slice(0, SUGGESTED_NAME_MAX_LENGTH)
		.replace(/_+$/, '')
	if (base === '') {
		return ''
	}
	let name = base
	for (let suffix = 2; taken.includes(name) || reserved.includes(name); suffix++) {
		name = `${base}_${suffix}`
	}
	return name
}
