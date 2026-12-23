/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FormsQuestion } from '../../src/types/Entities.d.ts'

import { expect, test } from '@playwright/test'
import {
	canDecideByAnswer,
	formatList,
	getJumpIssues,
	getNewlyBrokenQuestions,
	withoutDisallowedJumps,
	withoutRemovedJumps,
} from '../../src/utils/Jumps.ts'

/**
 * The correlation ID of the question with the id
 *
 * @param id the id of the question
 */
function q(id: number): string {
	return `00000000-0000-7000-8000-${String(id).padStart(12, '0')}`
}

/**
 * The correlation ID of the option with the id
 *
 * @param id the id of the option
 */
function o(id: number): string {
	return `00000000-0000-7000-8001-${String(id).padStart(12, '0')}`
}

/**
 * A radio question with the options "Yes" (id 11) and "No" (id 12)
 *
 * @param id the id of the question
 * @param extraSettings the extra settings
 * @param isRequired whether the question is required
 */
function radio(
	id: number,
	extraSettings: FormsQuestion['extraSettings'],
	isRequired = false,
): FormsQuestion {
	return {
		id,
		correlationId: q(id),
		text: `Question ${id}`,
		type: 'multiple_unique',
		isRequired,
		options: [
			{ id: 11, correlationId: o(11), questionId: id, text: 'Yes', order: 1 },
			{ id: 12, correlationId: o(12), questionId: id, text: 'No', order: 2 },
		],
		extraSettings,
	} as FormsQuestion
}

/**
 * A short text question
 *
 * @param id the id of the question
 * @param extraSettings the extra settings
 * @param isRequired whether the question is required
 */
function short(
	id: number,
	extraSettings: FormsQuestion['extraSettings'] = {},
	isRequired = false,
): FormsQuestion {
	return {
		id,
		correlationId: q(id),
		text: `Question ${id}`,
		type: 'short',
		isRequired,
		extraSettings,
	}
}

/**
 * The issues as plain values
 *
 * @param questions the questions of the form
 */
function issues(questions: FormsQuestion[]) {
	const { broken, unreachable, skippable } = getJumpIssues(questions)
	return {
		broken: [...broken],
		unreachable: [...unreachable],
		skippable: [...skippable],
	}
}

test('jump lists: a language variant such as sr@latin lists as its base language', () => {
	expect(formatList(['1', '2', '3'], 'sr@latin')).toBe('1, 2 i 3')
	expect(formatList(['1', '2'], 'de-DE')).toBe('1 und 2')
})

test('jump issues: a jump over a question lets respondents skip it', () => {
	expect(
		issues([
			radio(1, { goTo: [{ option: o(12), target: q(3) }] }),
			short(2),
			short(3),
		]),
	).toEqual({ broken: [], unreachable: [], skippable: [2] })
})

test('jump issues: an optional hidden question without an answer leads to the following question', () => {
	expect(
		issues([
			radio(1, {
				hidden: true,
				goTo: [
					{ option: o(11), target: q(3) },
					{ option: o(12), target: q(3) },
				],
			}),
			short(2),
			short(3),
		]),
	).toEqual({ broken: [], unreachable: [], skippable: [2] })
})

test('jump issues: "End of the form" lets respondents skip all later questions', () => {
	expect(
		issues([
			radio(1, { goTo: [{ option: o(12), target: 'submit' }] }),
			short(2),
			short(3),
		]),
	).toEqual({ broken: [], unreachable: [], skippable: [2, 3] })
})

test('jump issues: a required question whose answers all jump past a question makes it unreachable', () => {
	expect(
		issues([
			radio(
				1,
				{
					goTo: [
						{ option: o(11), target: q(3) },
						{ option: o(12), target: 'submit' },
					],
				},
				true,
			),
			short(2),
			short(3),
		]),
	).toEqual({ broken: [], unreachable: [2], skippable: [3] })
})

test('jump issues: an optional question whose answers all jump past a question makes it unreachable as well', () => {
	expect(
		issues([
			radio(1, {
				goTo: [
					{ option: o(11), target: q(3) },
					{ option: o(12), target: q(3) },
				],
			}),
			short(2),
			short(3),
		]),
	).toEqual({ broken: [], unreachable: [2], skippable: [] })
})

test('jump issues: an optional question whose answers all jump leaves its section when left empty', () => {
	const section = (id: number): FormsQuestion => ({
		...short(id),
		type: 'section',
	})
	const jumps = {
		goTo: [
			{ option: o(11), target: 'submit' },
			{ option: o(12), target: 'submit' },
		],
	}
	expect(
		issues([section(1), radio(2, jumps), short(3), section(4), short(5)]),
	).toEqual({ broken: [], unreachable: [3], skippable: [4, 5] })
	expect(
		issues([section(1), radio(2, jumps, true), short(3), section(4), short(5)]),
	).toEqual({ broken: [], unreachable: [3, 4, 5], skippable: [] })
})

