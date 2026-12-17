/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from '@nextcloud/l10n'

export const questionMenuCategories = [
	{
		key: 'text',
		name: t('forms', 'Text'),
		types: ['short', 'long'],
	},
	{
		key: 'choice',
		name: t('forms', 'Choice'),
		types: ['multiple', 'multiple_unique', 'dropdown'],
	},
	{
		key: 'dateTime',
		name: t('forms', 'Date/Time'),
		types: ['date', 'time', 'datepoll'],
	},
] as const

export const directQuestionTypes = [
	'linearscale',
	'grid',
	'ranking',
	'color',
	'file',
]
