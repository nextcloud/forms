/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { InjectionKey, Ref } from 'vue'

/** The question type of a section */
export const QUESTION_TYPE_SECTION = 'section'

/** The number of the section whose bar sticks to the top of the editor, null while none does */
export const STUCK_SECTION_KEY: InjectionKey<Readonly<Ref<number | null>>> =
	Symbol('forms:stuck-section')

/**
 * The prefix of the element ids of a question or section: `q` or `s` with its number
 *
 * @param type the question type
 * @param index the number of the question or section
 */
export function getIdPrefix(type: string | null, index: number | undefined): string {
	return (type === QUESTION_TYPE_SECTION ? 's' : 'q') + index
}

/**
 * The number of each question and section by id: questions count from 1 without the sections, sections count from 1 on their own
 *
 * @param questions the questions and sections in their order
 */
export function getNumbers(
	questions: Array<{ id: number; type: string }>,
): Map<number, number> {
	let questionNumber = 0
	let sectionNumber = 0
	return new Map(
		questions.map((question) => [
			question.id,
			question.type === QUESTION_TYPE_SECTION
				? ++sectionNumber
				: ++questionNumber,
		]),
	)
}

/**
 * Whether a question or section has a title other than white space
 *
 * @param question the question or section
 * @param question.text its title
 */
export function hasTitle(question: { text: string }): boolean {
	return question.text.trim() !== ''
}

/**
 * Whether a question is a section that shows respondents nothing: no title and no description
 *
 * @param question the question or section
 * @param question.type its type
 * @param question.text its title
 * @param question.description its description
 */
export function isEmptySection(question: {
	type: string
	text: string
	description?: string
}): boolean {
	return (
		question.type === QUESTION_TYPE_SECTION
		&& !hasTitle(question)
		&& !question.description?.trim()
	)
}

/**
 * The ids of the questions that follow a section with a title; a section without title ends the section before it, so its questions are headed like questions outside a section
 *
 * @param questions the questions and sections in their order
 */
export function getQuestionIdsInSections(
	questions: Array<{ id: number; type: string; text: string }>,
): Set<number> {
	let inSection = false
	return new Set(
		questions
			.filter((question) => {
				if (question.type === QUESTION_TYPE_SECTION) {
					inSection = hasTitle(question)
					return false
				}
				return inSection
			})
			.map((question) => question.id),
	)
}

/**
 * The section of each question by position: 0 before the first section, then 1, 2, … from each section on, the section itself included
 *
 * @param questions the questions and sections in their order
 */
export function getSectionIndexes(questions: Array<{ type: string }>): number[] {
	let section = 0
	return questions.map((question) =>
		question.type === QUESTION_TYPE_SECTION ? ++section : section,
	)
}

/**
 * Whether a question may jump to a target: a later question of its own section, or a later section; a section only to a later section
 *
 * @param questions the questions and sections in their order
 * @param sections the section of each question by position, see `getSectionIndexes()`
 * @param position the position of the question
 * @param targetPosition the position of the target
 */
export function isAllowedTarget(
	questions: Array<{ type: string }>,
	sections: number[],
	position: number,
	targetPosition: number,
): boolean {
	return (
		targetPosition > position
		&& (questions[targetPosition].type === QUESTION_TYPE_SECTION
			|| (questions[position].type !== QUESTION_TYPE_SECTION
				&& sections[targetPosition] === sections[position]))
	)
}

/**
 * The questions with the sections in a new order, each section followed by its questions; questions before the first section stay first, sections missing from the order keep their place after the others
 *
 * @param questions the questions and sections in their order
 * @param sectionIds the ids of the sections in their new order
 */
export function reorderSections<T extends { id: number; type: string }>(
	questions: T[],
	sectionIds: number[],
): T[] {
	const first = questions.findIndex(
		(question) => question.type === QUESTION_TYPE_SECTION,
	)
	if (first === -1) {
		return questions
	}
	const blocks: T[][] = []
	for (const question of questions.slice(first)) {
		if (question.type === QUESTION_TYPE_SECTION) {
			blocks.push([])
		}
		blocks[blocks.length - 1].push(question)
	}
	const rank = (block: T[]): number => {
		const position = sectionIds.indexOf(block[0].id)
		return position === -1 ? sectionIds.length : position
	}
	return [
		...questions.slice(0, first),
		...blocks.sort((a, b) => rank(a) - rank(b)).flat(),
	]
}

/**
 * The pages of the questions on a path: a page starts at each section, questions before the first section form the first page
 *
 * @param questions the questions and sections on the path, in their order
 */
export function getPages<T extends { type: string }>(questions: T[]): T[][] {
	const pages: T[][] = []
	for (const question of questions) {
		if (question.type === QUESTION_TYPE_SECTION || pages.length === 0) {
			pages.push([question])
		} else {
			pages[pages.length - 1].push(question)
		}
	}
	return pages
}

/**
 * The number of questions before the first section, 0 for a form without sections
 *
 * @param questions the questions and sections in their order
 */
export function countQuestionsOutsideSections(
	questions: Array<{ type: string }>,
): number {
	return Math.max(
		0,
		questions.findIndex((question) => question.type === QUESTION_TYPE_SECTION),
	)
}

/**
 * The questions after deleting a section: when it was the first section, the next section moves up to its place, so its questions stay in a section
 *
 * @param questions the remaining questions and sections in their order
 * @param position the position of the deleted section
 */
export function withNextSectionMovedUp<T extends { type: string }>(
	questions: T[],
	position: number,
): T[] {
	const first = questions.findIndex(
		(question) => question.type === QUESTION_TYPE_SECTION,
	)
	if (first <= position) {
		return questions
	}
	return [
		...questions.slice(0, position),
		questions[first],
		...questions.slice(position, first),
		...questions.slice(first + 1),
	]
}