test('jump issues: "End of the form" after a question makes the later questions unreachable', () => {
	expect(issues([short(1, { next: 'submit' }), short(2), short(3)])).toEqual({
		broken: [],
		unreachable: [2, 3],
		skippable: [],
	})
})

test('jump issues: a jump to an earlier or deleted question is broken', () => {
	expect(
		issues([
			short(1),
			radio(2, { goTo: [{ option: o(12), target: q(1) }] }),
			short(3, { next: q(99) }),
			short(4),
		]),
	).toEqual({ broken: [2, 3], unreachable: [], skippable: [] })
})

test('jump issues: a jump that breaks is new even when its question has a broken jump already', () => {
	const pet = radio(1, {
		goTo: [
			{ option: o(11), target: q(99) },
			{ option: o(12), target: q(3) },
		],
	})
	const before = getJumpIssues([pet, short(2), short(3)])
	const after = getJumpIssues([short(3), pet, short(2)])

	expect(getNewlyBrokenQuestions(before, after)).toEqual([1])
	expect(getNewlyBrokenQuestions(before, before)).toEqual([])
})

test('jump issues: a malformed jump is ignored', () => {
	expect(
		issues([
			radio(1, {
				goTo: [null, { option: o(12), target: [3] }],
			} as unknown as FormsQuestion['extraSettings']),
			short(2),
			short(3),
		]),
	).toEqual({ broken: [], unreachable: [], skippable: [] })
})

test('jump issues: a jump of a deleted option is ignored', () => {
	expect(
		issues([
			radio(1, { goTo: [{ option: o(99), target: q(3) }] }),
			short(2),
			short(3),
		]),
	).toEqual({ broken: [], unreachable: [], skippable: [] })
})

test('jump issues: with "Other" allowed, the answer "Other" needs a jump as well to make a question unreachable', () => {
	const goTo = [
		{ option: o(11), target: q(3) },
		{ option: o(12), target: q(3) },
	]
	expect(
		issues([
			radio(1, { goTo, allowOtherAnswer: true }, true),
			short(2),
			short(3),
		]).unreachable,
	).toEqual([])
	expect(
		issues([
			radio(
				1,
				{
					goTo: [...goTo, { other: true, target: q(3) }],
					allowOtherAnswer: true,
				},
				true,
			),
			short(2),
			short(3),
		]).unreachable,
	).toEqual([2])
})

test('jump issues: a dropdown has no answer "Other", also while "Other" is allowed', () => {
	const dropdown = {
		...radio(
			1,
			{
				goTo: [
					{ option: o(11), target: q(3) },
					{ option: o(12), target: q(3) },
				],
				allowOtherAnswer: true,
			},
			true,
		),
		type: 'dropdown',
	}
	expect(issues([dropdown, short(2), short(3)]).unreachable).toEqual([2])
})

test('jump issues: the jumps of a question the submit view does not show lead nowhere', () => {
	const other = radio(
		1,
		{ goTo: [{ other: true, target: q(3) }], allowOtherAnswer: true },
		true,
	)
	expect(issues([{ ...other, options: [] }, short(2), short(3)])).toEqual({
		broken: [],
		unreachable: [],
		skippable: [],
	})
	const untitled = radio(1, { goTo: [{ option: o(12), target: q(3) }] }, true)
	expect(issues([{ ...untitled, text: ' ' }, short(2), short(3)])).toEqual({
		broken: [],
		unreachable: [],
		skippable: [],
	})
})

test('jumps: only a question the submit view shows with answers to choose from can decide the path', () => {
	expect(canDecideByAnswer(radio(1, {}))).toBe(true)
	expect(canDecideByAnswer({ ...radio(1, {}), text: ' ' })).toBe(false)
	expect(
		canDecideByAnswer({ ...radio(1, { allowOtherAnswer: true }), options: [] }),
	).toBe(false)
})

test('jumps: a new order loses only the jumps to the question itself or to an earlier question', () => {
	const unchanged = short(3, { next: 'submit' })
	const reordered = withoutDisallowedJumps([
		short(2),
		radio(1, {
			goTo: [
				{ option: o(11), target: q(2) },
				{ option: o(12), target: q(3) },
			],
		}),
		short(4, { next: q(1) }),
		unchanged,
		short(5, { next: q(99) }),
	])
	expect(reordered.map((question) => question.extraSettings)).toEqual([
		{},
		{ goTo: [{ option: o(12), target: q(3) }] },
		{},
		{ next: 'submit' },
		{ next: q(99) },
	])
	expect(reordered[3]).toBe(unchanged)
})

