<!--
  - SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<Question
		ref="rootElement"
		v-bind="questionProps"
		:titlePlaceholder="answerType.titlePlaceholder"
		:warningInvalid="answerType.warningInvalid"
		:errorMessage="errorMessage"
		v-on="commonListeners">
		<template v-if="!isPromoter" #actions>
			<NcActionInput
				v-if="!isRating"
				:modelValue="optionsLowest"
				type="multiselect"
				:clearable="false"
				:label="t('forms', 'Lowest value')"
				:aria-label-combobox="t('forms', 'Lowest value')"
				labelOutside
				:options="[0, 1]"
				required
				@update:modelValue="onOptionsLowestChange">
				<template #icon>
					<NcIconSvgWrapper :svg="IconPencil" />
				</template>
			</NcActionInput>
			<NcActionInput
				:modelValue="optionsHighest"
				type="multiselect"
				:clearable="false"
				:label="highestLabel"
				:aria-label-combobox="highestLabel"
				labelOutside
				:options="[2, 3, 4, 5, 6, 7, 8, 9, 10]"
				required
				@update:modelValue="onOptionsHighestChange">
				<template #icon>
					<NcIconSvgWrapper :svg="IconPencil" />
				</template>
			</NcActionInput>
			<NcActionInput
				v-if="isRating"
				:modelValue="ratingIcon.id"
				type="multiselect"
				:clearable="false"
				:label="ratingIconLabel"
				:aria-label-combobox="ratingIconLabel"
				labelOutside
				:options="ratingIcons"
				:reduce="ratingIconId"
				@update:modelValue="onRatingIconChange">
				<template #icon>
					<NcIconSvgWrapper :svg="ratingIcon.outline" />
				</template>
			</NcActionInput>
		</template>

		<fieldset
			v-if="isRating"
			class="question-rating"
			:style="{ '--rating-color': ratingIcon.color }"
			:aria-label="readOnly ? undefined : text || t('forms', 'Rating')"
			:aria-labelledby="readOnly ? titleId : undefined"
			:aria-describedby="describedBy"
			:disabled="!readOnly || fixedAnswer">
			<label
				v-for="option in scaleOptions"
				:key="option"
				class="question-rating__option"
				:class="{ 'question-rating__option--on': option <= ratingValue }">
				<input
					class="question-rating__input"
					type="radio"
					:name="`${id}-answer`"
					:aria-label="option.toString()"
					:aria-describedby="hasError ? errorId : undefined"
					:aria-errormessage="hasError ? errorId : undefined"
					:aria-invalid="hasError ? 'true' : undefined"
					:value="option.toString()"
					:checked="option === ratingValue"
					:required="isRequired"
					@change="onChange(option.toString())"
					@invalid.prevent="validate" />
				<NcIconSvgWrapper
					:svg="
						option <= ratingValue
							? ratingIcon.filled
							: ratingIcon.outline
					"
					:size="34" />
			</label>
		</fieldset>
		<div
			v-else
			class="question__content question-linear-scale"
			:class="{
				question__content__edit: !readOnly,
			}">
			<template v-if="!readOnly">
				<label
					:for="`q${index}__label_lowest_input`"
					class="question-linear-scale__label-title question-linear-scale__label-title-lowest">
					{{ t('forms', 'Label for lowest value') }}
				</label>
				<NcTextArea
					:id="`q${index}__label_lowest_input`"
					ref="lowest"
					:modelValue="optionsLabelLowest"
					class="question-linear-scale__label-input question-linear-scale__label-input-lowest"
					labelOutside
					:placeholder="t('forms', 'Label (optional)')"
					resize="none"
					@input="resizeLabel('lowest')"
					@blur="onBlur('lowest')"
					@update:modelValue="onOptionsLabelLowestChange" />
			</template>
			<div
				v-else-if="optionsLabelLowest !== ''"
				:id="labelId"
				class="question-linear-scale__label question-linear-scale__label-lowest">
				{{ optionsLabelLowest }}
			</div>
			<fieldset
				class="question-linear-scale__options"
				:aria-labelledby="readOnly ? titleId : undefined"
				:aria-describedby="describedBy">
				<legend class="hidden-visually">
					{{
						t(
							'forms',
							'From {firstOption} to {lastOption}',
							{
								firstOption: optionsLabelLowest,
								lastOption: optionsLabelHighest,
							},
							{ escape: false, sanitize: false },
						)
					}}
				</legend>
				<div
					v-for="(option, index) in scaleOptions"
					:key="option"
					class="question-linear-scale__option">
					<label :for="`linear-scale-${id}-${option}`">{{ option }}</label>
					<NcCheckboxRadioSwitch
						:id="`linear-scale-${id}-${option}`"
						:aria-label="option.toString()"
						:aria-describedby="optionDescribedBy(index)"
						:aria-errormessage="hasError ? errorId : undefined"
						:aria-invalid="hasError ? 'true' : undefined"
						:disabled="!readOnly || fixedAnswer"
						:modelValue="questionValues"
						:value="option.toString()"
						:name="`${id}-answer`"
						type="radio"
						:required="isRequired"
						@invalid.prevent="validate"
						@update:modelValue="onChange" />
				</div>
			</fieldset>
			<template v-if="!readOnly">
				<label
					:for="`q${index}__label_highest_input`"
					class="question-linear-scale__label-title question-linear-scale__label-title-highest">
					{{ t('forms', 'Label for highest value') }}
				</label>
				<NcTextArea
					:id="`q${index}__label_highest_input`"
					ref="highest"
					:modelValue="optionsLabelHighest"
					class="question-linear-scale__label-input question-linear-scale__label-input-highest"
					labelOutside
					:placeholder="t('forms', 'Label (optional)')"
					resize="none"
					@input="resizeLabel('highest')"
					@blur="onBlur('highest')"
					@update:modelValue="onOptionsLabelHighestChange" />
			</template>
			<div
				v-else-if="optionsLabelHighest !== ''"
				:id="labelHighestId"
				class="question-linear-scale__label question-linear-scale__label-highest">
				{{ optionsLabelHighest }}
			</div>
		</div>
		<ul v-if="jumps.showTargets" class="question-linear-scale__targets">
			<li
				v-for="option in scaleOptions"
				:key="option"
				class="question-linear-scale__target">
				<JumpTargetSelect
					:modelValue="jumps.getTarget({ value: option })"
					:options="jumps.targetOptions"
					:inputLabel="getTargetInputLabel(option)"
					@update:modelValue="
						jumps.setTarget({ value: option }, $event)
					" />
			</li>
		</ul>
		<template #insert>
			<slot name="insert" />
		</template>
	</Question>
