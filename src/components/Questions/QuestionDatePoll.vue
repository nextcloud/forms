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
				:defaultVote="defaultVoteFor(answer)"
				:showOffset="showSlotOffset"
				:timeZone="shownTimeZone"
				:votes="defaultVoteChoices"
				@createAnswer="onCreateSlot"
				@defaultVote="(vote) => setDefaultVote(answer.id, vote)"
				@update:answer="onUpdateSlot"
				@delete="deleteSlot"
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

import IconArrowDown from '@material-symbols/svg-400/outlined/keyboard_arrow_down.svg?raw'
import IconTimeZone from '@material-symbols/svg-400/outlined/public.svg?raw'
import { showError } from '@nextcloud/dialogs'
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
	defaultVotes?: Partial<Record<string, DatePollVote>>
	yesLimitPerPerson?: number | null
	yesLimitPerSlot?: number | null
	timeZone?: string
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
		const question = useQuestion(props, { emit, rootElement })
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
					.sort(
						(left, right) =>
							Number(left.text) - Number(right.text)
							|| left.id - right.id,
					)
			}

			return questionMultiple.sortOptionsOfType(options, OptionType.Choice)
		})

		const savedSlots = computed(() => {
			return choices.value.filter((slot) => !slot.local)
		})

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
			if (!isDatePollTimeZone(extraSettings.value.timeZone)) {
				question.onExtraSettingsChange({ timeZone: pollTimeZone.value })
			}
		}

		const allowedVotes = computed<DatePollVote[]>(() => {
			return DATEPOLL_VOTES.filter(
				(vote) => vote !== 'maybe' || !!extraSettings.value.allowMaybe,
			)
		})

		/**
		 * Votes a slot can have as its default. A "yes" default is not offered with a per-slot
		 * limit, as it would make every submission fail once the slot is full.
		 */
		const defaultVoteChoices = computed<DatePollVote[]>(() =>
			allowedVotes.value.filter(
				(vote) =>
					vote !== 'yes'
					|| typeof extraSettings.value.yesLimitPerSlot !== 'number',
			),
		)

		const defaultVotes = computed(() => extraSettings.value.defaultVotes ?? {})

		/**
		 * The default votes to store. Without any, the setting is left out.
		 *
		 * @param defaults The default votes per slot id
		 */
		const storedDefaults = (
			defaults: Partial<Record<string, DatePollVote>>,
		): Partial<Record<string, DatePollVote>> | undefined =>
			Object.keys(defaults).length > 0 ? defaults : undefined

		/**
		 * Default votes without the given vote.
		 *
		 * @param removed The vote to remove from every slot
		 */
		const defaultsWithout = (
			removed: DatePollVote,
		): Partial<Record<string, DatePollVote>> | undefined => {
			const defaults = { ...defaultVotes.value }
			for (const [slotId, vote] of Object.entries(defaults)) {
				if (vote === removed) {
					delete defaults[slotId]
				}
			}
			return storedDefaults(defaults)
		}

		/**
		 * Default votes with the later "yes" votes removed once a per-person limit is reached.
		 *
		 * @param limit The maximum number of default "yes" votes to keep
		 */
		const dropExtraYesDefaults = (
			limit: number,
		): Partial<Record<string, DatePollVote>> | undefined => {
			const defaults = { ...defaultVotes.value }
			const yesIds = savedSlots.value
				.map((slot) => String(slot.id))
				.filter((slotId) => defaults[slotId] === 'yes')
			for (const slotId of yesIds.slice(limit)) {
				delete defaults[slotId]
			}
			return storedDefaults(defaults)
		}

		/**
		 * Store one slot's default vote. No vote clears it. A vote the slot does not offer
		 * as a default, or a "yes" past the per-person limit, is refused.
		 *
		 * @param optionId The slot
		 * @param vote The default vote, or null to clear it
		 */
		const setDefaultVote = (
			optionId: number,
			vote: DatePollVote | null,
		): void => {
			const defaults: Partial<Record<string, DatePollVote>> = {
				...defaultVotes.value,
			}
			const id = String(optionId)
			if (vote === null) {
				delete defaults[id]
			} else if (!defaultVoteChoices.value.includes(vote)) {
				return
			} else {
				defaults[id] = vote
			}
			const limit = extraSettings.value.yesLimitPerPerson
			if (vote === 'yes' && typeof limit === 'number') {
				const yesCount = Object.values(defaults).filter(
					(stored) => stored === 'yes',
				).length
				if (yesCount > limit) {
					showError(
						n(
							'forms',
							'You can choose at most one "yes"',
							'You can choose at most %n "yes"',
							limit,
						),
					)
					return
				}
			}
			question.onExtraSettingsChange({
				defaultVotes: storedDefaults(defaults),
			})
		}

		const defaultVoteFor = (answer: FormsOption): DatePollVote | null => {
			if (answer.local) {
				return null
			}
			return defaultVotes.value[String(answer.id)] ?? null
		}

		const onCreateSlot = async (
			index: number,
			answer: FormsOption,
			defaultVote?: DatePollVote | null,
		): Promise<void> => {
			keepPollTimeZone()
			questionMultiple.onCreateAnswer(index, answer)
			if (defaultVote && answer.id) {
				// The default vote is a second update of the question: wait until the form has the new slot
				await nextTick()
				setDefaultVote(answer.id, defaultVote)
			}
		}

		const deleteSlot = (option: FormsOption): void => {
			questionMultiple.deleteOption(option)
			if (!option.id || !defaultVotes.value[String(option.id)]) {
				return
			}
			const defaults = { ...defaultVotes.value }
			delete defaults[String(option.id)]
			question.onExtraSettingsChange({
				defaultVotes: storedDefaults(defaults),
			})
		}

		const onUpdateSlot = (index: number, answer: FormsOption): void => {
			keepPollTimeZone()
			questionMultiple.updateAnswer(index, answer)
		}

		const slotTexts = computed(() => savedSlots.value.map((slot) => slot.text))
		const showSlotOffset = computed(() =>
			datePollCrossesOffsetChange(slotTexts.value, shownTimeZone.value),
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

		const storedVotes = computed<Record<string, DatePollVote>>(() => {
			const value = props.values
			if (!value || Array.isArray(value)) {
				return {}
			}
			return value as Record<string, DatePollVote>
		})

		/**
		 * Votes the person has chosen. A slot they have not voted on shows its default vote.
		 */
		const answeredVotes = computed<Record<string, DatePollVote>>(() => {
			const result: Record<string, DatePollVote> = {}
			for (const slot of savedSlots.value) {
				const slotId = String(slot.id)
				const stored = storedVotes.value[slotId]
				const vote = stored ?? defaultVotes.value[slotId]
				if (vote && allowedVotes.value.includes(vote)) {
					result[slotId] = vote
				}
			}
			return result
		})

		watch(
			answeredVotes,
			(validVotes) => {
				if (!props.readOnly) {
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
			if (allowMaybe) {
				question.onExtraSettingsChange({ allowMaybe })
				return
			}
			question.onExtraSettingsChange({
				allowMaybe,
				defaultVotes: defaultsWithout('maybe'),
			})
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
			if (parsed < 1) {
				return
			}
			if (key === 'yesLimitPerPerson') {
				question.onExtraSettingsChange({
					yesLimitPerPerson: parsed,
					defaultVotes: dropExtraYesDefaults(parsed),
				})
				return
			}
			question.onExtraSettingsChange({
				yesLimitPerSlot: parsed,
				defaultVotes: defaultsWithout('yes'),
			})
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
			defaultVoteChoices,
			defaultVoteFor,
			deleteSlot,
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
			setDefaultVote,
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
