/**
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
 * Turn a datetime-local value into the Unix timestamp stored for a slot.
 * The typed hour is the hour on this computer.
 *
 * @param value The datetime-local value
 */
export function datePollInputToTimestamp(value: string): string {
	const match = /^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/.exec(value)
	if (!match) {
		return ''
	}
	const date = new Date(`${match[1]}T${match[2]}`)
	if (Number.isNaN(date.getTime())) {
		return ''
	}
	return String(Math.floor(date.getTime() / 1000))
}

/**
 * Turn a stored timestamp into the datetime-local value for this computer.
 *
 * @param text The stored slot
 */
export function datePollTimestampToInput(text: string): string {
	const timestamp = parseDatePollTimestamp(text)
	if (timestamp === null) {
		return ''
	}
	const date = new Date(timestamp * 1000)
	const pad = (part: number): string => String(part).padStart(2, '0')
	return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}

/**
 * Show a stored slot as a date and time in the Nextcloud language.
 * The timezone and its UTC offset are included unless the caller is showing many slots side by side.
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
 * Replace the slot timestamp in a "Slot "…" already has" error with the date and time on this computer.
 * Other quoted numbers, such as a numeric question title, are left as they are.
 *
 * @param message The message returned by the server
 */
export function formatDatePollError(message: string): string {
	return message.replace(/\bSlot "([0-9]+)"/g, (quoted, timestamp: string) => {
		const formatted = formatDatePollSlot(timestamp)
		return formatted === timestamp ? quoted : `Slot "${formatted}"`
	})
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