</template>

<script lang="ts">
import type { RatingIcon } from '../../models/RatingIcons.ts'

import { t } from '@nextcloud/l10n'
import { computed, defineComponent, nextTick, onMounted, ref } from 'vue'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import JumpTargetSelect from './JumpTargetSelect.vue'
import Question from './Question.vue'
import IconPencil from '../../../img/symbols/edit.svg?raw'
import {
	QUESTION_EMITS,
	QUESTION_PROPS,
	useQuestion,
} from '../../composables/useQuestion.ts'
import {
	getLinearScaleDefaultLabels,
	LinearScaleType,
} from '../../models/Constants.ts'
import { getRatingIcon, RATING_ICONS } from '../../models/RatingIcons.ts'

type LinearScaleExtraSettings = {
	optionsLowest?: number | null
	optionsHighest?: number | null
	optionsLabelLowest?: string | null
	optionsLabelHighest?: string | null
	questionType?: string
	ratingIcon?: string | null
}

export default defineComponent({
	name: 'QuestionLinearScale',

	components: {
		NcIconSvgWrapper,
		NcActionInput,
		NcCheckboxRadioSwitch,
		NcTextArea,
		JumpTargetSelect,
		Question,
	},

	props: QUESTION_PROPS,
	emits: [...QUESTION_EMITS, 'update:values'],

	setup(props, { emit }) {
		const rootElement = ref<{ $el?: HTMLElement } | null>(null)
		const question = useQuestion(props, { emit, rootElement })
		const values = computed<string[]>(() => {
			return props.values as string[]
		})
		const extraSettings = computed<LinearScaleExtraSettings>(() => {
			return (
				(props.extraSettings as LinearScaleExtraSettings | undefined) ?? {}
			)
		})
		const isRating = computed<boolean>(
			() => extraSettings.value.questionType === LinearScaleType.Rating,
		)
		const ratingIcon = computed<RatingIcon>(() =>
			getRatingIcon(extraSettings.value.ratingIcon),
		)
		const ratingValue = computed<number>(
			() => parseInt(values.value?.[0] ?? '') || 0,
		)
		// TRANSLATORS Label of the choice between stars, hearts and thumbs up as the icons of a rating
		const ratingIconLabel = t('forms', 'Icon')
		const highestLabel = computed<string>(() =>
			isRating.value
				? // TRANSLATORS Label of the choice of how many icons a rating offers, the highest rating that can be given
					t('forms', 'Highest rating')
				: t('forms', 'Highest value'),
		)
		const isPromoter = computed<boolean>(
			() => extraSettings.value.questionType === LinearScaleType.Promoter,
		)
		const lowest = ref<{ $refs: { input: HTMLTextAreaElement } } | null>(null)
		const highest = ref<{ $refs: { input: HTMLTextAreaElement } } | null>(null)

		const { lowest: defaultLowestLabel, highest: defaultHighestLabel } =
			getLinearScaleDefaultLabels(extraSettings.value.questionType)

		const optionsLowest = computed<number>({
			get: () => {
				return extraSettings.value.optionsLowest ?? 1
			},
			set: (value: number) => {
				question.onExtraSettingsChange({
					optionsLowest: value === 1 ? null : value,
				})
			},
		})

		const optionsHighest = computed<number>({
			get: () => {
				return extraSettings.value.optionsHighest ?? 5
			},
			set: (value: number) => {
				question.onExtraSettingsChange({
					optionsHighest: value === 5 ? null : value,
				})
			},
		})

		const optionsLabelLowest = computed<string>({
			get: () => {
				return extraSettings.value.optionsLabelLowest ?? defaultLowestLabel
			},
			set: (value: string) => {
				question.onExtraSettingsChange({
					optionsLabelLowest: value === defaultLowestLabel ? null : value,
				})
			},
		})

		const optionsLabelHighest = computed<string>({
			get: () => {
				return extraSettings.value.optionsLabelHighest ?? defaultHighestLabel
			},
			set: (value: string) => {
				question.onExtraSettingsChange({
					optionsLabelHighest:
						value === defaultHighestLabel ? null : value,
				})
			},
		})

		const scaleOptions = computed<number[]>(() => {
			return Array.from(
				{ length: optionsHighest.value - optionsLowest.value + 1 },
				(_, i) => i + optionsLowest.value,
			)
		})

		const questionValues = computed(() => values.value)

		/**
		 * A scale value with the label of its end of the scale, e.g. "1 - Strongly disagree", and a value of a rating alone
		 *
		 * @param option the value
		 */
		const getValueText = (option: number): string => {
			const label = isRating.value
				? ''
				: option === optionsLowest.value
					? optionsLabelLowest.value
					: option === optionsHighest.value
						? optionsLabelHighest.value
						: ''
			return label
				? t(
						'forms',
						'{value} - {label}',
						{ value: option, label },
						{ escape: false, sanitize: false },
					)
				: String(option)
		}

		/**
		 * Visible label of the select where a scale value goes, e.g. "Option 5 - Strongly agree go to"
		 *
		 * @param option the value
		 */
		const getTargetInputLabel = (option: number): string =>
			// TRANSLATORS {value} is a value of a linear scale, possibly with its label, e.g. "5 - Strongly agree"
			t(
				'forms',
				'Option {value} go to',
				{ value: getValueText(option) },
				{ escape: false, sanitize: false },
			)

		/**
		 * ID for the label for the lowest option
		 */
		const labelId = computed(() => 'q' + props.index + '__label_lowest')

		/**
		 * ID for the label for the highest option
		 */
		const labelHighestId = computed(() => 'q' + props.index + '__label_highest')

		/**
		 * IDs of what describes an option: the lowest label for the first option,
		 * the highest label for the last one, and the error while one is shown
		 *
		 * @param index the position of the option
		 */
		const optionDescribedBy = (index: number): string | undefined => {
			if (!props.readOnly) {
				return undefined
			}
			const ids = question.hasError.value ? [question.errorId.value] : []
			if (index === 0 && optionsLabelLowest.value !== '') {
				ids.unshift(labelId.value)
			} else if (
				index === scaleOptions.value.length - 1
				&& optionsLabelHighest.value !== ''
			) {
				ids.unshift(labelHighestId.value)
			}
			return ids.join(' ') || undefined
		}

		const isUnique = computed(() => props.answerType.unique === true)

		/**
		 * Resizes the given label to fit within the specified constraints.
		 *
		 * @param label - The label identifier, either 'lowest' or 'highest', indicating which label to resize.
		 */
		const resizeLabel = (label: 'lowest' | 'highest'): void => {
			let textarea: HTMLTextAreaElement | undefined
			const refTarget = label === 'lowest' ? lowest.value : highest.value
			if (refTarget) {
				textarea = refTarget.$refs.input
			}
			// next tick ensures that the textarea is attached to DOM
			nextTick(() => {
				if (textarea) {
					textarea.style.cssText = 'height: 0'
					// include 2px border
					textarea.style.cssText = `height: ${textarea.scrollHeight + 4}px; resize: none;`
				}
			})
		}

		onMounted(() => {
			if (!props.readOnly && !isRating.value) {
				resizeLabel('lowest')
				resizeLabel('highest')
			}
		})

		const validate = async (): Promise<boolean> => {
			if (props.isRequired && values.value.length === 0) {
				question.errorMessage.value = t(
					'forms',
					'You must answer this question',
				)
				return false
			}

			question.errorMessage.value = null
			return true
		}

		const onChange = (option: string): void => {
			emit('update:values', [option])
			question.errorMessage.value = null
		}

		/**
		 * The id of a rating icon, the value the icon dropdown stands for
		 *
		 * @param icon the rating icon
		 */
		const ratingIconId = (icon: RatingIcon): RatingIcon['id'] => icon.id

		const onRatingIconChange = (icon: RatingIcon['id']): void => {
			question.onExtraSettingsChange({
				ratingIcon: icon === RATING_ICONS[0].id ? null : icon,
			})
		}

		const onOptionsLowestChange = (value: number): void => {
			optionsLowest.value = value
		}

		const onOptionsHighestChange = (value: number): void => {
			optionsHighest.value = value
		}

		const onOptionsLabelLowestChange = (value: string): void => {
			optionsLabelLowest.value = value
		}

		const onOptionsLabelHighestChange = (value: string): void => {
			optionsLabelHighest.value = value
		}

		/**
		 * Handles the blur event for a label input.
		 *
		 * @param label - The label that is being blurred.
		 *                         It can be either 'lowest' or 'highest' indicating
		 *                         which label input (lowest value or highest value) triggered the blur event.
		 */
		const onBlur = (label: 'lowest' | 'highest'): void => {
			if (label === 'lowest') {
				optionsLabelLowest.value = optionsLabelLowest.value
					.replace(/[\r\n]+/gm, ' ')
					.trim()
			} else if (label === 'highest') {
				optionsLabelHighest.value = optionsLabelHighest.value
					.replace(/[\r\n]+/gm, ' ')
					.trim()
			}
			resizeLabel(label)
		}

		return {
			...question,
			rootElement,
			IconPencil,
			t,
			lowest,
			highest,
			scaleOptions,
			getTargetInputLabel,
			isUnique,
			questionValues,
			labelId,
			labelHighestId,
			optionDescribedBy,
			optionsLowest,
			optionsHighest,
			optionsLabelLowest,
			optionsLabelHighest,
			isRating,
			highestLabel,
			ratingIcon,
			ratingIconLabel,
			ratingIconId,
			ratingIcons: RATING_ICONS,
			ratingValue,
			onRatingIconChange,
			isPromoter,
			validate,
			onChange,
			onOptionsLowestChange,
			onOptionsHighestChange,
			onOptionsLabelLowestChange,
			onOptionsLabelHighestChange,
			resizeLabel,
			onBlur,
		}
	},
})
</script>

