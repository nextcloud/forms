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
import { DATEPOLL_VOTES } from '../models/Constants.ts'

/**
 * The timezone of the computer that is showing the slot, with its UTC offset at that moment.
 *
 * @param date The moment the offset is for
 */
export function datePollBrowserTimeZone(date: Date = new Date()): string {
	const timeZone = Intl.DateTimeFormat().resolvedOptions().timeZone ?? ''
	if (!timeZone) {
		return ''
	}
	const offset = new Intl.DateTimeFormat('en-US', {
		timeZone,
		timeZoneName: 'shortOffset',
	})
		.formatToParts(date)
		.find((part) => part.type === 'timeZoneName')
		?.value?.replace(/^GMT/, 'UTC')
	if (!offset || offset === timeZone) {
		return timeZone
	}
	return `${timeZone}, ${offset}`
}

/**
 * The timezone of this computer at the moment of a stored slot, or empty for an unreadable slot.
 *
 * @param text The stored slot, a Unix timestamp in seconds
 */
export function datePollSlotTimeZone(text: string): string {
	const timestamp = parseDatePollTimestamp(text)
	return timestamp === null
		? ''
		: datePollBrowserTimeZone(new Date(timestamp * 1000))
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
 * Show a stored slot in the date and time of this computer, in the Nextcloud language.
 * The timezone and its UTC offset are included unless the caller is showing many slots side by side.
 *
 * @param text The stored slot, a Unix timestamp in seconds
 * @param withTimeZone Whether to append the timezone name
 */
export function formatDatePollSlot(text: string, withTimeZone = true): string {
	const timestamp = parseDatePollTimestamp(text)
	if (timestamp === null) {
		return text
	}
	const formatted = new Intl.DateTimeFormat(getCanonicalLocale(), {
		dateStyle: 'medium',
		timeStyle: 'short',
	}).format(new Date(timestamp * 1000))
	if (!withTimeZone) {
		return formatted
	}
	const timeZone = datePollSlotTimeZone(text)
	return timeZone ? `${formatted} (${timeZone})` : formatted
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
