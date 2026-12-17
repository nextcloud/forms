/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type {
	DatePollCount,
	DatePollVote,
	FormsOption,
	FormsSubmission,
} from '../types/Entities.d.ts'

import { getCanonicalLocale, t } from '@nextcloud/l10n'
import { ref } from 'vue'
import { DATEPOLL_VOTES } from '../models/Constants.ts'

/**
 * The timezone of this computer, e.g. "Europe/Berlin".
 */
export function datePollBrowserTimeZone(): string {
	return Intl.DateTimeFormat().resolvedOptions().timeZone ?? ''
}

/**
 * The timezone the date polls of a form are shown in, the same for all of them.
 * This computer's timezone until the person picks another one.
 */
export const datePollChosenTimeZone = ref(datePollBrowserTimeZone())

/**
 * The UTC offsets of a timezone at several moments, e.g. "UTC+1".
 * Throws a RangeError for a timezone the browser does not know.
 *
 * @param dates The moments the offsets are for
 * @param timeZone The timezone
 */
function datePollOffsets(dates: Date[], timeZone: string): string[] {
	const format = new Intl.DateTimeFormat('en-US', {
		timeZone,
		timeZoneName: 'shortOffset',
	})
	return dates.map((date) =>
		(
			format.formatToParts(date).find((part) => part.type === 'timeZoneName')
				?.value ?? ''
		).replace(/^GMT/, 'UTC'),
	)
}

/**
 * The UTC offset of a timezone at a moment, e.g. "UTC+1".
 * Throws a RangeError for a timezone the browser does not know.
 *
 * @param date The moment the offset is for
 * @param timeZone The timezone
 */
export function datePollOffset(date: Date, timeZone: string): string {
	return datePollOffsets([date], timeZone)[0] ?? ''
}

/**
 * The moments of the readable slots.
 *
 * @param texts The stored slots
 */
function datePollDates(texts: string[]): Date[] {
	return texts
		.map(parseDatePollTimestamp)
		.filter((timestamp): timestamp is number => timestamp !== null)
		.map((timestamp) => new Date(timestamp * 1000))
}

/**
 * Whether the slots cross a daylight saving change in a timezone, so they do not share one UTC offset.
 *
 * @param texts The stored slots
 * @param timeZone The timezone the slots are shown in
 */
export function datePollCrossesOffsetChange(
	texts: string[],
	timeZone: string,
): boolean {
	return new Set(datePollOffsets(datePollDates(texts), timeZone)).size > 1
}

/**
 * The timezone shown once for all slots, e.g. "Europe/Berlin (UTC+1)".
 * Without the offset when the slots cross a daylight saving change, as each slot then shows its own.
 *
 * @param texts The stored slots
 * @param timeZone The timezone the slots are shown in
 */
export function datePollTimeZoneLabel(texts: string[], timeZone: string): string {
	const dates = datePollDates(texts)
	const offsets = new Set(
		datePollOffsets(dates.length > 0 ? dates : [new Date()], timeZone),
	)
	if (offsets.size > 1) {
		return timeZone
	}
	const [offset] = offsets
	return !offset || offset === timeZone ? timeZone : `${timeZone} (${offset})`
}

/**
 * The UTC offset of a stored slot in a timezone, or empty for an unreadable slot.
 *
 * @param text The stored slot, a Unix timestamp in seconds
 * @param timeZone The timezone the slot is shown in
 */
export function datePollSlotOffset(text: string, timeZone: string): string {
	const [date] = datePollDates([text])
	return date ? datePollOffset(date, timeZone) : ''
}

/**
 * Read a stored slot. The value is a Unix timestamp in seconds.
 *
 * @param text The stored slot
 */
export function parseDatePollTimestamp(text: string): number | null {
	if (!/^(?:0|[1-9]\d{0,11})$/.test(text)) {
		return null
	}
	const timestamp = Number(text)
	if (!Number.isSafeInteger(timestamp)) {
		return null
	}
	const date = new Date(timestamp * 1000)
	if (Number.isNaN(date.getTime()) || date.getUTCFullYear() > 9999) {
		return null
	}
	return timestamp
}

