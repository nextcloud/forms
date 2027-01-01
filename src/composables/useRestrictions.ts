/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { ComputedRef, Ref } from 'vue'
import type { RestrictionSettings } from '../utils/Restrictions.ts'

import { n, t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import {
	answerLength,
	getRestrictions,
	hasRestrictions,
	NO_RESTRICTIONS,
} from '../utils/Restrictions.ts'

/**
 * Length limits, number range and required texts of a text answer: the hint
 * and counter shown to respondents, the check of an answer and the editor
 * handlers of the limits
 *
 * @param extraSettings the extra settings of the question
 * @param value the current answer
 * @param answerLengthMax the longest answer that can be stored
 */
export function useRestrictions(
	extraSettings: ComputedRef<RestrictionSettings>,
	value: Ref<string>,
	answerLengthMax: number,
) {
	const restrictions = computed(() => getRestrictions(extraSettings.value))

	const restrictionHint = computed(
		() =>
			restrictions.value.map((restriction) => restriction.hint).join(' · ')
			|| null,
	)

	const hasLengthLimit = computed(
		() => !!(extraSettings.value.lengthMin || extraSettings.value.lengthMax),
	)

	const lengthCounter = computed(() => {
		const count = answerLength(value.value)
		const max = extraSettings.value.lengthMax
		return max
			? t('forms', '{count} / {max}', { count, max })
			: n('forms', '%n character', '%n characters', count)
	})

	/**
	 * The status for screen readers once the answer reaches the maximum length,
	 * empty before
	 */
	const lengthLimitStatus = computed(() => {
		const max = extraSettings.value.lengthMax
		return max && answerLength(value.value) >= max
			? n(
					'forms',
					'The answer has reached the maximum of %n character',
					'The answer has reached the maximum of %n characters',
					max,
				)
			: ''
	})

	/**
	 * The hint of the first restriction the answer breaks as error message, otherwise null
	 *
	 * @param answer the answer to check
	 */
	const restrictionError = (answer: string): string | null => {
		if (!answer) {
			return null
		}
		return (
			restrictions.value.find((restriction) => !restriction.isValid(answer))
				?.hint ?? null
		)
	}

	/**
	 * Whether the restrictions are switched on in the editor, initially when any is set
	 */
	const restrictionsSwitchedOn = ref(hasRestrictions(extraSettings.value))

	/**
	 * Whether the editor shows the restrictions: when switched on or any is set
	 */
	const showRestrictions = computed(
		() => restrictionsSwitchedOn.value || hasRestrictions(extraSettings.value),
	)

	/**
	 * Show or hide the restrictions in the editor, removing them all when hidden
	 *
	 * @param shown whether to show the restrictions
	 * @param onExtraSettingsChange saves changed extra settings of the question
	 */
	const toggleRestrictions = (
		shown: boolean,
		onExtraSettingsChange: (settings: Record<string, unknown>) => void,
	): void => {
		restrictionsSwitchedOn.value = shown
		if (!shown) {
			onExtraSettingsChange({ ...NO_RESTRICTIONS })
		}
	}

	/**
	 * Cut text just typed or pasted into an answer field beyond the maximum
	 * length, counted in characters like the counter and the server do; text
	 * that was already in the field is kept
	 *
	 * @param field the answer field, changed since `before`
	 * @param before the answer before the change, by default the current answer
	 */
	const fitLength = (
		field: HTMLInputElement | HTMLTextAreaElement,
		before: string = value.value,
	): void => {
		const length = answerLength(field.value)
		const overflow = Math.min(
			length - (extraSettings.value.lengthMax || answerLengthMax),
			length - answerLength(before),
		)
		if (overflow <= 0) {
			return
		}
		const caret = field.selectionEnd ?? field.value.length
		const typed = [...field.value.slice(0, caret)]
		const kept = typed.slice(0, Math.max(0, typed.length - overflow)).join('')
		field.value = kept + field.value.slice(caret)
		if (field.selectionStart !== null) {
			field.setSelectionRange(kept.length, kept.length)
		}
	}

	return {
		hasLengthLimit,
		lengthCounter,
		lengthLimitStatus,
		fitLength,
		restrictionError,
		restrictionHint,
		showRestrictions,
		toggleRestrictions,
	}
}
