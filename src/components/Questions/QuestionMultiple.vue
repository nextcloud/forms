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
		:contentValid="contentValid"
		:shiftDragHandle="shiftDragHandle"
		:errorMessage="errorMessage"
		:infoMessage="infoMessage"
		v-on="commonListeners">
		<template #actions>
			<NcActionCheckbox
				:modelValue="extraSettings?.shuffleOptions"
				@update:modelValue="onShuffleOptionsChange">
				{{ t('forms', 'Shuffle options') }}
			</NcActionCheckbox>
			<NcActionCheckbox
				:modelValue="allowOtherAnswer"
				@update:modelValue="onAllowOtherAnswerChange">
				{{ t('forms', 'Add "other"') }}
			</NcActionCheckbox>
			<NcActionCheckbox
				v-if="allowOtherAnswer"
				:modelValue="showRestrictions"
				@update:modelValue="
					(shown) => toggleRestrictions(shown, onExtraSettingsChange)
				">
				{{ t('forms', 'Restrict "Other" answer') }}
			</NcActionCheckbox>

			<!-- For multiple (checkbox) options allow to limit the answers -->
			<template v-if="!isUnique">
				<!-- Allow setting a minimum of options to be checked -->
				<NcActionCheckbox
					:modelValue="!!extraSettings.optionsLimitMin"
					@update:modelValue="
						(checked) => onLimitOptionsMin(checked ? 1 : null)
					">
					{{ t('forms', 'Require a minimum of options to be checked') }}
				</NcActionCheckbox>
				<NcActionInput
					v-if="extraSettings.optionsLimitMin"
					type="number"
					:label="t('forms', 'Minimum options to be checked')"
					:labelOutside="false"
					:showTrailingButton="false"
					:modelValue="extraSettings.optionsLimitMin"
					@update:modelValue="onLimitOptionsMin" />

				<!-- Allow setting a maximum -->
				<NcActionCheckbox
					:modelValue="!!extraSettings.optionsLimitMax"
					@update:modelValue="
						(checked) =>
							onLimitOptionsMax(checked ? choices.length || 1 : null)
					">
					{{ t('forms', 'Require a maximum of options to be checked') }}
				</NcActionCheckbox>
				<NcActionInput
					v-if="extraSettings.optionsLimitMax"
					type="number"
					:label="t('forms', 'Maximum options to be checked')"
					:labelOutside="false"
					:showTrailingButton="false"
					:modelValue="extraSettings.optionsLimitMax"
					@update:modelValue="onLimitOptionsMax" />
			</template>
			<NcActionButton closeAfterClick @click="isOptionDialogShown = true">
				<template #icon>
					<NcIconSvgWrapper :svg="IconContentPaste" />
				</template>
				{{ t('forms', 'Add multiple options') }}
			</NcActionButton>
		</template>
		<template v-if="readOnly">
			<fieldset
				:name="name || undefined"
				:aria-labelledby="titleId"
				:aria-describedby="describedBy">
				<NcCheckboxRadioSwitch
					v-for="answer in choices"
					:key="answer.id"
					:disabled="fixedAnswer"
					:aria-describedby="
						hasError && !otherAnswerInvalid
							? errorId
							: hasInfo
								? infoId
								: undefined
					"
					:aria-errormessage="
						hasError && !otherAnswerInvalid ? errorId : undefined
					"
					:aria-invalid="
						hasError && !otherAnswerInvalid ? 'true' : undefined
					"
					:modelValue="questionValues"
					:value="answer.id.toString()"
					:name="`${id}-answer`"
					:type="isUnique ? 'radio' : 'checkbox'"
					:required="checkRequired"
					@invalid.prevent="validate"
					@update:modelValue="onChange">
					{{ answer.text }}
					<img
						v-if="answer.media?.url && answer.media.type === 'image'"
						:src="
							toMediaSrc(answer.media.url, 'image', { x: 640, y: 400 })
						"
						:alt="answer.media.alt || ''"
						class="question__option-image"
						referrerpolicy="no-referrer"
						loading="lazy"
						@error="
							($event.target as HTMLImageElement).style.display =
								'none'
						" />
				</NcCheckboxRadioSwitch>
				<div v-if="allowOtherAnswer" class="question__other-answer">
					<NcCheckboxRadioSwitch
						:disabled="fixedAnswer"
						:modelValue="questionValues"
						:aria-describedby="
							hasError && !otherAnswerInvalid ? errorId : undefined
						"
						:aria-errormessage="
							hasError && !otherAnswerInvalid ? errorId : undefined
						"
						:aria-invalid="
							hasError && !otherAnswerInvalid ? 'true' : undefined
						"
						:value="otherAnswer ?? QUESTION_EXTRASETTINGS_OTHER_PREFIX"
						:name="`${id}-answer`"
						:type="isUnique ? 'radio' : 'checkbox'"
						:required="checkRequired"
						class="question__label"
						@invalid.prevent="validate"
						@update:modelValue="onChangeOther">
						{{ t('forms', 'Other:') }}
					</NcCheckboxRadioSwitch>
					<div class="question__other-input">
						<NcInputField
							ref="otherInput"
							class="question__input"
							:label="fixedAnswer ? undefined : placeholderOtherAnswer"
							:labelOutside="fixedAnswer"
							:aria-label="
								fixedAnswer ? t('forms', 'Other:') : undefined
							"
							:readonly="fixedAnswer"
							:required="otherAnswer !== undefined"
							:aria-describedby="otherInputDescribedBy"
							:aria-errormessage="
								otherAnswerInvalid ? errorId : undefined
							"
							:aria-invalid="otherAnswerInvalid ? 'true' : undefined"
							:modelValue="cachedOtherAnswerText"
							@invalid.prevent="validate"
							@update:modelValue="onOtherAnswerTextChange"
							@compositionstart="onOtherCompositionStart"
							@compositionend="onOtherCompositionEnd" />
						<p
							v-if="restrictionHint && !fixedAnswer"
							:id="`${id}-other-hint`"
							class="question__other-hint">
							{{ restrictionHint }}
						</p>
						<p
							v-if="hasLengthLimit && !fixedAnswer"
							class="question__counter"
							aria-hidden="true">
							{{ lengthCounter }}
						</p>
						<p
							v-if="hasLengthLimit && !fixedAnswer"
							class="hidden-visually"
							aria-live="polite">
							{{ lengthLimitStatus }}
						</p>
					</div>
				</div>
			</fieldset>
		</template>

		<template v-else>
			<div v-if="isLoading">
				<NcLoadingIcon :size="64" />
			</div>
			<Draggable
				v-else
				v-model="choices"
				class="question__content"
				:animation="300"
				direction="vertical"
				handle=".option__drag-handle"
				invertSwap
				target=".sort-target"
				@update="dirtyOptionsType = 'choice'"
				@start="onDragStart"
				@end="onDragEnd">
				<TransitionGroup
					tag="ul"
					:name="isDragging ? undefined : 'options-list-transition'"
					class="sort-target">
					<AnswerInput
						v-for="(answer, index) in choices"
						:key="answer.local ? 'option-local' : answer.id"
						ref="input"
						:answer="answer"
						:formId="formId"
						:index="index"
						:takenNames="optionNames"
						:isUnique="isUnique"
						allowMedia
						:maxIndex="options.length - 1"
						:maxOptionLength="maxStringLengths.optionText"
						optionType="choice"
						@createAnswer="onCreateAnswer"
						@update:answer="updateAnswer"
						@delete="deleteOption"
						@focusNext="focusNextInput"
						@moveUp="onOptionMoveUp(index, OptionType.Choice)"
						@moveDown="onOptionMoveDown(index, OptionType.Choice)"
						@tabbedOut="checkValidOption">
						<template v-if="jumps.showTargets && !answer.local" #default>
							<JumpTargetSelect
								:modelValue="
									jumps.getTarget({ option: answer.correlationId })
								"
								:options="jumps.targetOptions"
								:ariaLabelCombobox="
									jumps.getTargetLabel(answer.text)
								"
								@update:modelValue="
									jumps.setTarget(
										{ option: answer.correlationId },
										$event,
									)
								" />
						</template>
					</AnswerInput>
				</TransitionGroup>
			</Draggable>
			<div
				v-if="allowOtherAnswer"
				key="option-add-other"
				class="question__item question__item--other"
				:class="{ 'question__item--with-target': jumps.showTargets }">
				<NcIconSvgWrapper
					:svg="pseudoIcon"
					inline
					class="question__item__pseudoInput" />
				<input
					:placeholder="t('forms', 'Other')"
					:aria-label="t('forms', 'Other')"
					class="question__input"
					:disabled="!readOnly"
					:maxlength="maxStringLengths.optionText"
					minlength="1"
					type="text"
					:readonly="!readOnly" />
				<JumpTargetSelect
					v-if="jumps.showTargets"
					:modelValue="jumps.getTarget({ other: true })"
					:options="jumps.targetOptions"
					:ariaLabelCombobox="jumps.getTargetLabel(t('forms', 'Other'))"
					@update:modelValue="jumps.setTarget({ other: true }, $event)" />
			</div>
		</template>

		<!-- Add multiple options modal -->
		<OptionInputDialog
			v-model:open="isOptionDialogShown"
			@multipleAnswers="handleMultipleOptions" />
		<AnswerRestrictions
			v-if="!readOnly && allowOtherAnswer && showRestrictions"
			:kinds="['length']"
			:extraSettings="extraSettings"
			:answerLengthMax="answerLengthMax"
			:legend="otherRestrictionsLegend"
			@change="onExtraSettingsChange" />
		<template #insert>
			<slot name="insert" />
		</template>
	</Question>
