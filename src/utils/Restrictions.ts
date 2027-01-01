/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getCanonicalLocale, n, t } from '@nextcloud/l10n'

export type RestrictionSettings = {
	lengthMax?: number
	lengthMin?: number
	numberExclude?: boolean
	numberInteger?: boolean
	numberMax?: number
	numberMin?: number
	textContains?: string
	textNotContains?: string
}

export type NumberRestriction =
	| 'any'
	| 'between'
	| 'notBetween'
	| 'greaterThan'
	| 'atLeast'
	| 'lessThan'
	| 'atMost'
	| 'equal'
	| 'notEqual'

export type RestrictionKind =
	'length' | 'contains' | 'notContains' | 'number' | 'whole'

/**
 * The extra settings of all restrictions, each removed
 */
export const NO_RESTRICTIONS: Record<keyof RestrictionSettings, undefined> = {
	lengthMax: undefined,
	lengthMin: undefined,
	numberExclude: undefined,
	numberInteger: undefined,
	numberMax: undefined,
	numberMin: undefined,
	textContains: undefined,
	textNotContains: undefined,
}

export type Restriction = {
	hint: string
	isValid: (answer: string) => boolean
}

/**
 * The number of characters of an answer, counting each Unicode code point once
 *
 * @param answer the answer
 */
export function answerLength(answer: string): number {
	return [...answer].length
}

/**
 * The number restriction the range settings of a question describe
 *
 * @param settings the extra settings of the question
 */
export function numberRestriction(settings: RestrictionSettings): NumberRestriction {
	const { numberMin: min, numberMax: max, numberExclude: exclude } = settings
	if (min !== undefined && max !== undefined) {
		if (min === max) {
			return exclude ? 'notEqual' : 'equal'
		}
		return exclude ? 'notBetween' : 'between'
	}
	if (min !== undefined) {
		return exclude ? 'lessThan' : 'atLeast'
	}
	if (max !== undefined) {
		return exclude ? 'greaterThan' : 'atMost'
	}
	return 'any'
}

/**
 * The lowest power of ten with one digit more than the whole part of a number,
 * like 100 for 18 and 10 for 0
 *
 * @param number the number
 */
function nextPowerOfTen(number: number): number {
	return 10 ** BigInt(Math.trunc(Math.abs(number))).toString().length
}

/**
 * The range proposed when switching to a range restriction: an existing range stays,
 * a highest number becomes 0 to it, a lowest number goes up to the next power
 * of ten, and an equal number becomes 0 to its double
 *
 * @param min the current lowest number
 * @param max the current highest number
 */
function proposedRange(min?: number, max?: number): [number, number] {
	if (min !== undefined && max !== undefined) {
		if (min < max) {
			return [min, max]
		}
		return min === 0 ? [0, 10] : [Math.min(0, min * 2), Math.max(0, min * 2)]
	}
	if (min !== undefined) {
		return [min, nextPowerOfTen(min)]
	}
	if (max !== undefined) {
		return max > 0 ? [0, max] : [-nextPowerOfTen(max), max]
	}
	return [0, 100]
}

/**
 * The range settings for a number restriction, keeping the current numbers where possible
 *
 * @param restriction the new number restriction
 * @param settings the current extra settings of the question
 */
export function numberRestrictionSettings(
	restriction: NumberRestriction,
	settings: RestrictionSettings,
): Pick<RestrictionSettings, 'numberExclude' | 'numberMax' | 'numberMin'> {
	const { numberMin: min, numberMax: max } = settings
	const low = min ?? max ?? 0
	switch (restriction) {
		case 'between':
		case 'notBetween': {
			const [rangeMin, rangeMax] = proposedRange(min, max)
			return {
				numberMin: rangeMin,
				numberMax: rangeMax,
				numberExclude: restriction === 'notBetween' || undefined,
			}
		}
		case 'atLeast':
		case 'lessThan':
			return {
				numberMin: low,
				numberMax: undefined,
				numberExclude: restriction === 'lessThan' || undefined,
			}
		case 'greaterThan':
			return { numberMin: undefined, numberMax: low, numberExclude: true }
		case 'atMost':
			return {
				numberMin: undefined,
				numberMax: max ?? low,
				numberExclude: undefined,
			}
		case 'equal':
		case 'notEqual':
			return {
				numberMin: low,
				numberMax: low,
				numberExclude: restriction === 'notEqual' || undefined,
			}
		default:
			return {
				numberMin: undefined,
				numberMax: undefined,
				numberExclude: undefined,
			}
	}
}

/**
 * Whether any answer restriction is set
 *
 * @param settings the extra settings of the question
 */
export function hasRestrictions(settings: RestrictionSettings): boolean {
	return Object.keys(NO_RESTRICTIONS).some(
		(key) => settings[key as keyof RestrictionSettings] !== undefined,
	)
}

/**
 * Why restrictions of different kinds contradict each other, so that no
 * answer can meet them all; null if they do not
 *
 * @param settings the extra settings of the question
 */
