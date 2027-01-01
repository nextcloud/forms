/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { DatePollVote, GridQuestionValues } from '../types/Entities.d.ts'

export type DatePollVotes = Record<string, DatePollVote>
export type AnswerValue = string[] | GridQuestionValues | DatePollVotes
export type AnswersMap = Record<number, AnswerValue>

/**
 * Whether an answer has values, not counting empty texts
 *
 * @param value the values of the answer
 */
export function hasValues(value: AnswerValue | undefined): boolean {
	return (
		value !== undefined
		&& (Array.isArray(value)
			? value.some((text) => text !== '')
			: Object.keys(value).length > 0)
	)
}

/**
 * Answers with all numbers as text
 *
 * @param values the answers by question id
 */
export function toTextValues(values: AnswersMap): AnswersMap {
	return JSON.parse(JSON.stringify(values), (_key, value) =>
		typeof value === 'number' ? String(value) : value,
	)
}
