/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { ComputedRef, InjectionKey } from 'vue'
import type { FormsQuestion } from '../types/Entities.d.ts'

import { getLanguage, n, t } from '@nextcloud/l10n'
import { formatList, getJumps } from './Jumps.ts'
import { getPages, QUESTION_TYPE_SECTION } from './Sections.ts'

/** The question type of a content block */
const QUESTION_TYPE_CONTENT = 'content'

/** The numbers of the sections whose questions respondents get in a random order */
export const SHUFFLED_SECTIONS_KEY: InjectionKey<ComputedRef<Set<number>>> = Symbol(
	'forms:shuffled-sections',
)

/** A section of a form, or the questions before the first section, and whether its questions can be shuffled */
export interface ShufflePart {
	/** The id of the section, null for the questions before the first section and for a form without sections */
	sectionId: number | null
	/** The number of the section, counting from 1; null without section */
	sectionNumber: number | null
	/** Whether respondents get the questions of the part in a random order: nothing keeps them in their order and there are at least two */
	shuffled: boolean
	/** Whether the part has at least two questions and a jump, or a content block between questions, keeps them in their order */
	blocked: boolean
	/** Whether the part has at least two questions and a jump keeps them in their order */
	jumps: boolean
}

type ShuffleElement = Pick<FormsQuestion, 'id' | 'type' | 'extraSettings'>

/**
 * The items in a random order (Fisher-Yates)
 *
 * @param input the items
 * @param random a function returning a number from 0 up to but excluding 1
 */
export function shuffleArray<T>(
	input: T[],
	random: () => number = Math.random,
): T[] {
	const shuffled = [...input]
	for (let index = shuffled.length - 1; index > 0; index--) {
		const other = Math.floor(random() * (index + 1))
		;[shuffled[index], shuffled[other]] = [shuffled[other], shuffled[index]]
	}
	return shuffled
}

/**
 * A function returning the same sequence of numbers from 0 up to but excluding 1 for the same seed (mulberry32)
 *
 * @param seed an integer
 */
export function seededRandom(seed: number): () => number {
	let state = seed >>> 0
	return () => {
		state = (state + 0x6d2b79f5) >>> 0
		let value = Math.imul(state ^ (state >>> 15), state | 1)
		value ^= value + Math.imul(value ^ (value >>> 7), value | 61)
		return ((value ^ (value >>> 14)) >>> 0) / 4294967296
	}
}

/**
 * Whether an element has a jump: `goTo` per answer or `next`
 *
 * @param element the question or content block
 */
function hasJump(element: ShuffleElement): boolean {
	const next = element.extraSettings?.next
	return (
		getJumps(element.extraSettings).length > 0
		|| typeof next === 'number'
		|| typeof next === 'string'
	)
}

/**
 * The range of the elements of a section that is shuffled, between the content blocks at its beginning and end; null if an element has a jump or a content block stands between two questions
 *
 * @param elements the questions and content blocks of the section, without the section itself
 */
function getShuffledRange(elements: ShuffleElement[]): [number, number] | null {
	if (elements.some(hasJump)) {
		return null
	}
	let start = 0
	while (
		start < elements.length
		&& elements[start].type === QUESTION_TYPE_CONTENT
	) {
		start++
	}
	let end = elements.length
	while (end > start && elements[end - 1].type === QUESTION_TYPE_CONTENT) {
		end--
	}
	return elements
		.slice(start, end)
		.some((element) => element.type === QUESTION_TYPE_CONTENT)
		? null
		: [start, end]
}

/**
 * The questions split at each section, the section first in its part
 *
 * @param questions the questions and sections in their order
 */
function splitAtSections<T extends ShuffleElement>(
	questions: T[],
): Array<{ section: T | null; elements: T[] }> {
	return getPages(questions).map((page) =>
		page[0].type === QUESTION_TYPE_SECTION
			? { section: page[0], elements: page.slice(1) }
			: { section: null, elements: page },
	)
}

/**
 * Each section of a form, and the questions before the first section, with whether its questions can be shuffled
 *
 * @param questions the questions and sections in their order
 */
export function getShuffleParts(questions: ShuffleElement[]): ShufflePart[] {
	let sectionNumber = 0
	return splitAtSections(questions).map(({ section, elements }) => {
		const range = getShuffledRange(elements)
		const multiple =
			elements.filter(({ type }) => type !== QUESTION_TYPE_CONTENT).length > 1
		return {
			sectionId: section?.id ?? null,
			sectionNumber: section ? ++sectionNumber : null,
			shuffled: multiple && range !== null,
			blocked: multiple && range === null,
			jumps: multiple && elements.some(hasJump),
		}
	})
}