export function restrictionsConflict(settings: RestrictionSettings): string | null {
	const { textContains, textNotContains, lengthMax } = settings
	if (
		textContains
		&& textNotContains
		&& textContains.toLowerCase().includes(textNotContains.toLowerCase())
	) {
		return t('forms', 'The required text contains the excluded text')
	}
	if (textContains && lengthMax && answerLength(textContains) > lengthMax) {
		return t('forms', 'The required text is longer than the maximum length')
	}
	const { numberInteger, numberExclude, numberMin, numberMax } = settings
	if (
		numberInteger
		&& !numberExclude
		&& numberMin !== undefined
		&& numberMax !== undefined
		&& Math.ceil(numberMin) > numberMax
	) {
		return t('forms', 'No whole number is in this range')
	}
	return null
}

/**
 * The restriction of the length limits for respondents
 *
 * @param min the minimum number of characters
 * @param max the maximum number of characters
 */
function lengthRestriction(min?: number, max?: number): Restriction | null {
	let hint: string
	if (min && max) {
		hint =
			min === max
				? n(
						'forms',
						'Enter exactly %n character',
						'Enter exactly %n characters',
						min,
					)
				: t('forms', 'Enter between {min} and {max} characters', {
						min,
						max,
					})
	} else if (min) {
		hint = n(
			'forms',
			'Enter at least %n character',
			'Enter at least %n characters',
			min,
		)
	} else if (max) {
		hint = n(
			'forms',
			'Enter at most %n character',
			'Enter at most %n characters',
			max,
		)
	} else {
		return null
	}
	return {
		hint,
		isValid: (answer) => {
			const length = answerLength(answer)
			return (!min || length >= min) && (!max || length <= max)
		},
	}
}

/**
 * The restriction of the number range for respondents
 *
 * @param settings the extra settings of the question
 */
function numberRangeRestriction(settings: RestrictionSettings): Restriction | null {
	const restriction = numberRestriction(settings)
	if (restriction === 'any') {
		return null
	}
	const { numberMin, numberMax } = settings
	const format = new Intl.NumberFormat(getCanonicalLocale(), {
		maximumFractionDigits: 20,
	}).format
	const min = numberMin === undefined ? '' : format(numberMin)
	const max = numberMax === undefined ? '' : format(numberMax)
	const hints: Record<Exclude<NumberRestriction, 'any'>, string> = {
		between: t('forms', 'Enter a number from {min} to {max}', { min, max }),
		notBetween: t('forms', 'Enter a number below {min} or above {max}', {
			min,
			max,
		}),
		greaterThan: t('forms', 'Enter a number greater than {number}', {
			number: max,
		}),
		atLeast: t('forms', 'Enter a number of at least {min}', { min }),
		lessThan: t('forms', 'Enter a number less than {number}', { number: min }),
		atMost: t('forms', 'Enter a number of at most {max}', { max }),
		equal: t('forms', 'Enter the number {number}', { number: min }),
		notEqual: t('forms', 'Enter any number except {number}', { number: min }),
	}
	return {
		hint: hints[restriction],
		isValid: (answer) => {
			const number = Number(answer)
			if (answer.trim() === '' || isNaN(number)) {
				return true
			}
			const inRange =
				(numberMin === undefined || number >= numberMin)
				&& (numberMax === undefined || number <= numberMax)
			return settings.numberExclude ? !inRange : inRange
		},
	}
}

/**
 * The restriction that a number answer must be a whole number
 *
 * @param integer whether only whole numbers are accepted
 */
function wholeNumberRestriction(integer?: boolean): Restriction | null {
	if (!integer) {
		return null
	}
	return {
		hint: t('forms', 'Enter a whole number'),
		isValid: (answer) => {
			const number = Number(answer)
			return answer.trim() === '' || isNaN(number) || Number.isInteger(number)
		},
	}
}

/**
 * The restriction that an answer must or must not contain a text, ignoring case
 *
 * @param text the text to look for
 * @param contains whether the answer must contain the text or must not
 */
function containsRestriction(
	text: string | undefined,
	contains: boolean,
): Restriction | null {
	if (!text) {
		return null
	}
	const hint = contains
		? t('forms', 'Include “{text}”', { text }, { escape: false })
		: t('forms', 'Do not include “{text}”', { text }, { escape: false })
	return {
		hint,
		isValid: (answer) =>
			answer.toLowerCase().includes(text.toLowerCase()) === contains,
	}
}

/**
 * The restrictions of a text answer
 *
 * @param settings the extra settings of the question
 */
export function getRestrictions(settings: RestrictionSettings): Restriction[] {
	return [
		lengthRestriction(settings.lengthMin, settings.lengthMax),
		numberRangeRestriction(settings),
		wholeNumberRestriction(settings.numberInteger),
		containsRestriction(settings.textContains, true),
		containsRestriction(settings.textNotContains, false),
	].filter((restriction): restriction is Restriction => restriction !== null)
}

/**
 * Whether a text answer meets all restrictions of its question
 *
 * @param settings the extra settings of the question
 * @param answer the answer
 */
export function meetsRestrictions(
	settings: RestrictionSettings,
	answer: string,
): boolean {
	return getRestrictions(settings).every((restriction) =>
		restriction.isValid(answer),
	)
}