/**
 * Whether a stored slot is a day of a poll of whole days, `YYYY-MM-DD`.
 *
 * @param text The stored slot
 */
export function isDatePollDay(text: string): boolean {
	const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(text)
	if (!match) {
		return false
	}
	const [year, month, day] = match.slice(1).map(Number) as [number, number, number]
	const date = new Date(Date.UTC(year, month - 1, day))
	return (
		year >= 1970
		&& date.getUTCFullYear() === year
		&& date.getUTCMonth() === month - 1
		&& date.getUTCDate() === day
	)
}

/**
 * Oldest slot first, the same time or day by option id.
 * Timestamps are compared as numbers, days as text.
 *
 * @param left The one slot
 * @param right The other slot
 */
export function compareDatePollSlots(left: FormsOption, right: FormsOption): number {
	const byTime =
		isDatePollDay(left.text) || isDatePollDay(right.text)
			? left.text.localeCompare(right.text)
			: Number(left.text) - Number(right.text)
	return byTime || left.id - right.id
}

/**
 * Whether this browser knows a timezone.
 *
 * @param timeZone The timezone, e.g. "Europe/Berlin"
 */
export function isDatePollTimeZone(timeZone: unknown): timeZone is string {
	if (typeof timeZone !== 'string' || timeZone === '') {
		return false
	}
	try {
		new Intl.DateTimeFormat('en-US', { timeZone })
		return true
	} catch {
		return false
	}
}

/**
 * The date and time on the clock of a timezone at a moment, as milliseconds of the same date and time in UTC.
 *
 * @param milliseconds The moment
 * @param timeZone The timezone
 */
function datePollWallClock(milliseconds: number, timeZone: string): number {
	const parts = Object.fromEntries(
		new Intl.DateTimeFormat('en-US', {
			timeZone,
			hourCycle: 'h23',
			year: 'numeric',
			month: 'numeric',
			day: 'numeric',
			hour: 'numeric',
			minute: 'numeric',
		})
			.formatToParts(new Date(milliseconds))
			.map((part) => [part.type, Number(part.value)]),
	)
	return Date.UTC(parts.year, parts.month - 1, parts.day, parts.hour, parts.minute)
}

/**
 * Turn a datetime-local value into the Unix timestamp stored for a slot.
 * The typed date and time are read on the clock of the timezone.
 * A time skipped by a daylight saving change is read with the offset before the change,
 * a time that happens twice is the first of the two, like the browser reads it in its own timezone.
 *
 * @param value The datetime-local value
 * @param timeZone The timezone the value is typed in, this computer's by default
 */
export function datePollInputToTimestamp(
	value: string,
	timeZone = datePollBrowserTimeZone(),
): string {
	const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(value)
	if (!match) {
		return ''
	}
	const [year, month, day, hour, minute] = match.slice(1).map(Number) as [
		number,
		number,
		number,
		number,
		number,
	]
	const wallClock = Date.UTC(year, month - 1, day, hour, minute)
	if (Number.isNaN(wallClock) || !isDatePollTimeZone(timeZone)) {
		return ''
	}
	const oneDay = 24 * 60 * 60 * 1000
	const offsetBefore =
		datePollWallClock(wallClock - oneDay, timeZone) - (wallClock - oneDay)
	const offsetAfter =
		datePollWallClock(wallClock + oneDay, timeZone) - (wallClock + oneDay)
	const matching = [wallClock - offsetBefore, wallClock - offsetAfter].filter(
		(moment) => datePollWallClock(moment, timeZone) === wallClock,
	)
	const moment =
		matching.length > 0 ? Math.min(...matching) : wallClock - offsetBefore
	return String(Math.floor(moment / 1000))
}

/**
 * Turn a stored timestamp into the datetime-local value on the clock of a timezone.
 *
 * @param text The stored slot
 * @param timeZone The timezone to show the slot in, this computer's by default
 */
export function datePollTimestampToInput(
	text: string,
	timeZone = datePollBrowserTimeZone(),
): string {
	const timestamp = parseDatePollTimestamp(text)
	if (timestamp === null || !isDatePollTimeZone(timeZone)) {
		return ''
	}
	return new Date(datePollWallClock(timestamp * 1000, timeZone))
		.toISOString()
		.slice(0, 16)
}

