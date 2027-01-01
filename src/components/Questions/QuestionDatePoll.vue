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
				:modelValue="allDay"
				:disabled="savedSlots.length > 0"
				@update:modelValue="onAllDayChange">
				{{ allDayLabel }}
			</NcActionCheckbox>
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
				:label="yesLimitPerPersonLabel"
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
				{{ t('forms', 'Limit "yes" votes per option') }}
			</NcActionCheckbox>
			<NcActionInput
				v-if="extraSettings.yesLimitPerSlot"
				type="number"
				:label="yesLimitPerSlotLabel"
				:labelOutside="false"
				:showTrailingButton="false"
				:modelValue="extraSettings.yesLimitPerSlot"
				@update:modelValue="
					(value) => onYesLimit('yesLimitPerSlot', value)
				" />
		</template>

		<div
			v-if="!allDay"
			ref="timeZoneElement"
			class="datepoll-timezone"
			@keydown.esc.capture="closeTimeZonePicker">
			<NcIconSvgWrapper :svg="IconTimeZone" :size="20" inline />
			<NcButton
				v-if="!timeZonePickerOpen"
				variant="tertiary"
				alignment="center-reverse"
				:aria-label="
					readOnly
						? t('forms', 'Timezone: {timeZone}. Change the timezone', {
								timeZone: timeZoneLabel,
							})
						: t(
								'forms',
								'Timezone of the poll: {timeZone}. Change the timezone of the poll',
								{ timeZone: timeZoneLabel },
							)
				"
				@click="openTimeZonePicker">
				<template #icon>
					<NcIconSvgWrapper :svg="IconArrowDown" :size="20" />
				</template>
				{{ timeZoneLabel }}
			</NcButton>
			<NcSelect
				v-else
				class="datepoll-timezone__select"
				:modelValue="shownTimeZoneOption"
				:options="timeZoneOptions"
				:ariaLabelCombobox="
					t('forms', 'Timezone, currently {timeZone}', {
						timeZone: timeZoneLabel,
					})
				"
				:clearable="false"
				label="label"
				@update:modelValue="onTimeZone"
				@focusout="onTimeZoneFocusOut" />
		</div>

		<div
			v-if="readOnly"
			class="question__content"
			role="group"
			:aria-labelledby="titleId"
			:aria-describedby="describedBy">
			<div
				v-for="slot in savedSlots"
				:key="slot.id"
				class="datepoll-slot"
				role="radiogroup"
				:aria-labelledby="`datepoll-${id}-${slot.id}-text`">
				<span
					:id="`datepoll-${id}-${slot.id}-text`"
					class="datepoll-slot__text">
					{{ formatDatePollSlot(slot.text, false, shownTimeZone) }}
					<span v-if="showSlotOffset" class="datepoll-slot__timezone"
						>({{ datePollSlotOffset(slot.text, shownTimeZone) }})</span
					>
				</span>
				<div class="datepoll-slot__votes">
					<NcCheckboxRadioSwitch
						v-for="vote in allowedVotes"
						:key="vote"
						type="radio"
						:aria-describedby="hasError ? errorId : undefined"
						:aria-invalid="hasError ? 'true' : undefined"
						:aria-errormessage="hasError ? errorId : undefined"
						:name="`datepoll-${id}-${slot.id}`"
						:value="vote"
						:modelValue="answeredVotes[String(slot.id)]"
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
				:allDay="allDay"
				:showOffset="showSlotOffset"
				:timeZone="shownTimeZone"
				@createAnswer="onCreateSlot"
				@update:answer="onUpdateSlot"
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
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import AnswerInputDatePoll from './AnswerInputDatePoll.vue'
import Question from './Question.vue'
import IconArrowDown from '../../../img/symbols/keyboard_arrow_down.svg?raw'
import IconTimeZone from '../../../img/symbols/public.svg?raw'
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
	compareDatePollSlots,
	datePollBrowserTimeZone,
	datePollChosenTimeZone,
	datePollCrossesOffsetChange,
	datePollSlotOffset,
	datePollTimeZoneLabel,
	datePollVoteLabel,
	formatDatePollError,
	formatDatePollSlot,
	isDatePollTimeZone,
} from '../../utils/DatePoll.ts'

type DatePollExtraSettings = {
	allowMaybe?: boolean
	yesLimitPerPerson?: number | null
	yesLimitPerSlot?: number | null
	timeZone?: string
	allDay?: boolean
}

