<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<Question
		ref="rootElement"
		v-bind="questionProps"
		:titlePlaceholder="answerType.titlePlaceholder"
		:warningInvalid="answerType.warningInvalid"
		:errorMessage="errorMessage"
		:infoMessage="hasError ? undefined : (limitsHint ?? undefined)"
		v-on="commonListeners">
		<template v-if="answerType.pickerType === 'date'" #actions>
			<NcActionCheckbox
				:modelValue="dateRange"
				@update:modelValue="onDateRangeChange">
				{{ t('forms', 'Use date range') }}
			</NcActionCheckbox>
			<NcActionInput
				type="date"
				isNativePicker
				:modelValue="dateMin"
				:label="t('forms', 'Earliest date')"
				hideLabel
				:formatter="extraSettingsFormatter"
				:max="dateMax"
				@update:modelValue="onDateMinChange">
				<template #icon>
					<NcIconSvgWrapper
						:svg="svgTodayIcon"
						:name="t('forms', 'Earliest date')" />
				</template>
			</NcActionInput>
			<NcActionInput
				type="date"
				isNativePicker
				:modelValue="dateMax"
				:label="t('forms', 'Latest date')"
				hideLabel
				:formatter="extraSettingsFormatter"
				:min="dateMin"
				@update:modelValue="onDateMaxChange">
				<template #icon>
					<NcIconSvgWrapper
						:svg="svgEventIcon"
						:name="t('forms', 'Latest date')" />
				</template>
			</NcActionInput>
		</template>
		<template v-else-if="answerType.pickerType === 'time'" #actions>
			<NcActionCheckbox
				:modelValue="timeRange"
				@update:modelValue="onTimeRangeChange">
				{{ t('forms', 'Use time range') }}
			</NcActionCheckbox>
			<NcActionInput
				type="time"
				isNativePicker
				:modelValue="timeMin"
				:label="t('forms', 'Earliest time')"
				hideLabel
				:max="timeMax"
				@update:modelValue="onTimeMinChange">
				<template #icon>
					<NcIconSvgWrapper
						:svg="svgClockLoader20"
						:name="t('forms', 'Earliest time')" />
				</template>
			</NcActionInput>
			<NcActionInput
				type="time"
				isNativePicker
				:modelValue="timeMax"
				:label="t('forms', 'Latest time')"
				hideLabel
				:min="timeMin"
				@update:modelValue="onTimeMaxChange">
				<template #icon>
					<NcIconSvgWrapper
						:svg="svgClockLoader80"
						:name="t('forms', 'Latest time')" />
				</template>
			</NcActionInput>
		</template>
		<div v-if="!readOnly" class="question__content">
			<input
				class="question__input"
				disabled
				:aria-label="createPlaceholder"
				:placeholder="createPlaceholder" />
		</div>
		<div
			v-else
			class="question__content question__dates"
			:role="isRangeQuestion ? 'group' : undefined"
			:aria-labelledby="isRangeQuestion ? titleId : undefined">
			<div
				v-for="(field, fieldIndex) in fields"
				:key="fieldIndex"
				class="question__date">
				<label v-if="isRangeQuestion" :for="field.id">
					{{ field.label }}
				</label>
				<input
					:id="field.id"
					ref="inputs"
					class="question__input"
					:type="inputType"
					:value="field.value"
					:min="limits.min ?? undefined"
					:max="limits.max ?? undefined"
					:required="isRequired || (isRangeQuestion && isAnswered)"
					:aria-labelledby="isRangeQuestion ? undefined : titleId"
					:aria-describedby="describedBy"
					:aria-errormessage="hasError ? errorId : undefined"
					:aria-invalid="hasError ? 'true' : undefined"
					@invalid.prevent="validate"
					@input="onInput(fieldIndex, $event)" />
			</div>
		</div>
		<template #insert>
			<slot name="insert" />
		</template>
	</Question>
</template>