/**
 * Show a stored slot as a date and time in the Nextcloud language.
 * The timezone and its UTC offset are included unless the caller is showing many slots side by side.
 * A day is shown with its weekday and without a timezone.
 *
 * @param text The stored slot, a Unix timestamp in seconds
 * @param withTimeZone Whether to append the timezone name and offset
 * @param timeZone The timezone to show the slot in, this computer's by default
 */
export function formatDatePollSlot(
	text: string,
	withTimeZone = true,
	timeZone = datePollBrowserTimeZone(),
): string {
	if (isDatePollDay(text)) {
		return new Intl.DateTimeFormat(getCanonicalLocale(), {
			weekday: 'short',
			year: 'numeric',
			month: 'short',
			day: 'numeric',
			timeZone: 'UTC',
		}).format(new Date(`${text}T00:00:00Z`))
	}
	const timestamp = parseDatePollTimestamp(text)
	if (timestamp === null) {
		return text
	}
	const date = new Date(timestamp * 1000)
	const formatted = new Intl.DateTimeFormat(getCanonicalLocale(), {
		dateStyle: 'medium',
		timeStyle: 'short',
		timeZone: timeZone || undefined,
	}).format(date)
	if (!withTimeZone || !timeZone) {
		return formatted
	}
	const offset = datePollOffset(date, timeZone)
	return !offset || offset === timeZone
		? `${formatted} (${timeZone})`
		: `${formatted} (${timeZone}, ${offset})`
}

/**
 * Replace the stored slot in an "Option "…" already has" error with the date and time on this computer.
 * Other quoted numbers, such as a numeric question title, are left as they are.
 *
 * @param message The message returned by the server
 */
export function formatDatePollError(message: string): string {
	return message.replace(
		/\bOption "([0-9]+|\d{4}-\d{2}-\d{2})"/g,
		(quoted, slot: string) => {
			const formatted = formatDatePollSlot(slot)
			return formatted === slot ? quoted : `Option "${formatted}"`
		},
	)
}

/**
 * @param vote The stored vote
 */
export function isDatePollVote(vote: unknown): vote is DatePollVote {
	return (DATEPOLL_VOTES as readonly unknown[]).includes(vote)
}

/**
 * The translated word for a vote.
 *
 * @param vote The vote
 */
export function datePollVoteLabel(vote: DatePollVote): string {
	switch (vote) {
		case 'yes':
			return t('forms', 'Yes')
		case 'no':
			return t('forms', 'No')
		case 'maybe':
			return t('forms', 'Maybe')
	}
}

/**
 * Read the stored slot id => vote map of one answer, skipping anything that is not a vote.
 *
 * @param text The stored answer text
 */
export function parseDatePollVotes(
	text: string | undefined,
): Record<string, DatePollVote> {
	let parsed: unknown
	try {
		parsed = JSON.parse(text ?? '')
	} catch {
		return {}
	}
	if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
		return {}
	}
	return Object.fromEntries(
		Object.entries(parsed).filter(([, vote]) => isDatePollVote(vote)),
	) as Record<string, DatePollVote>
}

/**
 * Count yes, no, and maybe for each slot of a question.
 *
 * @param questionId The date poll question
 * @param slots The slots of the question
 * @param submissions All submissions of the form
 */
export function countDatePollVotes(
	questionId: number,
	slots: FormsOption[],
	submissions: FormsSubmission[],
): DatePollCount[] {
	const counts = new Map<string, DatePollCount>(
		slots.map((slot) => [
			String(slot.id),
			{ optionId: slot.id, text: slot.text, yes: 0, no: 0, maybe: 0 },
		]),
	)

	for (const submission of submissions) {
		const answer = submission.answers.find(
			(answer) => answer.questionId === questionId,
		)
		for (const [slotId, vote] of Object.entries(
			parseDatePollVotes(answer?.text),
		)) {
			const count = counts.get(slotId)
			if (count) {
				count[vote]++
			}
		}
	}

	return [...counts.values()]
}