</template>

<script lang="ts">
import type { FormsOption } from '../../types/Entities.d.ts'
import type { RestrictionSettings } from '../../utils/Restrictions.ts'

import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import {
	computed,
	defineComponent,
	nextTick,
	onDeactivated,
	onMounted,
	ref,
	watch,
} from 'vue'
import { VueDraggable as Draggable } from 'vue-draggable-plus'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcInputField from '@nextcloud/vue/components/NcInputField'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import OptionInputDialog from '../OptionInputDialog.vue'
import AnswerInput from './AnswerInput.vue'
import AnswerRestrictions from './AnswerRestrictions.vue'
import JumpTargetSelect from './JumpTargetSelect.vue'
import Question from './Question.vue'
import IconCheckboxBlankOutline from '../../../img/symbols/check_box_outline_blank.svg?raw'
import IconContentPaste from '../../../img/symbols/content_paste.svg?raw'
import IconRadioboxBlank from '../../../img/symbols/radio_button_unchecked.svg?raw'
import {
	QUESTION_EMITS,
	QUESTION_PROPS,
	useQuestion,
} from '../../composables/useQuestion.ts'
import {
	QUESTION_MULTIPLE_EMITS,
	useQuestionMultiple,
} from '../../composables/useQuestionMultiple.ts'
import { useRestrictions } from '../../composables/useRestrictions.ts'
import {
	OptionType,
	QUESTION_EXTRASETTINGS_OTHER_PREFIX,
} from '../../models/Constants.ts'
import { toMediaSrc } from '../../utils/MediaSrc.ts'

