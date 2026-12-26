/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type {
	DatePollVote,
	FormsOption,
	FormsQuestion,
	GridQuestionValues,
} from '../types/Entities.d.ts'

import {
	GridCellType,
	OptionType,
	QUESTION_EXTRASETTINGS_OTHER_PREFIX,
} from '../models/Constants.ts'
import validationTypes from '../models/ValidationTypes.ts'
import { splitRegex, validateExpression } from './RegularExpression.ts'
import { getPages, QUESTION_TYPE_SECTION } from './Sections.ts'

type AnswerValue = string[] | GridQuestionValues | Record<string, DatePollVote>

/** The question types a link cannot pre-fill */
const TYPES_WITHOUT_PREFILL = ['content', 'datepoll', 'file', 'section']

/** The start of the value of an answer "Other" in a link */
const OTHER_PREFIX = 'other:'

const TECHNICAL_NAME = /^[a-z][a-z0-9_]*$/
const NUMBER = /^-?(\d+|\d*\.\d+)(e[+-]?\d+)?$/i

/**
 * Whether a link can pre-fill the answer of a question
 *
 * @param question the question
 */
export function isPrefillable(question: Pick<FormsQuestion, 'type'>): boolean {
	return !TYPES_WITHOUT_PREFILL.includes(question.type)
}

/**
 * Whether the form hides a question from respondents and takes its answer from the link; question types a link cannot pre-fill are never hidden
 *
 * @param question the question
 */
export function isHidden(question: FormsQuestion): boolean {
	return isPrefillable(question) && question.extraSettings?.hidden === true
}

/**
 * The questions without the hidden ones, and without the sections that only have hidden ones
 *
 * @param questions the questions and sections in their order
 */
export function withoutHiddenQuestions<T extends FormsQuestion>(
	questions: T[],
): T[] {
	return getPages(questions).flatMap((page) => {
		const shown = page.filter((question) => !isHidden(question))
		return shown.length === page.length
			|| shown.some((question) => question.type !== QUESTION_TYPE_SECTION)
			? shown
			: []
	})
}

/**
 * The options of a question of one type, in their order
 *
 * @param question the question
 * @param optionType the type of the options
 */
function getOptions(question: FormsQuestion, optionType: OptionType): FormsOption[] {
	return (question.options ?? []).filter(
		(option) => option.optionType === optionType,
	)
}

/**
 * The parameters that address a question: its technical name if it is valid and unique in the form, and its correlation ID
 *
 * @param question the question
 * @param questions the questions of the form
 */
function getKeys(question: FormsQuestion, questions: FormsQuestion[]): string[] {
	const name = question.name ?? ''
	const isUsable =
		TECHNICAL_NAME.test(name)
		&& questions.filter((other) => other.name === name).length === 1
	return isUsable ? [name, question.correlationId] : [question.correlationId]
}

/**
 * Whether a short answer fits the input type of its question
 *
 * @param question the question
 * @param value the answer
 */
function isValidShortAnswer(question: FormsQuestion, value: string): boolean {
	const type = String(question.extraSettings?.validationType || 'text')
	if (type === 'number') {
		return NUMBER.test(value)
	}
	const regex = String(question.extraSettings?.validationRegex ?? '')
	return (
		validateExpression(regex)
		&& (validationTypes[type]?.validate(value, splitRegex(regex)) ?? false)
	)
}

/**
 * Whether a value is an existing date, time, or date and time in ISO 8601 without seconds and time zone
 *
 * @param type the question type
 * @param value the value
 */
function isIsoDate(type: string, value: string): boolean {
	const format = {
		date: /^\d{4}-\d{2}-\d{2}$/,
		datetime: /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/,
		time: /^\d{2}:\d{2}$/,
	}[type]
	if (!format?.test(value)) {
		return false
	}
	const iso = type === 'time' ? `1970-01-01T${value}` : value
	const date = new Date(type === 'date' ? iso : `${iso}Z`)
	return !isNaN(date.getTime()) && date.toISOString().startsWith(iso)
}

/**
 * A limit of a date question as `YYYY-MM-DD`, or of a time question as `HH:mm`
 *
 * @param limit the stored limit, a date limit may be a timestamp
 */
function toLimit(limit: unknown): string | null {
	if (limit === undefined || limit === null || limit === '') {
		return null
	}
	return /^-?\d+$/.test(String(limit))
		? new Date(Number(limit) * 1000).toISOString().slice(0, 10)
		: String(limit)
}

/**
 * The answer to a date, time or datetime question, empty unless all values are valid, in order and within the limits
 *
 * @param question the question
 * @param values the values of the link, two for a range
 */
function toDateAnswer(question: FormsQuestion, values: string[]): string[] {
	const { dateRange, timeRange, dateMin, dateMax, timeMin, timeMax } =
		question.extraSettings ?? {}
	const isRange = question.type === 'date' ? !!dateRange : !!timeRange
	const min = toLimit(question.type === 'time' ? timeMin : dateMin)
	const max = toLimit(question.type === 'time' ? timeMax : dateMax)
	const dates = values.slice(0, isRange ? 2 : 1)
	const isValid =
		dates.length === (isRange ? 2 : 1)
		&& dates.every(
			(date) =>
				isIsoDate(question.type, date)
				&& (min === null || date >= min)
				&& (max === null || date <= max),
		)
		&& (!isRange || dates[0] <= dates[1])
	return isValid ? dates.map((date) => date.replace('T', ' ')) : []
}