/**
 * The warning that jumps keep the questions of a shuffled form in their order, or an empty string if no jump does
 *
 * @param parts the parts of the form, see getShuffleParts
 */
export function getShuffleJumpWarning(parts: ShufflePart[]): string {
	const blocked = parts.filter(({ jumps }) => jumps)
	if (blocked.length === 0) {
		return ''
	}
	if (parts.every(({ sectionNumber }) => sectionNumber === null)) {
		return t(
			'forms',
			'Shuffling is on, but the questions keep their order because the form has jumps. Remove the jumps to shuffle them.',
		)
	}
	const numbers = blocked.flatMap(({ sectionNumber }) =>
		sectionNumber === null ? [] : [String(sectionNumber)],
	)
	const sections = formatList(numbers, getLanguage())
	if (numbers.length === blocked.length) {
		return n(
			'forms',
			'Shuffling is on, but the questions in section {sections} keep their order because of its jumps. Remove the jumps to shuffle them.',
			'Shuffling is on, but the questions in sections {sections} keep their order because of their jumps. Remove the jumps to shuffle them.',
			numbers.length,
			{ sections },
		)
	}
	if (numbers.length === 0) {
		return t(
			'forms',
			'Shuffling is on, but the questions before the first section keep their order because of their jumps. Remove the jumps to shuffle them.',
		)
	}
	return n(
		'forms',
		'Shuffling is on, but the questions before the first section and in section {sections} keep their order because of their jumps. Remove the jumps to shuffle them.',
		'Shuffling is on, but the questions before the first section and in sections {sections} keep their order because of their jumps. Remove the jumps to shuffle them.',
		numbers.length,
		{ sections },
	)
}

/**
 * The questions in the order a respondent gets them: within each section that can be shuffled, the questions between the content blocks at its beginning and end in a random order; sections, content blocks and the other sections keep their place
 *
 * @param questions the questions and sections in their stored order
 * @param random a function returning a number from 0 up to but excluding 1
 */
export function shuffleQuestions<T extends ShuffleElement>(
	questions: T[],
	random: () => number,
): T[] {
	return splitAtSections(questions).flatMap(({ section, elements }) => {
		const range = getShuffledRange(elements)
		const head = section ? [section] : []
		if (range === null) {
			return [...head, ...elements]
		}
		const [start, end] = range
		return [
			...head,
			...elements.slice(0, start),
			...shuffleArray(elements.slice(start, end), random),
			...elements.slice(end),
		]
	})
}

/** Seeds by storage key for browsers that refuse storage */
const unstoredSeeds = new Map<string, number>()

/**
 * The browser storage for the seed: kept with the draft for logged-in respondents, only for the browser tab otherwise
 *
 * @param persistent whether the seed outlasts the browser tab
 */
function getSeedStorage(persistent: boolean): Storage {
	return persistent ? window.localStorage : window.sessionStorage
}

/**
 * The seed of a respondent's question order for a form, stored in the browser so the order stays the same across reloads; a new one is stored if there is none. Without browser storage the seed lasts until the page is left.
 *
 * @param key the storage key of the form's draft
 * @param persistent whether the seed outlasts the browser tab
 */
export function getShuffleSeed(key: string, persistent: boolean): number {
	const storageKey = `${key}_shuffle`
	try {
		const storage = getSeedStorage(persistent)
		const stored = Number.parseInt(storage.getItem(storageKey) ?? '', 10)
		if (Number.isInteger(stored)) {
			return stored
		}
		const seed = Math.floor(Math.random() * 4294967296)
		storage.setItem(storageKey, String(seed))
		return seed
	} catch {
		if (!unstoredSeeds.has(storageKey)) {
			unstoredSeeds.set(storageKey, Math.floor(Math.random() * 4294967296))
		}
		return unstoredSeeds.get(storageKey) as number
	}
}

/**
 * Forget the seed of a form, so the next respondent gets a new order
 *
 * @param key the storage key of the form's draft
 * @param persistent whether the seed outlasts the browser tab
 */
export function removeShuffleSeed(key: string, persistent: boolean): void {
	const storageKey = `${key}_shuffle`
	unstoredSeeds.delete(storageKey)
	try {
		getSeedStorage(persistent).removeItem(storageKey)
	} catch {
		return
	}
}