<style lang="scss" scoped>
.question-rating {
	align-items: center;
	border: none;
	display: flex;
	flex-wrap: wrap;
	gap: calc(4 * var(--default-grid-baseline));
	margin: 0;
	padding: 0;

	&__option {
		align-items: center;
		border-radius: var(--border-radius);
		color: var(--color-text-maxcontrast);
		cursor: pointer;
		display: inline-flex;
		justify-content: center;
		min-height: var(--default-clickable-area);
		min-width: var(--default-clickable-area);
		position: relative;
		transition:
			color 0.1s ease-in-out,
			transform 0.1s ease-in-out;

		&:has(:focus-visible) {
			outline: 2px solid var(--color-primary-element);
			outline-offset: -2px;
		}

		&--on {
			color: var(--rating-color);
		}

		@media (prefers-reduced-motion: reduce) {
			transition: none;
		}
	}

	&__input {
		height: 100%;
		inset: 0;
		margin: 0;
		opacity: 0 !important;
		pointer-events: none;
		position: absolute;
		width: 100%;
	}

	&:disabled &__option {
		cursor: default;
	}

	@media (hover: hover) and (prefers-reduced-motion: no-preference) {
		&:not(:disabled) &__option:hover {
			transform: scale(1.1);
		}
	}
}

.question-linear-scale__targets {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
	margin-block-start: calc(2 * var(--default-grid-baseline));
	max-width: 440px;
	padding-inline-end: calc(var(--default-clickable-area) + 12px);
}