/**
 * The answer to a question with options, without values that are no option and without repeated ones
 *
 * @param question the question
 * @param values the values of the link
 */
function toChoiceAnswer(question: FormsQuestion, values: string[]): string[] {
	const options = getOptions(question, OptionType.Choice)
	const other = values.find(
		(value) =>
			value.startsWith(OTHER_PREFIX) && value.length > OTHER_PREFIX.length,
	)
	const choices = values.flatMap((value) => {
		if (value === other) {
			return (
				QUESTION_EXTRASETTINGS_OTHER_PREFIX
				+ value.slice(OTHER_PREFIX.length)
			)
		}
		const option = options.find((option) => option.correlationId === value)
		return option ? String(option.id) : []
	})
	return [...new Set(choices)]
}

/**
 * The answer to a grid question
 *
 * @param question the question
 * @param params the parameters of the link, one or more per row
 */
function toGridAnswer(
	question: FormsQuestion,
	params: URLSearchParams,
): GridQuestionValues {
	const type = question.extraSettings?.questionType ?? GridCellType.Radio
	const columns = getOptions(question, OptionType.Column)
	const answer: GridQuestionValues = {}
	for (const row of getOptions(question, OptionType.Row)) {
		const cells = params.getAll(row.correlationId).flatMap((value) => {
			const [key, number] = value.split(':')
			const column = columns.find((column) => column.correlationId === key)
			const isValid =
				type === GridCellType.Number
					? NUMBER.test(number ?? '')
					: number === undefined
			return column && isValid ? [{ id: String(column.id), number }] : []
		})
		if (cells.length === 0) {
			continue
		}
		if (type === GridCellType.Number) {
			answer[row.id] = Object.fromEntries(
				cells.map(({ id, number }) => [id, number]),
			)
		} else if (type === GridCellType.Checkbox) {
			answer[row.id] = [...new Set(cells.map(({ id }) => id))]
		} else {
			answer[row.id] = cells[0].id
		}
	}
	return answer
}

/**
 * The answers a link pre-fills by question id; unknown questions and invalid values are left out
 *
 * @param questions the questions of the form
 * @param params the parameters of the link
 */
export function getPrefilledAnswers(
	questions: FormsQuestion[],
	params: URLSearchParams,
): Record<number, string[] | GridQuestionValues> {
	const answers: Record<number, string[] | GridQuestionValues> = {}
	for (const question of questions.filter(isPrefillable)) {
		if (question.type === 'grid') {
			const answer = toGridAnswer(question, params)
			if (Object.keys(answer).length > 0) {
				answers[question.id] = answer
			}
			continue
		}

		const values = getKeys(question, questions)
			.flatMap((key) => params.getAll(key))
			.filter((value) => value !== '')
		let answer: string[]
		switch (question.type) {
			case 'date':
			case 'datetime':
			case 'time':
				answer = toDateAnswer(question, values)
				break
			case 'multiple':
			case 'ranking':
				answer = toChoiceAnswer(question, values)
				break
			case 'multiple_unique':
			case 'dropdown':
				answer = toChoiceAnswer(question, values).slice(0, 1)
				break
			case 'short':
				answer = values
					.slice(0, 1)
					.filter((value) => isValidShortAnswer(question, value))
				break
			case 'color':
				answer = values
					.slice(0, 1)
					.filter((value) => /^#[a-f0-9]{6}$/i.test(value))
				break
			default:
				answer = values.slice(0, 1)
		}
		if (answer.length > 0) {
			answers[question.id] = answer
		}
	}
	return answers
}

/**
 * The parameters of a link that pre-fills the given answers
 *
 * @param questions the questions of the form
 * @param answers the answers by question id
 */
export function getPrefillParams(
	questions: FormsQuestion[],
	answers: Record<number, AnswerValue>,
): URLSearchParams {
	const params = new URLSearchParams()
	for (const question of questions.filter(isPrefillable)) {
		const answer = answers[question.id]
		if (answer === undefined) {
			continue
		}
		const optionKeys = new Map(
			(question.options ?? []).map((option) => [
				String(option.id),
				option.correlationId,
			]),
		)

		if (!Array.isArray(answer)) {
			for (const [rowId, cells] of Object.entries(answer)) {
				const values =
					typeof cells === 'object' && !Array.isArray(cells)
						? Object.entries(cells)
								.filter(([, number]) => String(number) !== '')
								.map(
									([columnId, number]) =>
										`${optionKeys.get(columnId)}:${number}`,
								)
						: [cells]
								.flat()
								.map((columnId) => optionKeys.get(String(columnId)))
				values.forEach((value) => {
					params.append(optionKeys.get(rowId) ?? '', value ?? '')
				})
			}
			continue
		}

		const [key] = getKeys(question, questions)
		for (const value of answer.map(String)) {
			let text = value
			if (value.startsWith(QUESTION_EXTRASETTINGS_OTHER_PREFIX)) {
				text =
					OTHER_PREFIX
					+ value.slice(QUESTION_EXTRASETTINGS_OTHER_PREFIX.length)
			} else if (question.type === 'datetime') {
				text = value.replace(' ', 'T')
			} else if (optionKeys.has(value)) {
				text = optionKeys.get(value)!
			}
			if (text !== '' && text !== OTHER_PREFIX) {
				params.append(key, text)
			}
		}
	}
	return params
}
