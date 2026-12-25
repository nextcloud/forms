/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from '@nextcloud/l10n'

export const TECHNICAL_NAME_MAX_LENGTH = 200

/**
 * Why a technical name cannot be used, or an empty string if it can; an empty name means no name
 *
 * @param name the technical name
 * @param taken names used by the other questions of the form
 */
export function technicalNameError(name: string, taken: string[] = []): string {
	if (name === '') {
		return ''
	}
	if (name.length > TECHNICAL_NAME_MAX_LENGTH || !/^[a-z][a-z0-9_]*$/.test(name)) {
		return t(
			'forms',
			'Technical name must start with a lowercase letter and only contain lowercase letters, numbers, and underscores.',
		)
	}
	if (taken.includes(name)) {
		return t('forms', 'This technical name is already used.')
	}
	return ''
}
