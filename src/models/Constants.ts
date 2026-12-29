/*!
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from '@nextcloud/l10n'

/**
 * Represents the state of a form.
 *
 * Possible values:
 * - `FormActive` (0): The form is currently active and can be interacted with.
 * - `FormClosed` (1): The form is closed and no longer accepting input.
 * - `FormArchived` (2): The form is archived and stored for reference.
 *
 * Keep in sync with Constants.php
 */
export enum FormState {
	FormActive = 0,
	FormClosed = 1,
	FormArchived = 2,
}

/**
 * The debounce time in milliseconds for input events.
 *
 * This constant is used to limit the rate at which input-related
 * operations are triggered, improving performance and user experience.
 */
export const INPUT_DEBOUNCE_MS = 400

/**
 * The time in milliseconds without typing after which a typed media address is saved
 */
export const MEDIA_URL_DEBOUNCE_MS = 5000

/**
 * The number of questions from which on a form counts as large
 */
export const LARGE_FORM_QUESTIONS = 200

/**
 * The time in milliseconds to show the note about a large form before it is rendered
 */
export const LARGE_FORM_NOTE_MS = 100

/**
 * A constant representing the prefix used for identifying "other" answers
 */
export const QUESTION_EXTRASETTINGS_OTHER_PREFIX = 'system-other-answer:'

export enum OptionType {
	Row = 'row',
	Column = 'column',
	Choice = 'choice',
}

export enum GridCellType {
	Checkbox = 'checkbox',
	Number = 'number',
	Radio = 'radio',
}

export enum LinearScaleType {
	Rating = 'rating',
	Promoter = 'promoter',
}

/**
 * Default labels of the lowest and the highest value of a linear scale
 *
 * @param questionType the sub type of the linear scale, if any
 */
export function getLinearScaleDefaultLabels(questionType?: string): {
	lowest: string
	highest: string
} {
	if (questionType === LinearScaleType.Promoter) {
		return {
			lowest: t('forms', 'Not at all likely'),
			highest: t('forms', 'Extremely likely'),
		}
	}
	return {
		lowest: t('forms', 'Strongly disagree'),
		highest: t('forms', 'Strongly agree'),
	}
}

/**
 * The votes a date poll slot can get. Keep in sync with Constants.php
 */
export const DATEPOLL_VOTES = ['yes', 'no', 'maybe'] as const