type QuestionMultipleExtraSettings = RestrictionSettings & {
	allowOtherAnswer?: boolean
	optionsLimitMax?: number
	optionsLimitMin?: number
	shuffleOptions?: boolean
}

export default defineComponent({
	name: 'QuestionMultiple',

	components: {
		AnswerInput,
		AnswerRestrictions,
		Draggable,
		JumpTargetSelect,
		NcIconSvgWrapper,
		NcActionButton,
		NcActionCheckbox,
		NcActionInput,
		NcCheckboxRadioSwitch,
		NcInputField,
		NcLoadingIcon,
		OptionInputDialog,
		Question,
	},

	props: QUESTION_PROPS,
	emits: [
		...QUESTION_EMITS,
		...QUESTION_MULTIPLE_EMITS,
		'update:values',
		'update:isRequired',
	],

	setup(props, { emit }) {
		const rootElement = ref<{ $el?: HTMLElement } | null>(null)
		const input = ref<
			Array<{
				focus?: () => void
				$props?: { optionType?: string; index?: number }
			} | null>
		>([])
		const isLoading = ref(false)
		const questionMultiple = useQuestionMultiple(props, {
			emit,
			input,
			isLoading,
		})
		/**
		 * This is used to cache the "other" answer, meaning if the user:
		 * checks "other" types text, unchecks "other" and then re-check "other" the typed text is preserved
		 */
		const cachedOtherAnswerText = ref('')
		const otherAnswerInvalid = ref(false)
		let otherComposing = false
		let otherComposedFrom: string | null = null
		const isDragging = ref(false)
		const isOptionDialogShown = ref(false)

		const isUnique = computed(() => props.answerType?.unique === true)
		const values = computed(() => props.values as string[])
		const extraSettings = computed<QuestionMultipleExtraSettings>(() => {
			return (
				(props.extraSettings as QuestionMultipleExtraSettings | undefined)
				?? {}
			)
		})
		const answerLengthMax = (props.maxStringLengths as Record<string, number>)
			.answerText
		const restrictions = useRestrictions(
			extraSettings,
			cachedOtherAnswerText,
			answerLengthMax,
		)
		const otherInput = ref<{ $el: HTMLElement } | null>(null)

		const shiftDragHandle = computed(() => {
			return (
				!props.readOnly
				&& props.options?.length !== 0
				&& !questionMultiple.isLastEmpty.value
			)
		})

		const pseudoIcon = computed(() => {
			return isUnique.value ? IconRadioboxBlank : IconCheckboxBlankOutline
		})

		const placeholderOtherAnswer = computed(() => {
			if (props.readOnly) {
				return props.answerType?.submitPlaceholder
			}
			return props.answerType?.createPlaceholder
		})

		const questionValues = computed<string | string[] | undefined>(() => {
			return isUnique.value ? values.value?.[0] : values.value
		})

		const allowOtherAnswer = computed(() => {
			return extraSettings.value.allowOtherAnswer ?? false
		})

		/**
		 * The full "other" answer including prefix, undefined if no "other answer"
		 */
		const otherAnswer = computed<string | undefined>(() => {
			return values.value.find((v) =>
				v.startsWith(QUESTION_EXTRASETTINGS_OTHER_PREFIX),
			)
		})

		const choices = computed<FormsOption[]>({
			get() {
				return questionMultiple.sortOptionsOfType(
					props.options,
					OptionType.Choice,
				)
			},

			set(value: FormsOption[]) {
				questionMultiple.updateOptionsOrder(value, OptionType.Choice)
			},
		})

		const availableOptions = computed(() => {
			return (
				choices.value.filter(({ text }) => text.trim() !== '').length
				+ (allowOtherAnswer.value ? 1 : 0)
			)
		})

		const infoMessage = computed<string | null>(() => {
			const min = extraSettings.value.optionsLimitMin ?? 0
			const max = extraSettings.value.optionsLimitMax ?? 0

			if (props.fixedAnswer || (!min && !max)) {
				return null
			}

			if (min && max) {
				if (min === max) {
					return n(
						'forms',
						'Choose exactly one option',
						'Choose exactly %n options',
						min,
					)
				}

				return t('forms', 'Choose between {min} and {max} options', {
					min,
					max,
				})
			}

			if (min) {
				return n(
					'forms',
					'Choose at least one option',
					'Choose at least %n options',
					min,
				)
			}

			return n(
				'forms',
				'Choose at most one option',
				'Choose at most %n options',
				max,
			)
		})
		const question = useQuestion(props, { emit, infoMessage, rootElement })
		const otherInputDescribedBy = computed(
			() =>
				[
					restrictions.restrictionHint.value
					&& !otherAnswerInvalid.value
					&& !props.fixedAnswer
						? `${props.id}-other-hint`
						: '',
					otherAnswerInvalid.value ? question.errorId.value : '',
				]
					.filter(Boolean)
					.join(' ') || undefined,
		)

		/**
		 * Is the provided answer required ?
		 * This is needed for checkboxes as html5
		 * doesn't allow to require at least ONE checked.
		 * So we require the one that are checked or all
		 * if none are checked yet.
		 *
		 * @return
		 */
		const checkRequired = computed(() => {
			// false, if question not required
			if (!props.isRequired) {
				return false
			}

			// true for Radiobuttons
			if (isUnique.value) {
				return true
			}

			// For checkboxes, only required if no other is checked
			return questionMultiple.areNoneChecked.value
		})

		/**
		 * Resets the local "other" answer text to the one from the options if available
		 */
		const resetOtherAnswerText = (): void => {
			if (otherAnswer.value) {
				// make sure to use cached value if empty value is passed
				cachedOtherAnswerText.value =
					otherAnswer.value.slice(
						QUESTION_EXTRASETTINGS_OTHER_PREFIX.length,
					) || cachedOtherAnswerText.value
			}
		}

		const otherRestrictionsLegend = t(
			'forms',
			'Restrictions of the "Other" answer',
		)

		/**
		 * The input element of the "Other" text field once it is rendered
		 */
		const otherField = (): HTMLInputElement | null | undefined =>
			otherInput.value?.$el?.querySelector('input')

		/**
		 * Keep the field's custom validity in line with the restriction state
		 * of the current text, so native validation catches a text outside the
		 * length limits on submit even when it was restored instead of typed
		 */
		const syncOtherValidity = (): void => {
			const field = otherField()
			if (!field) {
				return
			}
			if (otherAnswer.value === undefined) {
				field.setCustomValidity('')
				return
			}
			field.setCustomValidity(
				restrictions.restrictionError(cachedOtherAnswerText.value) ?? '',
			)
		}

		const validate = async (): Promise<boolean> => {
			const field = otherField()
			otherAnswerInvalid.value = false
			if (props.isRequired && questionMultiple.areNoneChecked.value) {
				question.errorMessage.value = t(
					'forms',
					'You must answer this question',
				)
				return false
			}

			if (!isUnique.value) {
				// Validate limits
				const max = extraSettings.value.optionsLimitMax ?? 0
				const min = extraSettings.value.optionsLimitMin ?? 0
				if (max && values.value.length > max) {
					question.errorMessage.value = n(
						'forms',
						'You must choose at most one option',
						'You must choose at most %n options',
						max,
					)
					return false
				}
				if (min && values.value.length < min) {
					question.errorMessage.value = n(
						'forms',
						'You must choose at least one option',
						'You must choose at least %n options',
						min,
					)
					return false
				}
			}

			if (otherAnswer.value !== undefined) {
				if (cachedOtherAnswerText.value === '') {
					// The browser bubble of the required empty field is suppressed
					// by the invalid handler, so the empty text needs an error here
					const emptyError = t('forms', 'Please enter a text for "Other"')
					otherAnswerInvalid.value = true
					field?.setCustomValidity(emptyError)
					question.errorMessage.value = emptyError
					return false
				}
				const restrictionError = restrictions.restrictionError(
					cachedOtherAnswerText.value,
				)
				if (restrictionError) {
					otherAnswerInvalid.value = true
					field?.setCustomValidity(restrictionError)
					question.errorMessage.value = restrictionError
					return false
				}
			}

			otherAnswerInvalid.value = false
			question.errorMessage.value = null
			return true
		}

		const onDragStart = (): void => {
			isDragging.value = true
		}

		const onDragEnd = (): void => {
			nextTick(() => {
				isDragging.value = false
			})
		}

		const onChange = (value: string | string[]): void => {
			const normalizedValue = Array.isArray(value) ? value : [value]
			emit(
				'update:values',
				isUnique.value ? normalizedValue.slice(0, 1) : normalizedValue,
			)
		}

		/**
		 * Handle toggling the "other"-answer checkbox / radio switch
		 *
		 * @param value The new value of the answer(s)
		 */
		const onChangeOther = (value: string | string[]): void => {
			const normalizedValue = Array.isArray(value) ? value : [value]
			const pureValue = normalizedValue.filter(
				(v) => !v.startsWith(QUESTION_EXTRASETTINGS_OTHER_PREFIX),
			)

			if (normalizedValue.length > pureValue.length) {
				// make sure to add the cached text on re-enable
				onChange([
					...pureValue,
					`${QUESTION_EXTRASETTINGS_OTHER_PREFIX}${cachedOtherAnswerText.value}`,
				])
			} else {
				onChange(normalizedValue)
			}
		}

		/**
		 * Updating the maximum number
		 *
		 * @param max Maximum options
		 */
		const onLimitOptionsMax = (max: number | string | null): void => {
			const parsedMax =
				max === null ? null : Number.parseInt(max.toString(), 10)
			if (isUnique.value || max === null) {
				// For unique (radio) options we cannot set limits, also if null is passed then we need to remove the limit
				question.onExtraSettingsChange({ optionsLimitMax: undefined })
			} else if (parsedMax) {
				if (parsedMax > availableOptions.value) {
					showError(
						t(
							'forms',
							'Upper options limit must not exceed the number of available options',
						),
					)
					question.onExtraSettingsChange({
						optionsLimitMax: availableOptions.value || undefined,
					})
					return
				}

				if ((extraSettings.value.optionsLimitMin ?? 0) > parsedMax) {
					showError(
						t(
							'forms',
							'Upper options limit must be greater than the lower limit',
						),
					)
					return
				}
				// If a valid number was passed, update the backend
				question.onExtraSettingsChange({ optionsLimitMax: parsedMax })
			}
		}

		/**
		 * Update the minimum of checked options
		 *
		 * @param min Minimum of checked options
		 */
		const onLimitOptionsMin = (min: number | string | null): void => {
			const parsedMin =
				min === null ? null : Number.parseInt(min.toString(), 10)
			if (isUnique.value || min === null) {
				question.onExtraSettingsChange({ optionsLimitMin: undefined })
			} else if (parsedMin) {
				if (parsedMin > availableOptions.value - 1) {
					showError(
						t(
							'forms',
							'Lower options limit must be smaller than the number of available options',
						),
					)
					question.onExtraSettingsChange({
						optionsLimitMin: availableOptions.value - 1 || undefined,
					})
					return
				}

				if (
					extraSettings.value.optionsLimitMax
					&& parsedMin > extraSettings.value.optionsLimitMax
				) {
					showError(
						t(
							'forms',
							'Lower options limit must be smaller than the upper limit',
						),
					)
					return
				}
				question.onExtraSettingsChange({ optionsLimitMin: parsedMin })
				if (parsedMin > 0) {
					emit('update:isRequired', true)
				}
			}
		}

		/**
		 * Update status extra setting allowOtherAnswer and save on DB
		 *
		 * @param allowOtherAnswerValue show/hide field for other answer
		 */
		const onAllowOtherAnswerChange = (allowOtherAnswerValue: boolean): void => {
			question.onExtraSettingsChange({
				allowOtherAnswer: allowOtherAnswerValue,
			})
			if (!allowOtherAnswerValue) {
				restrictions.toggleRestrictions(
					false,
					question.onExtraSettingsChange,
				)
			}
		}

		/**
		 * Handles the change event for the "Other" answer text input: cuts text
		 * typed past the maximum length, re-checks a shown length error and
		 * emits the prefixed answer in the question values
		 *
		 * @param value - The new value entered for the "Other" answer.
		 */
		const onOtherAnswerTextChange = (value: string | number): void => {
			let text = String(value)
			const field = otherField()
			if (field && !otherComposing) {
				restrictions.fitLength(field, cachedOtherAnswerText.value)
				text = field.value
			}
			cachedOtherAnswerText.value = text
			const restrictionError = restrictions.restrictionError(text)
			field?.setCustomValidity(restrictionError ?? '')
			if (otherAnswerInvalid.value) {
				otherAnswerInvalid.value = restrictionError !== null
				question.errorMessage.value = restrictionError
			}
			const prefixedValue = `${QUESTION_EXTRASETTINGS_OTHER_PREFIX}${text}`
			emit(
				'update:values',
				isUnique.value
					? [prefixedValue]
					: [
							...values.value.filter(
								(v) =>
									!v.startsWith(
										QUESTION_EXTRASETTINGS_OTHER_PREFIX,
									),
							),
							prefixedValue,
						],
			)
		}

		const onOtherCompositionStart = (): void => {
			otherComposing = true
			otherComposedFrom ??= cachedOtherAnswerText.value
		}

		/**
		 * Cut text composed with an input method once the composition ends
		 */
		const onOtherCompositionEnd = (): void => {
			otherComposing = false
			const before = otherComposedFrom ?? cachedOtherAnswerText.value
			otherComposedFrom = null
			const field = otherField()
			if (field) {
				restrictions.fitLength(field, before)
				if (field.value !== cachedOtherAnswerText.value) {
					onOtherAnswerTextChange(field.value)
				}
			}
		}

		watch(otherAnswer, () => {
			if (otherAnswer.value === undefined) {
				otherField()?.setCustomValidity('')
				if (otherAnswerInvalid.value) {
					otherAnswerInvalid.value = false
					question.errorMessage.value = null
				}
			} else {
				// the input renders after the checkbox flips, so sync once it exists
				void nextTick(() => syncOtherValidity())
			}
			// Ensure that the "other" answer is reset after toggling the checkbox
			resetOtherAnswerText()
		})

		onMounted(() => {
			// Ensure the initial "other" answer is set
			resetOtherAnswerText()
			void nextTick(() => syncOtherValidity())
		})

		onDeactivated(() => {
			otherAnswerInvalid.value = false
		})

		return {
			...question,
			...questionMultiple,
			...restrictions,
			allowOtherAnswer,
			answerLengthMax,
			availableOptions,
			cachedOtherAnswerText,
			checkRequired,
			choices,
			infoMessage,
			input,
			isDragging,
			isLoading,
			isOptionDialogShown,
			isUnique,
			extraSettings,
			IconCheckboxBlankOutline,
			IconContentPaste,
			IconRadioboxBlank,
			onAllowOtherAnswerChange,
			onChange,
			onChangeOther,
			onDragEnd,
			onDragStart,
			onLimitOptionsMax,
			onLimitOptionsMin,
			onOtherAnswerTextChange,
			onOtherCompositionStart,
			onOtherCompositionEnd,
			otherInputDescribedBy,
			OptionType,
			otherAnswerInvalid,
			otherAnswer,
			otherInput,
			otherRestrictionsLegend,
			placeholderOtherAnswer,
			pseudoIcon,
			QUESTION_EXTRASETTINGS_OTHER_PREFIX,
			questionValues,
			resetOtherAnswerText,
			rootElement,
			shiftDragHandle,
			t,
			toMediaSrc,
			validate,
		}
	},
})
</script>