<script lang="ts">
import { t } from '@nextcloud/l10n'
import moment from '@nextcloud/moment'
import { computed, defineComponent, nextTick, ref } from 'vue'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import Question from './Question.vue'
import svgClockLoader20 from '../../../img/symbols/clock_loader_20.svg?raw'
import svgClockLoader80 from '../../../img/symbols/clock_loader_80.svg?raw'
import svgEventIcon from '../../../img/symbols/event.svg?raw'
import svgTodayIcon from '../../../img/symbols/today.svg?raw'
import {
	QUESTION_EMITS,
	QUESTION_PROPS,
	useQuestion,
} from '../../composables/useQuestion.ts'
import { toLimit } from '../../utils/PrefilledLink.ts'

type QuestionDateExtraSettings = {
	dateRange?: boolean
	dateMax?: string | number | null
	dateMin?: string | number | null
	timeRange?: boolean
	timeMax?: string | null
	timeMin?: string | null
}

export default defineComponent({
	name: 'QuestionDate',

	components: {
		NcActionCheckbox,
		NcActionInput,
		NcIconSvgWrapper,
		Question,
	},

	props: QUESTION_PROPS,
	emits: [...QUESTION_EMITS, 'update:values'],

	setup(props, { emit }) {
		const rootElement = ref<{ $el?: HTMLElement } | null>(null)
		const inputs = ref<HTMLInputElement[]>([])
		const values = computed(() => {
			return props.values as Array<string | undefined>
		})
		const extraSettings = computed(() => {
			return (
				(props.extraSettings as QuestionDateExtraSettings | undefined) ?? {}
			)
		})

		const isRangeQuestion = computed(() => {
			return extraSettings.value.dateRange || extraSettings.value.timeRange
				? true
				: false
		})

		const isAnswered = computed(() => values.value.some(Boolean))

		const inputType = computed(() =>
			props.answerType.pickerType === 'datetime'
				? 'datetime-local'
				: props.answerType.pickerType,
		)

		/**
		 * The earliest and latest value an input accepts, years have four digits at most
		 */
		const limits = computed(() => {
			const { dateMin, dateMax, timeMin, timeMax } = extraSettings.value
			switch (props.answerType.pickerType) {
				case 'date':
					return {
						min: toLimit(dateMin),
						max: toLimit(dateMax) ?? '9999-12-31',
					}
				case 'time':
					return { min: toLimit(timeMin), max: toLimit(timeMax) }
				default:
					return { min: null, max: '9999-12-31T23:59' }
			}
		})

		/**
		 * The allowed range of a date or time question, `null` if it has none
		 */
		const limitsHint = computed<string | null>(() => {
			const { dateMin, dateMax, timeMin, timeMax } = extraSettings.value
			const isTime = props.answerType.pickerType === 'time'
			const format = (limit: unknown) => {
				const value = toLimit(limit)
				return value
					? moment(value, props.answerType.storageFormat).format(
							props.answerType.momentFormat,
						)
					: null
			}
			const min = format(isTime ? timeMin : dateMin)
			const max = format(isTime ? timeMax : dateMax)
			if (min && max) {
				return isTime
					? t('forms', 'Enter a time from {min} to {max}', { min, max })
					: t('forms', 'Enter a date from {min} to {max}', { min, max })
			}
			if (min) {
				return isTime
					? t('forms', 'Enter a time from {min} on', { min })
					: t('forms', 'Enter a date from {min} on', { min })
			}
			if (max) {
				return isTime
					? t('forms', 'Enter a time up to {max}', { max })
					: t('forms', 'Enter a date up to {max}', { max })
			}
			return null
		})

		const question = useQuestion(props, {
			emit,
			rootElement,
			infoMessage: limitsHint,
		})

		const fields = computed(() => {
			const labels = isRangeQuestion.value
				? [t('forms', 'From'), t('forms', 'To')]
				: ['']
			return labels.map((label, index) => ({
				id: `${question.titleId.value}_date${index}`,
				label,
				value: (values.value[index] ?? '').replace(' ', 'T'),
			}))
		})

		/**
		 * Datepicker timestamp to string
		 *
		 * @param datetime the datepicker Date
		 * @return
		 */
		const stringifyDate = (datetime: Date): string => {
			return moment(datetime).format('L')
		}

		/**
		 * Format a date in the storage format with Latin digits, independent of the user's locale
		 *
		 * @param value the date to format
		 * @return
		 */
		const toStorage = (value: moment.MomentInput): string => {
			return moment(value).locale('en').format(props.answerType.storageFormat)
		}

		/**
		 * Form expires timestamp to Date of the datepicker
		 *
		 * @param value the expires timestamp or formatted date string
		 * @return
		 */
		const parseTimestampToDate = (value: string | number): Date => {
			return moment(value, [props.answerType.storageFormat, 'X']).toDate()
		}

		const createPlaceholder = computed(() =>
			isRangeQuestion.value
				? props.answerType.createPlaceholderRange
				: props.answerType.createPlaceholder,
		)

		/**
		 * The maximum allowable date for the date input field
		 */
		const dateMax = computed<Date | undefined>(() => {
			return extraSettings.value.dateMax
				? moment(extraSettings.value.dateMax, [
						props.answerType.storageFormat,
						'X',
					]).toDate()
				: undefined
		})

		/**
		 * The minimum allowable date for the date input field
		 */
		const dateMin = computed<Date | undefined>(() => {
			return extraSettings.value.dateMin
				? moment(extraSettings.value.dateMin, [
						props.answerType.storageFormat,
						'X',
					]).toDate()
				: undefined
		})

		const dateRange = computed(() => {
			return extraSettings.value.dateRange ?? false
		})

		/**
		 * The maximum allowable time for the time input field
		 */
		const timeMax = computed<Date | undefined>(() => {
			return extraSettings.value.timeMax
				? moment(
						extraSettings.value.timeMax,
						props.answerType.storageFormat,
					).toDate()
				: undefined
		})

		/**
		 * The minimum allowable time for the time input field
		 */
		const timeMin = computed<Date | undefined>(() => {
			return extraSettings.value.timeMin
				? moment(
						extraSettings.value.timeMin,
						props.answerType.storageFormat,
					).toDate()
				: undefined
		})

		const timeRange = computed(() => {
			return extraSettings.value.timeRange ?? false
		})

		/**
		 * The error of the answer, `null` if it is valid
		 */
		const getError = (): string | null => {
			const [from, to] = inputs.value
			if (inputs.value.some((input) => input.validity.badInput)) {
				return t('forms', 'This entry is not complete')
			}
			if (!isAnswered.value) {
				return props.isRequired
					? t('forms', 'You must answer this question')
					: null
			}
			if (inputs.value.some((input) => !input.value)) {
				return t('forms', 'Fill in the start and the end')
			}
			if (
				inputs.value.some(
					({ validity }) =>
						validity.rangeUnderflow || validity.rangeOverflow,
				)
			) {
				return limitsHint.value ?? t('forms', 'This entry is not valid')
			}
			if (to && to.value < from.value) {
				return t('forms', 'The end must not be before the start')
			}
			return null
		}

		const validate = async (): Promise<boolean> => {
			question.errorMessage.value = getError()
			return question.errorMessage.value === null
		}

		/**
		 * Handles the change event for the maximum date input.
		 * Updates the maximum allowable date based on the provided value.
		 *
		 * @param value - The new maximum date value. Can be a string or a Date object.
		 */
		const onDateMaxChange = (value: string | Date | null): void => {
			question.onExtraSettingsChange({
				dateMax: value === null || value === '' ? null : toStorage(value),
			})
		}

		/**
		 * Handles the change event for the minimum date input.
		 * Updates the minimum allowable date based on the provided value.
		 *
		 * @param value - The new minimum date value. Can be a string or a Date object.
		 */
		const onDateMinChange = (value: string | Date | null): void => {
			question.onExtraSettingsChange({
				dateMin: value === null || value === '' ? null : toStorage(value),
			})
		}

		/**
		 * Handles the change event for the date range selection.
		 * Updates the extra settings with the new date range value.
		 *
		 * @param value - The new value of the date range selection.
		 *                          If true, the date range is enabled; otherwise, null.
		 */
		const onDateRangeChange = (value: boolean): void => {
			question.onExtraSettingsChange({
				dateRange: value === true ? true : null,
			})
		}

		/**
		 * Handles the change event for the maximum time input.
		 * Updates the maximum allowable date based on the provided value.
		 *
		 * @param value - The new maximum date value. Can be a string or a Date object.
		 */
		const onTimeMaxChange = (value: string | Date | null): void => {
			question.onExtraSettingsChange({
				timeMax:
					value === null
					|| (value instanceof Date
						&& value.getTime()
							=== new Date(new Date().setHours(24, 0, 0, 0)).getTime())
						? null
						: toStorage(value),
			})
		}

		/**
		 * Handles the change event for the minimum date input.
		 * Updates the minimum allowable date based on the provided value.
		 *
		 * @param value - The new minimum date value. Can be a string or a Date object.
		 */
		const onTimeMinChange = (value: string | Date | null): void => {
			question.onExtraSettingsChange({
				timeMin:
					value === null
					|| (value instanceof Date
						&& value.getTime()
							=== new Date(new Date().setHours(0, 0, 0, 0)).getTime())
						? null
						: toStorage(value),
			})
		}

		/**
		 * Handles the change event for the date range selection.
		 * Updates the extra settings with the new date range value.
		 *
		 * @param value - The new value of the date range selection.
		 *                          If true, the date range is enabled; otherwise, null.
		 */
		const onTimeRangeChange = (value: boolean): void => {
			question.onExtraSettingsChange({
				timeRange: value === true ? true : null,
			})
		}

		/**
		 * Store the value of an input, and check an answer with an error again
		 *
		 * @param index the index of the input
		 * @param event the input event
		 */
		const onInput = async (index: number, event: Event): Promise<void> => {
			const newValues = fields.value.map((field, fieldIndex) =>
				(fieldIndex === index
					? (event.target as HTMLInputElement).value
					: field.value
				).replace('T', ' '),
			)
			emit('update:values', newValues.some(Boolean) ? newValues : [])
			if (question.hasError.value) {
				await nextTick()
				await validate()
			}
		}

		return {
			...question,
			rootElement,
			createPlaceholder,
			fields,
			inputs,
			inputType,
			isAnswered,
			limits,
			limitsHint,
			onInput,
			extraSettingsFormatter: {
				stringify: stringifyDate,
				parse: parseTimestampToDate,
			},

			svgClockLoader80,
			svgClockLoader20,
			svgEventIcon,
			svgTodayIcon,
			t,
			isRangeQuestion,
			dateMax,
			dateMin,
			dateRange,
			timeMax,
			timeMin,
			timeRange,
			validate,
			onDateMaxChange,
			onDateMinChange,
			onDateRangeChange,
			onTimeMaxChange,
			onTimeMinChange,
			onTimeRangeChange,
		}
	},
})
</script>

<style lang="scss" scoped>
@use '../../scssmixins/colorScheme.scss' as *;

.question__dates {
	display: flex;
	flex-wrap: wrap;
	gap: calc(2 * var(--default-grid-baseline));
}

.question__date {
	flex: 1 1 200px;
	min-width: 0;
}

.question__input {
	@include color-scheme;
	width: 100%;
	min-height: var(--default-clickable-area);
	margin: 0;

	&[aria-invalid='true'] {
		border-color: var(--color-border-error, var(--color-error)) !important;
	}

	&:disabled {
		width: calc(100% - var(--default-clickable-area)) !important;
		margin-inline-start: -12px;
	}
}
</style>