.question-linear-scale__target {
	display: flex;
	container-type: inline-size;
}

.question__content {
	display: flex;

	@media (max-width: 768px) {
		flex-wrap: wrap; // Allow wrapping for smaller screens
	}

	&__edit {
		margin-inline-start: -12px;
		margin-inline-end: calc(var(--clickable-area-large) - 2px);
		display: grid;
		grid-template-columns: 120px 1fr 120px;
		grid-template-areas:
			'lowest-title . highest-title'
			'lowest options highest';
		align-items: center;

		@media (max-width: 768px) {
			grid-template-columns: 1fr;
			grid-template-areas: 'lowest-title' 'lowest' 'options' 'highest-title' 'highest';
		}
	}

	.question-linear-scale {
		&__label {
			width: 120px;
			align-self: center;
			flex-shrink: 0;

			&-lowest {
				text-align: start;
			}

			&-highest {
				text-align: end;

				@media (max-width: 768px) {
					text-align: start;
				}
			}

			@media (max-width: 768px) {
				width: 100%; // Full width on smaller screens
				padding-block: var(--default-grid-baseline);
			}
		}

		&__label-input {
			width: 120px;
			align-self: center;
			min-height: fit-content;
			flex-shrink: 0;

			&-lowest {
				grid-area: lowest;
			}

			&-highest {
				grid-area: highest;
			}

			@media (max-width: 768px) {
				width: 100%; // Full width on smaller screens
				padding-block: var(--default-grid-baseline);
			}
		}

		&__label-title {
			align-self: end;
			margin-bottom: var(--default-grid-baseline);
			padding-inline: calc(var(--border-width-input-focused, 2px) + 10px);
			font-size: 13px;
			font-weight: var(--font-weight-element, 500);
			line-height: 1.5;

			&-lowest {
				grid-area: lowest-title;
			}

			&-highest {
				grid-area: highest-title;
			}
		}

		&__options {
			grid-area: options;
			width: 100%;
			display: flex;
			flex-direction: row;
			align-items: center;
			justify-content: space-evenly;
			flex-grow: 1;

			@media (max-width: 768px) {
				flex-direction: column; // Stack options vertically on smaller screens
				align-items: flex-start; // Align items to the left
			}
		}

		&__option {
			display: flex;
			flex-direction: column;
			align-items: center;
			justify-content: center;

			@media (max-width: 768px) {
				flex-direction: row-reverse;
			}
		}
	}
}
</style>