<style lang="scss" scoped>
.question__content {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
}

.question__item {
	position: relative;
	display: inline-flex;
	min-height: var(--default-clickable-area);

	&__pseudoInput {
		color: var(--color-primary-element);
		margin-inline-start: 2px;
		z-index: 1;
	}

	.question__input {
		width: calc(100% - var(--default-clickable-area));
		position: relative;
		inset-inline-start: -34px;
		inset-block-start: 1px;
		margin-inline-end: 10px !important;
		padding-inline-start: 36px !important;
	}

	.question__label {
		flex: 1 1 100%;
		// Overwrite guest page core styles
		text-align: start !important;
		// Some rounding issues lead to this strange number, so label and answerInput show up a the same position, working on different browsers.
		padding-block: 6.5px 0;
		padding-inline: 30px 0;
		line-height: 22px;
		min-height: 34px;
		height: min-content;
		position: relative;

		&::before {
			box-sizing: border-box;
			// Adjust position manually for proper position to text
			position: absolute;
			inset-block-start: 10px;
			width: 16px;
			height: 16px;
			margin-inline: -30px 14px !important;
			margin-block-end: 0;
		}
	}
}

.question__item--other.question__item--with-target {
	container-type: inline-size;
	flex-wrap: wrap;
	align-items: center;
	gap: var(--default-grid-baseline);
	padding-inline-end: calc(var(--clickable-area-large) - 2px);

	.question__input {
		flex: 1 1 0;
		width: auto;
		min-width: 0;
		margin-inline-end: calc(-1 * var(--default-clickable-area)) !important;
	}
}

