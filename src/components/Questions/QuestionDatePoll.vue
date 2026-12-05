<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<Question
		ref="rootElement"
		v-bind="questionProps"
		:titlePlaceholder="answerType.titlePlaceholder"
		:warningInvalid="answerType.warningInvalid"
		:contentValid="contentValid"
		:errorMessage="errorMessage"
		v-on="commonListeners">
		<template #actions>
			<NcActionCheckbox
				:modelValue="!!extraSettings.allowMaybe"
				@update:modelValue="onAllowMaybeChange">
				{{ t('forms', 'Allow "maybe"') }}
			</NcActionCheckbox>
			<NcActionCheckbox
				:modelValue="!!extraSettings.yesLimitPerPerson"
				@update:modelValue="
					(checked) => onYesLimit('yesLimitPerPerson', checked ? 1 : null)
				">
				{{ t('forms', 'Limit "yes" votes per person') }}
			</NcActionCheckbox>
			<NcActionInput
				v-if="extraSettings.yesLimitPerPerson"
				type="number"
				:label="t('forms', '&quot;Yes&quot; votes per person')"
				:labelOutside="false"
				:showTrailingButton="false"
				:modelValue="extraSettings.yesLimitPerPerson"
				@update:modelValue="
					(value) => onYesLimit('yesLimitPerPerson', value)
				" />
			<NcActionCheckbox
				:modelValue="!!extraSettings.yesLimitPerSlot"
				@update:modelValue="
					(checked) => onYesLimit('yesLimitPerSlot', checked ? 1 : null)
				">
				{{ t('forms', 'Limit "yes" votes per slot') }}
			</NcActionCheckbox>
			<NcActionInput
				v-if="extraSettings.yesLimitPerSlot"
				type="number"
				:label="t('forms', '&quot;Yes&quot; votes per slot')"
				:labelOutside="false"
				:showTrailingButton="false"
				:modelValue="extraSettings.yesLimitPerSlot"
				@update:modelValue="
					(value) => onYesLimit('yesLimitPerSlot', value)
				" />
		</template>

		<div
			v-if="readOnly"
			class="question__content"
			role="group"
			:aria-labelledby="titleId">
			<div
				v-for="slot in savedSlots"
				:key="slot.id"
				class="datepoll-slot"
				role="radiogroup"
				:aria-label="formatDatePollSlot(slot.text)">
				<span class="datepoll-slot__text">{{
					formatDatePollSlot(slot.text)
				}}</span>
				<div class="datepoll-slot__votes">
					<NcCheckboxRadioSwitch
						v-for="vote in allowedVotes"
						:key="vote"
						type="radio"
						:aria-invalid="hasError ? 'true' : undefined"
						:aria-errormessage="hasError ? errorId : undefined"
						:name="`datepoll-${id}-${slot.id}`"
						:value="vote"
						:modelValue="votes[String(slot.id)]"
						@update:modelValue="onVote(slot.id, vote)">
						{{ datePollVoteLabel(vote) }}
					</NcCheckboxRadioSwitch>
				</div>
			</div>
		</div>

		<ul v-else class="question__content">
			<AnswerInputDatePoll
				v-for="(answer, index) in choices"
				:key="answer.local ? 'option-local' : answer.id"
				ref="input"
				:answer="answer"
				:formId="formId"
				:index="index"
				:maxIndex="options.length - 1"
				optionType="choice"
				@createAnswer="onCreateAnswer"
				@update:answer="updateAnswer"
				@delete="deleteOption"
				@focusNext="focusNextInput"
				@tabbedOut="checkValidOption" />
		</ul>

		<template #insert>
			<slot name="insert" />
		</template>
	</Question>
</template>

<script lang="ts">
import type { DatePollVote, FormsOption } from '../../types/Entities.d.ts'