export default defineComponent({
	name: 'QuestionDatePoll',

	components: {
		AnswerInputDatePoll,
		NcActionCheckbox,
		NcActionInput,
		NcButton,
		NcCheckboxRadioSwitch,
		NcIconSvgWrapper,
		NcSelect,
		Question,
	},

	props: QUESTION_PROPS,
	emits: [...QUESTION_EMITS, ...QUESTION_MULTIPLE_EMITS],

	setup(props, { emit }) {
		const rootElement = ref<{ $el?: HTMLElement } | null>(null)
		const question = useQuestion(props, {
			emit,
			rootElement,
			describeRequired: true,
		})
		const input = ref<
			Array<{
				focus?: () => void
				$props?: { optionType?: string; index?: number }
			} | null>
		>([])
		const questionMultiple = useQuestionMultiple(props, { emit, input })
		// Defined here because quotes cannot be used inside a template attribute
		const yesLimitPerPersonLabel = t('forms', '"Yes" votes per person')
		const yesLimitPerSlotLabel = t('forms', '"Yes" votes per option')
		const extraSettings = computed<DatePollExtraSettings>(() => {
			return (props.extraSettings as DatePollExtraSettings | undefined) ?? {}
		})

		const choices = computed<FormsOption[]>(() => {
			const options = props.options ?? []
			if (props.readOnly) {
				return options
					.filter((option) => option.optionType === OptionType.Choice)
					.slice()
					.sort(compareDatePollSlots)
			}

			return questionMultiple.sortOptionsOfType(options, OptionType.Choice)
		})

		const savedSlots = computed(() => {
			return choices.value.filter((slot) => !slot.local)
		})

		const allDay = computed(() => extraSettings.value.allDay === true)
		const allDayLabel = computed(() =>
			savedSlots.value.length > 0
				? t(
						'forms',
						'Whole days without time (remove all options to change)',
					)
				: t('forms', 'Whole days without time'),
		)

		/**
		 * Switch between slots with a time and whole days, saved at once as the server checks new slots against it.
		 *
		 * @param checked Whether the slots are whole days
		 */
		const onAllDayChange = (checked: boolean): void => {
			question.onExtraSettingsChange({ allDay: checked })
			question.saveExtraSettings.flush()
		}

		const browserTimeZone = datePollBrowserTimeZone()
		const chosenTimeZone = datePollChosenTimeZone
		const timeZonePickerOpen = ref(false)
		const timeZoneElement = ref<HTMLElement | null>(null)

		/**
		 * The timezone the slots are planned in. This computer's timezone until the poll has one.
		 */
		const pollTimeZone = computed(() => {
			const timeZone = extraSettings.value.timeZone
			return isDatePollTimeZone(timeZone) ? timeZone : browserTimeZone
		})

		/**
		 * The editor shows the slots in the timezone of the poll, as they are typed in it.
		 * The form shows them in the timezone the person picked.
		 */
		const shownTimeZone = computed(() =>
			props.readOnly ? chosenTimeZone.value : pollTimeZone.value,
		)

		/**
		 * Store the timezone of the poll with its first saved slot, so the slots keep the hours they were typed with.
		 */
		const keepPollTimeZone = (): void => {
			if (!allDay.value && !isDatePollTimeZone(extraSettings.value.timeZone)) {
				question.onExtraSettingsChange({ timeZone: pollTimeZone.value })
			}
		}

		const onCreateSlot = (index: number, answer: FormsOption): void => {
			keepPollTimeZone()
			questionMultiple.onCreateAnswer(index, answer)
		}

		const onUpdateSlot = (index: number, answer: FormsOption): void => {
			keepPollTimeZone()
			questionMultiple.updateAnswer(index, answer)
		}

		const slotTexts = computed(() => savedSlots.value.map((slot) => slot.text))
		const showSlotOffset = computed(
			() =>
				!allDay.value
				&& datePollCrossesOffsetChange(slotTexts.value, shownTimeZone.value),
		)
		const timeZoneLabel = computed(() =>
			datePollTimeZoneLabel(slotTexts.value, shownTimeZone.value),
		)

		/**
		 * Every timezone of this browser, labelled the way the timezone above the slots is shown.
		 */
		const timeZoneOptions = computed(() => {
			if (!timeZonePickerOpen.value) {
				return []
			}
			const zones = Intl.supportedValuesOf('timeZone')
			return (
				zones.includes(shownTimeZone.value)
					? zones
					: [shownTimeZone.value, ...zones]
			).map((id) => ({
				id,
				label: datePollTimeZoneLabel(slotTexts.value, id),
			}))
		})
		const shownTimeZoneOption = computed(
			() =>
				timeZoneOptions.value.find(
					(option) => option.id === shownTimeZone.value,
				) ?? null,
		)

		const openTimeZonePicker = async (): Promise<void> => {
			timeZonePickerOpen.value = true
			await nextTick()
			timeZoneElement.value?.querySelector('input')?.focus()
		}

		/**
		 * Close the picker and give the focus back to the timezone button.
		 * Escape in an open list of timezones only closes the list.
		 *
		 * @param event The Escape key press, if the picker is closed with it
		 */
		const closeTimeZonePicker = async (event?: KeyboardEvent): Promise<void> => {
			if (
				!timeZonePickerOpen.value
				|| (event?.target as HTMLElement | null)?.getAttribute(
					'aria-expanded',
				) === 'true'
			) {
				return
			}
			timeZonePickerOpen.value = false
			await nextTick()
			timeZoneElement.value?.querySelector('button')?.focus()
		}

		/**
		 * Close the picker when the focus leaves it without a choice.
		 *
		 * @param event The focus change
		 */
		const onTimeZoneFocusOut = (event: FocusEvent): void => {
			if (
				!timeZoneElement.value?.contains(event.relatedTarget as Node | null)
			) {
				timeZonePickerOpen.value = false
			}
		}

		/**
		 * In the form, show the slots in another timezone. Only the display changes.
		 * In the editor, change the timezone of the poll. The slots keep their moments and are shown in the new timezone.
		 *
		 * @param option The picked timezone
		 */
		const onTimeZone = (option: { id: string } | null): void => {
			if (option && props.readOnly) {
				chosenTimeZone.value = option.id
			} else if (option) {
				question.onExtraSettingsChange({ timeZone: option.id })
			}
			void closeTimeZonePicker()
		}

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
		 * Votes the person has chosen. A slot without a vote has no answer selected.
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
		 * Record a vote for one slot. The other slots keep their votes.
		 * A "yes" over the limit is refused, and the slot keeps showing its stored vote.
		 *
		 * @param slotId The slot voted on
		 * @param vote The chosen vote
		 */
		const onVote = (slotId: number, vote: DatePollVote): void => {
			if (storedVotes.value[String(slotId)] === vote) {
				return
			}
			const nextVotes = {
				...answeredVotes.value,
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
				const radios = document.getElementsByName(
					`datepoll-${props.id}-${slotId}`,
				) as NodeListOf<HTMLInputElement>
				for (const radio of radios) {
					radio.checked =
						radio.value === answeredVotes.value[String(slotId)]
				}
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
			allDay,
			allDayLabel,
			onAllDayChange,
			onAllowMaybeChange,
			onYesLimit,
			yesLimitPerPersonLabel,
			yesLimitPerSlotLabel,
			OptionType,
			applySubmissionError,
			allowedVotes,
			datePollSlotOffset,
			datePollVoteLabel,
			formatDatePollSlot,
			IconArrowDown,
			IconTimeZone,
			closeTimeZonePicker,
			onCreateSlot,
			onTimeZone,
			onTimeZoneFocusOut,
			onUpdateSlot,
			openTimeZonePicker,
			showSlotOffset,
			shownTimeZone,
			timeZoneLabel,
			shownTimeZoneOption,
			timeZoneElement,
			timeZoneOptions,
			timeZonePickerOpen,
			onVote,
			savedSlots,
			t,
			validate,
			answeredVotes,
		}
	},
})
</script>

<style lang="scss" scoped>
.datepoll-timezone {
	display: flex;
	align-items: center;
	gap: var(--default-grid-baseline);
	min-height: var(--default-clickable-area);
	margin-block-end: var(--default-grid-baseline);
	color: var(--color-text-maxcontrast);

	:deep(.button-vue) {
		color: inherit;
		font-size: inherit;
	}

	:deep(.button-vue__text) {
		font-weight: normal;
		line-height: var(--default-line-height);
	}

	:deep(.vs__search) {
		color: inherit;
		font-size: inherit;
	}

	:deep(.v-select.select.vs--single .vs__selected) {
		inset-block: 0;
		color: inherit;
		font-size: inherit;
	}

	.datepoll-timezone__select.v-select {
		min-width: min(300px, 100%);
		margin: 0;
	}
}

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

	&__timezone {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
		white-space: nowrap;
	}

	&__votes {
		display: flex;
		flex-wrap: wrap;
		gap: calc(2 * var(--default-grid-baseline));
	}
}
</style>