@container (max-width: 480px) {
	.question__item--other.question__item--with-target .question__input {
		flex-basis: 100%;
	}
}

.question__option-image {
	display: block;
	max-width: 100%;
	max-height: 200px;
	margin-block: var(--default-grid-baseline);
	border-radius: var(--border-radius);
	object-fit: contain;
}

.question__other-answer {
	display: flex;
	align-items: flex-start;
	gap: 4px 16px;
	flex-wrap: wrap;

	.question__label {
		flex-basis: content;
		margin-block-start: 8px;
	}

	.input-field__input {
		min-height: var(--default-clickable-area);
	}
}

.question__other-answer:deep() .input-field__input {
	min-height: var(--default-clickable-area);
}

.question__other-input {
	display: flex;
	flex: 1;
	flex-wrap: wrap;
	align-items: baseline;
	min-width: 260px;
	gap: 4px 8px;

	.question__input {
		flex: 1 0 100%;
		width: 100%;
		min-width: 0;
	}
}

.question__other-hint {
	flex: 1 1 auto;
	color: var(--color-text-maxcontrast);
}

.question__counter {
	flex: 0 0 auto;
	margin-inline-start: auto;
	color: var(--color-text-maxcontrast);
	text-align: end;
}

.options-list-transition-move,
.options-list-transition-enter-active,
.options-list-transition-leave-active {
	transition: all var(--animation-slow) ease;
}

.options-list-transition-enter-from,
.options-list-transition-leave-to {
	opacity: 0;
	transform: translateX(var(--default-clickable-area));
}

/* ensure leaving items are taken out of layout flow so that moving
   animations can be calculated correctly. */
.options-list-transition-leave-active {
	position: absolute;
}
</style>
