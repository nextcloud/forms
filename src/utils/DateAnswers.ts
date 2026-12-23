/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FormsQuestion, FormsQuestionSummary } from '../types/Entities.d.ts'

import moment from '@nextcloud/moment'
import answerTypes from '../models/AnswerTypes.ts'

/**
 * The types of the date, datetime and time questions by question id
 *
 * @param questions the questions of the form
 */
function getDateQuestionTypes(
	questions: FormsQuestion[],
): Record<number, keyof typeof answerTypes> {
	return Object.fromEntries(
		questions
			.filter(
				(question) =>
					question.type === 'date'
					|| question.type === 'datetime'
					|| question.type === 'time',
			)
			.map((question) => [question.id, question.type]),
	)
}

/**
 * Format a stored date answer for display, unchanged if it is no valid date
 *
 * @param type the question type
 * @param text the stored answer
 */
export function formatDate(type: keyof typeof answerTypes, text: string): string {
	const date = moment(text, answerTypes[type].storageFormat)
	return date.isValid() ? date.format(answerTypes[type].momentFormat) : text
}

/**
 * Format the date answers of submissions for display, in place
 *
 * @param submissions the submissions
 * @param questions the questions of the form
 */
export function formatDateAnswers<
	T extends { answers: { questionId: number; text: string }[] },
>(submissions: T[], questions: FormsQuestion[]): T[] {
	const dateQuestions = getDateQuestionTypes(questions)

	submissions.forEach((submission) => {
		submission.answers
			.filter((answer) => answer.questionId in dateQuestions)
			.forEach((answer) => {
				answer.text = formatDate(
					dateQuestions[answer.questionId],
					answer.text,
				)
			})
	})

	return submissions
}

/**
 * Format the date answers of question summaries for display, by question id
 *
 * @param questionSummaries the summaries of the questions
 * @param questions the questions of the form
 */
export function formatDateSummaries(
	questionSummaries: FormsQuestionSummary[],
	questions: FormsQuestion[],
): Record<number, FormsQuestionSummary> {
	const dateQuestions = getDateQuestionTypes(questions)

	return Object.fromEntries(
		questionSummaries.map((summary) => {
			const type = dateQuestions[summary.questionId]
			if (type && summary.answers) {
				summary.answers = summary.answers.map((answer) => ({
					...answer,
					text: formatDate(type, answer.text),
					end:
						answer.end === undefined
							? undefined
							: formatDate(type, answer.end),
				}))
			}
			return [summary.questionId, summary]
		}),
	)
}