test('jumps: in a form with sections, a jump into the middle of another section is removed', () => {
	const section = (id: number): FormsQuestion => ({
		...short(id),
		type: 'section',
	})
	const allowed = withoutDisallowedJumps([
		radio(1, {
			goTo: [
				{ option: o(11), target: q(2) },
				{ option: o(12), target: q(3) },
				{ option: o(13), target: q(4) },
				{ option: o(14), target: q(6) },
				{ option: o(15), target: q(5) },
				{ option: o(16), target: 'submit' },
			],
		}),
		short(2, { next: q(5) }),
		section(3),
		short(4, { next: q(6) }),
		section(5),
		short(6),
	])
	expect(allowed.map((question) => question.extraSettings)).toEqual([
		{
			goTo: [
				{ option: o(11), target: q(2) },
				{ option: o(12), target: q(3) },
				{ option: o(15), target: q(5) },
				{ option: o(16), target: 'submit' },
			],
		},
		{ next: q(5) },
		{},
		{},
		{},
		{},
	])
})

test('jumps: a section jumps only to a later section or the end of the form', () => {
	const section = (
		id: number,
		extraSettings: FormsQuestion['extraSettings'] = {},
	): FormsQuestion => ({ ...short(id, extraSettings), type: 'section' })
	const allowed = withoutDisallowedJumps([
		section(1, { next: q(2) }),
		short(2),
		section(3, { next: q(5) }),
		short(4),
		section(5, { next: 'submit' }),
		short(6),
	])
	expect(allowed.map((question) => question.extraSettings)).toEqual([
		{},
		{},
		{ next: q(5) },
		{},
		{ next: 'submit' },
		{},
	])
})

test('jumps: questions skipped by the next target of a section are unreachable', () => {
	const section = (
		id: number,
		extraSettings: FormsQuestion['extraSettings'] = {},
	): FormsQuestion => ({ ...short(id, extraSettings), type: 'section' })
	expect([
		...getJumpIssues([
			section(1, { next: q(5) }),
			short(2),
			section(3),
			short(4),
			section(5),
			short(6),
		]).unreachable,
	]).toEqual([3, 4])
})

test('jump issues: two questions of a section that jump out of it are both named', () => {
	const section = (id: number): FormsQuestion => ({
		...short(id),
		type: 'section',
	})
	expect([
		...getJumpIssues([
			section(1),
			radio(2, { goTo: [{ option: o(11), target: q(6) }] }),
			short(3, { next: 'submit' }),
			short(4, { next: q(5) }),
			short(5),
			section(6),
			short(7),
		]).leavingSection,
	]).toEqual([2, 3])
	expect([
		...getJumpIssues([
			section(1),
			radio(2, { goTo: [{ option: o(11), target: q(4) }] }),
			short(3),
			section(4),
			short(5),
		]).leavingSection,
	]).toEqual([])
})

test('jumps: only the jumps a reorder removed are removed from newer extra settings', () => {
	const before = {
		goTo: [
			{ option: o(11), target: q(2) },
			{ option: o(12), target: q(3) },
		],
		next: q(4),
	}
	const after = { goTo: [{ option: o(12), target: q(3) }] }
	expect(
		withoutRemovedJumps(
			{
				goTo: [
					{ option: o(11), target: q(2) },
					{ option: o(12), target: q(5) },
				],
				next: q(4),
				shuffleOptions: true,
			},
			before,
			after,
		),
	).toEqual({ goTo: [{ option: o(12), target: q(5) }], shuffleOptions: true })
	const newer = { goTo: [{ option: o(12), target: q(1) }], next: q(6) }
	expect(withoutRemovedJumps(newer, before, after)).toBe(newer)
})

test('jump issues: a jump of the answer "Other" breaks while "Other" is off', () => {
	const pet = radio(2, { goTo: [{ other: true, target: q(3) }] })
	expect(
		getNewlyBrokenQuestions(
			getJumpIssues([short(1), pet, short(3)]),
			getJumpIssues([short(3), short(1), pet]),
		),
	).toEqual([2])
})

test('jump issues: a required scale whose values all jump past a question makes it unreachable', () => {
	const scale = (goTo: Array<{ value: number; target: string }>) =>
		({
			id: 1,
			correlationId: q(1),
			text: 'Question 1',
			type: 'linearscale',
			isRequired: true,
			extraSettings: { optionsLowest: 1, optionsHighest: 2, goTo },
		}) as FormsQuestion
	expect(
		issues([scale([{ value: 1, target: q(3) }]), short(2), short(3)])
			.unreachable,
	).toEqual([])
	expect(
		issues([
			scale([
				{ value: 1, target: q(3) },
				{ value: 2, target: q(3) },
				{ value: 3, target: q(2) },
			]),
			short(2),
			short(3),
		]).unreachable,
	).toEqual([2])
})