import { n, t } from '@nextcloud/l10n'
import { computed, defineComponent, nextTick, ref, watch } from 'vue'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import AnswerInputDatePoll from './AnswerInputDatePoll.vue'
import Question from './Question.vue'
import {
	QUESTION_EMITS,
	QUESTION_PROPS,
	useQuestion,
} from '../../composables/useQuestion.ts'
import {
	QUESTION_MULTIPLE_EMITS,
	useQuestionMultiple,
} from '../../composables/useQuestionMultiple.ts'
import { DATEPOLL_VOTES, OptionType } from '../../models/Constants.ts'
import {
	datePollVoteLabel,
	formatDatePollError,
	formatDatePollSlot,
} from '../../utils/DatePoll.ts'

type DatePollExtraSettings = {
	allowMaybe?: boolean
	yesLimitPerPerson?: number | null
	yesLimitPerSlot?: number | null
}

export default defineComponent({
	name: 'QuestionDatePoll',

	components: {
		AnswerInputDatePoll,
		NcActionCheckbox,
		NcActionInput,
		NcCheckboxRadioSwitch,
		Question,
	},

	props: QUESTION_PROPS,
	emits: [...QUESTION_EMITS, ...QUESTION_MULTIPLE_EMITS],

	setup(props, { emit }) {
		const rootElement = ref<{ $el?: HTMLElement } | null>(null)
		const question = useQuestion(props, { emit, rootElement })
		const input = ref<
			Array<{
				focus?: () => void
				$props?: { optionType?: string; index?: number }
			} | null>
		>([])
		const questionMultiple = useQuestionMultiple(props, { emit, input })
		const extraSettings = computed<DatePollExtraSettings>(() => {
			return (props.extraSettings as DatePollExtraSettings | undefined) ?? {}
		})

		const choices = computed<FormsOption[]>(() => {
			const options = props.options ?? []
			if (props.readOnly) {
				return options
					.filter((option) => option.optionType === OptionType.Choice)
					.slice()
					.sort(
						(left, right) =>
							Number(left.text) - Number(right.text)
							|| left.id - right.id,
					)
			}

			// Keep this editing session in place. Time order is shown after a reload.
			return questionMultiple.sortOptionsOfType(options, OptionType.Choice)
		})

		const savedSlots = computed(() => {
			return choices.value.filter((slot) => !slot.local)
		})

		const allowedVotes = computed<DatePollVote[]>(() => {
			return DATEPOLL_VOTES.filter(
				(vote) => vote !== 'maybe' || !!extraSettings.value.allowMaybe,
			)
		})

		const storedVotes = computed<Record<string, DatePollVote>>(() => {
			const value = props.values
			if (!value || Array.isArray(value)) {
				return {}
			}
			return value as Record<string, DatePollVote>
		})

		/**
		 * No is shown selected until the person chooses. It is not stored until they change a vote.
		 */
		const votes = computed<Record<string, DatePollVote>>(() => {
			const result: Record<string, DatePollVote> = {}
			for (const slot of savedSlots.value) {
				const stored = storedVotes.value[String(slot.id)]
				result[String(slot.id)] =
					stored && allowedVotes.value.includes(stored) ? stored : 'no'
			}
			return result
		})

		/**
		 * Votes the person has actually chosen. An untouched poll stays empty.
		 */
		const answeredVotes = computed<Record<string, DatePollVote>>(() => {
			const result: Record<string, DatePollVote> = {}
			for (const slot of savedSlots.value) {
				const stored = storedVotes.value[String(slot.id)]
				if (stored && allowedVotes.value.includes(stored)) {
					result[String(slot.id)] = stored
				}
			}
			return result
		})

		// Drop a stored vote for a removed slot or a disabled maybe. Do not fill No for an untouched poll.
		watch(
			answeredVotes,
			(validVotes) => {
				if (!props.readOnly || Object.keys(storedVotes.value).length === 0) {
					return
				}
				const stored = storedVotes.value
				const same =
					Object.keys(validVotes).length === Object.keys(stored).length
					&& Object.entries(validVotes).every(
						([slotId, vote]) => stored[slotId] === vote,
					)
				if (!same) {
					emit('update:values', validVotes)
				}
			},
			{ immediate: true },
		)

		const yesCount = (nextVotes: Record<string, DatePollVote>): number => {
			return Object.values(nextVotes).filter((vote) => vote === 'yes').length
		}

		/**
		 * Runs when the radio reports its value, so choosing the preselected No also records the votes.
		 *
		 * @param slotId The slot voted on
		 * @param vote The chosen vote
		 */
		const onVote = (slotId: number, vote: DatePollVote): void => {
			if (storedVotes.value[String(slotId)] === vote) {
				return
			}
			const nextVotes = {
				...votes.value,
				[String(slotId)]: vote,
			}
			const limit = extraSettings.value.yesLimitPerPerson
			if (
				vote === 'yes'
				&& typeof limit === 'number'
				&& yesCount(nextVotes) > limit
			) {
				question.errorMessage.value = n(
					'forms',
					'You can choose at most one "yes"',
					'You can choose at most %n "yes"',
					limit,
				)
				return
			}
			question.errorMessage.value = null
			emit('update:values', nextVotes)
		}

		/**
		 * Show a server error on this question if it names the question or one of its slots.
		 *
		 * @param message The message returned by the server
		 * @return Whether the error belongs to this question
		 */
		const applySubmissionError = (message: string): boolean => {
			const names = [props.text, ...savedSlots.value.map((slot) => slot.text)]
			const isOwnError = names.some(
				(name) => !!name && message.includes(`"${name}"`),
			)
			if (!isOwnError) {
				return false
			}
			question.errorMessage.value = formatDatePollError(message)
			question.focus()
			nextTick(() => {
				const radio =
					rootElement.value?.$el?.querySelector('input[type="radio"]')
				if (radio instanceof HTMLInputElement) {
					radio.focus()
				}
			})
			return true
		}

		const validate = async (): Promise<boolean> => {
			if (props.isRequired && Object.keys(answeredVotes.value).length === 0) {
				question.errorMessage.value = t(
					'forms',
					'You must answer this question',
				)
				return false
			}

			const limit = extraSettings.value.yesLimitPerPerson
			if (typeof limit === 'number' && yesCount(answeredVotes.value) > limit) {
				question.errorMessage.value = n(
					'forms',
					'You can choose at most one "yes"',
					'You can choose at most %n "yes"',
					limit,
				)
				return false
			}

			question.errorMessage.value = null
			return true
		}

		const onAllowMaybeChange = (allowMaybe: boolean): void => {
			question.onExtraSettingsChange({ allowMaybe })
		}

		/**
		 * Empty means unlimited. A set limit is at least 1.
		 *
		 * @param key The limit to change
		 * @param value The new limit, or null to remove it
		 */
		const onYesLimit = (
			key: 'yesLimitPerPerson' | 'yesLimitPerSlot',
			value: number | string | null,
		): void => {
			if (value === null) {
				question.onExtraSettingsChange({ [key]: null })
				return
			}
			const parsed = Number.parseInt(value.toString(), 10)
			if (parsed >= 1) {
				question.onExtraSettingsChange({ [key]: parsed })
			}
		}

		return {
			...question,
			...questionMultiple,
			rootElement,
			choices,
			extraSettings,
			input,
			onAllowMaybeChange,
			onYesLimit,
			OptionType,
			applySubmissionError,
			allowedVotes,
			datePollVoteLabel,
			formatDatePollSlot,
			onVote,
			savedSlots,
			t,
			validate,
			votes,
		}
	},
})
</script>

<style lang="scss" scoped>
.question__content {
	display: flex;
	flex-direction: column;
	width: 100%;
	gap: calc(2 * var(--default-grid-baseline));
}

.datepoll-slot {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: var(--default-grid-baseline) calc(2 * var(--default-grid-baseline));

	&__text {
		flex: 1 1 12em;
	}

	&__votes {
		display: flex;
		flex-wrap: wrap;
		gap: calc(2 * var(--default-grid-baseline));
	}
}
</style>
