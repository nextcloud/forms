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
		:infoMessage="hasError ? undefined : (restrictionHint ?? undefined)"
		v-on="commonListeners">
		<div class="question__content">
			<input
				ref="input"
				:aria-labelledby="readOnly ? titleId : undefined"
				:aria-describedby="describedBy"
				:aria-errormessage="hasError ? errorId : undefined"
				:aria-invalid="hasError ? 'true' : undefined"
				:placeholder="submissionInputPlaceholder"
				:disabled="!readOnly"
				:name="name || undefined"
				:required="isRequired"
				:value="inputValue"
				class="question__input"
				dir="auto"
				:minlength="extraSettings.lengthMin || 1"
				:min="hasNumberRange ? extraSettings.numberMin : undefined"
				:max="hasNumberRange ? extraSettings.numberMax : undefined"
				:type="validationObject.inputType"
				:step="validationObject.inputType === 'number' ? 'any' : undefined"
				@invalid.prevent="validate"
				@input="onInput"
				@compositionend="onInput" />
			<NcActions
				v-if="!readOnly"
				:id="validationTypeMenuId"
				v-model:open="isValidationTypeMenuOpen"
				:aria-label="
					t('forms', 'Input types (currently: {type})', {
						type: validationObject.label,
					})
				"
				:container="`#${validationTypeMenuId}`"
				class="validation-type-menu__toggle"
				variant="tertiary-no-background">
				<template #icon>
					<NcIconSvgWrapper :svg="validationObject.icon" />
				</template>
				<template v-if="!isNumberRuleMenuOpen">
					<NcActionRadio
						v-for="(
							validationTypeObject, validationTypeName
						) in validationTypes"
						:key="validationTypeName"
						:modelValue="validationType"
						:name="`${id}_validationMenu`"
						:value="validationTypeName"
						@update:modelValue="
							onChangeValidationType(validationTypeName)
						">
						{{ validationTypeObject.label }}
					</NcActionRadio>
				</template>
				<NcActionInput
					v-if="validationType === 'regex'"
					ref="regexInput"
					:label="t('forms', 'Regular expression for input validation')"
					:modelValue="validationRegex"
					@input="onInputRegex"
					@submit="onSubmitRegex">
					<template #icon>
						<NcIconSvgWrapper :svg="IconRegex" />
					</template>
					/^[a-z]{3}$/i
					<!-- ^ Some example RegExp for the placeholder text -->
				</NcActionInput>
				<template v-if="validationType === 'text'">
					<NcActionSeparator />
					<NcActionCheckbox
						:modelValue="!!extraSettings.lengthMin"
						@update:modelValue="
							(checked) =>
								onLimitChange('lengthMin', checked ? 1 : null, true)
						">
						{{ t('forms', 'Require a minimum length') }}
					</NcActionCheckbox>
					<NcActionInput
						v-if="extraSettings.lengthMin"
						type="number"
						:label="t('forms', 'Minimum characters')"
						:labelOutside="false"
						:showTrailingButton="false"
						:modelValue="extraSettings.lengthMin"
						v-bind="limitFieldState('lengthMin')"
						@update:modelValue="
							(value) => onLimitChange('lengthMin', value, true)
						" />
					<NcActionCheckbox
						:modelValue="!!extraSettings.lengthMax"
						@update:modelValue="
							(checked) =>
								onLimitChange(
									'lengthMax',
									checked ? answerLengthMax : null,
									true,
								)
						">
						{{ t('forms', 'Limit the maximum length') }}
					</NcActionCheckbox>
					<NcActionInput
						v-if="extraSettings.lengthMax"
						type="number"
						:label="t('forms', 'Maximum characters')"
						:labelOutside="false"
						:showTrailingButton="false"
						:modelValue="extraSettings.lengthMax"
						v-bind="limitFieldState('lengthMax')"
						@update:modelValue="
							(value) => onLimitChange('lengthMax', value, true)
						" />
					<NcActionInput
						:label="t('forms', 'Must contain')"
						:labelOutside="false"
						:showTrailingButton="false"
						:maxlength="answerLengthMax"
						:modelValue="extraSettings.textContains ?? ''"
						@update:modelValue="
							(value) => onChangeTextRule('textContains', value)
						" />
					<NcActionInput
						:label="t('forms', 'Must not contain')"
						:labelOutside="false"
						:showTrailingButton="false"
						:maxlength="answerLengthMax"
						:modelValue="extraSettings.textNotContains ?? ''"
						@update:modelValue="
							(value) => onChangeTextRule('textNotContains', value)
						" />
				</template>
				<template
					v-if="validationType === 'number' && !isNumberRuleMenuOpen">
					<NcActionSeparator />
					<NcActionButton
						key="number-rule"
						isMenu
						:name="t('forms', 'Number rule')"
						@click="isNumberRuleMenuOpen = true">
						{{ numberRules[currentNumberRule] }}
					</NcActionButton>
				</template>
				<template v-if="validationType === 'number' && isNumberRuleMenuOpen">
					<NcActionButton
						key="number-rule-back"
						:aria-label="t('forms', 'Number rule, back to input types')"
						@click="isNumberRuleMenuOpen = false">
						<template #icon>
							<NcIconSvgWrapper :svg="IconChevronLeft" />
						</template>
						{{ t('forms', 'Number rule') }}
					</NcActionButton>
					<NcActionSeparator />
					<NcActionRadio
						v-for="(label, rule) in numberRules"
						:key="rule"
						:modelValue="currentNumberRule"
						:name="`${id}_numberRule`"
						:value="rule"
						@update:modelValue="onChangeNumberRule(rule)">
						{{ label }}
					</NcActionRadio>
					<template
						v-if="
							currentNumberRule === 'between'
							|| currentNumberRule === 'notBetween'
						">
						<NcActionInput
							type="number"
							step="any"
							:label="t('forms', 'Lowest number')"
							:labelOutside="false"
							:showTrailingButton="false"
							:modelValue="extraSettings.numberMin"
							v-bind="limitFieldState('numberMin')"
							@update:modelValue="
								(value) => onLimitChange('numberMin', value, false)
							" />
						<NcActionInput
							type="number"
							step="any"
							:label="t('forms', 'Highest number')"
							:labelOutside="false"
							:showTrailingButton="false"
							:modelValue="extraSettings.numberMax"
							v-bind="limitFieldState('numberMax')"
							@update:modelValue="
								(value) => onLimitChange('numberMax', value, false)
							" />
					</template>
					<NcActionInput
						v-else-if="currentNumberRule !== 'any'"
						type="number"
						step="any"
						:label="t('forms', 'Number')"
						:labelOutside="false"
						:showTrailingButton="false"
						:modelValue="
							extraSettings.numberMin ?? extraSettings.numberMax
						"
						@update:modelValue="onChangeNumberValue" />
					<NcActionCheckbox
						:modelValue="!!extraSettings.numberInteger"
						@update:modelValue="
							(checked) =>
								onExtraSettingsChange({
									numberInteger: checked || undefined,
								})
						">
						{{ t('forms', 'Whole numbers only') }}
					</NcActionCheckbox>
				</template>
			</NcActions>
			<p
				v-if="readOnly && hasLengthLimit"
				class="question__counter"
				aria-hidden="true">
				{{ lengthCounter }}
			</p>
			<p
				v-if="readOnly && hasLengthLimit"
				class="hidden-visually"
				aria-live="polite">
				{{ lengthLimitStatus }}
			</p>
		</div>
		<template #insert>
			<slot name="insert" />
		</template>
	</Question>
</template>

<script lang="ts">
import type {
	AnswerLimitKey,
	NumberRestriction,
	RestrictionSettings,
} from '../../composables/useRestrictions.ts'

import IconChevronLeft from '@material-symbols/svg-400/outlined/chevron_left.svg?raw'
import IconRegex from '@material-symbols/svg-400/outlined/regular_expression.svg?raw'
import { t } from '@nextcloud/l10n'
import debounce from 'debounce'
import { computed, defineComponent, onDeactivated, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcActionRadio from '@nextcloud/vue/components/NcActionRadio'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import Question from './Question.vue'
import {
	QUESTION_EMITS,
	QUESTION_PROPS,
	useQuestion,
} from '../../composables/useQuestion.ts'
import {
	numberRestriction,
	numberRestrictionSettings,
	useRestrictions,
} from '../../composables/useRestrictions.ts'
import { INPUT_DEBOUNCE_MS } from '../../models/Constants.ts'
import validationTypes from '../../models/ValidationTypes.ts'
import { splitRegex, validateExpression } from '../../utils/RegularExpression.ts'

type QuestionShortExtraSettings = RestrictionSettings & {
	validationRegex?: string
	validationType?: string
}

export default defineComponent({
	name: 'QuestionShort',

	components: {
		NcIconSvgWrapper,
		NcActions,
		NcActionButton,
		NcActionCheckbox,
		NcActionInput,
		NcActionRadio,
		NcActionSeparator,
		Question,
	},

	props: QUESTION_PROPS,
	emits: [...QUESTION_EMITS, 'update:values'],

	setup(props, { emit }) {
		const rootElement = ref<{ $el?: HTMLElement } | null>(null)
		const input = ref<HTMLInputElement | null>(null)
		const regexInput = ref<{
			$el: {
				querySelector: (selector: string) => HTMLInputElement | null
			}
		} | null>(null)
		const isValidationTypeMenuOpen = ref(false)
		const isNumberRuleMenuOpen = ref(false)
		watch(isValidationTypeMenuOpen, (open) => {
			if (!open) {
				isNumberRuleMenuOpen.value = false
			}
		})
		const values = computed(() => {
			return props.values as Array<
				string | number | readonly string[] | null | undefined
			>
		})
		const extraSettings = computed(() => {
			return (
				(props.extraSettings as QuestionShortExtraSettings | undefined) ?? {}
			)
		})
		const answer = computed(() => String(values.value[0] ?? ''))
		const answerLengthMax = (props.maxStringLengths as Record<string, number>)
			.answerText
		const restrictions = useRestrictions(extraSettings, answer, answerLengthMax)
		const question = useQuestion(props, {
			emit,
			infoMessage: restrictions.restrictionHint,
			rootElement,
		})
		const onLimitChange = (
			key: AnswerLimitKey,
			input: number | string | null,
			integer: boolean,
		): void =>
			restrictions.saveLimit(
				key,
				input,
				integer,
				question.onExtraSettingsChange,
			)

		/**
		 * Name of the current validation type, fallsback to 'text'
		 */
		const validationType = computed(() => {
			return extraSettings.value.validationType || 'text'
		})

		/**
		 * Current user input validation type
		 */
		const validationObject = computed(
			() => validationTypes[validationType.value],
		)

		/**
		 * Id of the validation type menu
		 */
		const validationTypeMenuId = computed(
			() => 'q' + props.index + '__validation_menu',
		)

		/**
		 * The regular expression
		 */
		const validationRegex = computed(() => {
			return extraSettings.value.validationRegex || ''
		})

		const submissionInputPlaceholder = computed(() => {
			if (!props.readOnly) {
				return (
					validationObject.value.createPlaceholder
					|| props.answerType.createPlaceholder
				)
			}
			return (
				validationObject.value.submitPlaceholder
				|| props.answerType.submitPlaceholder
			)
		})

		const inputValue = computed(() => {
			return (values.value[0] ?? null) as
				string | number | readonly string[] | null | undefined
		})

		const validate = async (): Promise<boolean> => {
			const field = input.value
			if (!field) {
				return true
			}
			const value = field.value

			// Clear the previous custom error before checking native validity.
			field.setCustomValidity('')

			if (props.isRequired && field.validity.valueMissing) {
				question.errorMessage.value = t(
					'forms',
					'You must answer this question',
				)
				return false
			}

			const restrictionError = restrictions.restrictionError(value)
			if (restrictionError) {
				field.setCustomValidity(restrictionError)
				question.errorMessage.value = restrictionError
				return false
			}

			const isCustomValid =
				!value
				|| validationObject.value.validate(
					value,
					splitRegex(validationRegex.value),
				)

			if (!field.validity.valid || !isCustomValid) {
				field.setCustomValidity(validationObject.value.errorMessage)
				question.errorMessage.value = validationObject.value.errorMessage
				return false
			}

			question.errorMessage.value = null
			return true
		}

		const debounceValidate = debounce(async () => {
			await validate()
		}, INPUT_DEBOUNCE_MS)
		onDeactivated(() => {
			debounceValidate.clear()
			input.value?.setCustomValidity('')
		})

		let composedFrom: string | null = null
		const onInput = (event: Event): void => {
			const field = input.value
			if (!field) {
				return
			}
			field.setCustomValidity('')
			if ((event as InputEvent).isComposing) {
				composedFrom ??= answer.value
			} else {
				restrictions.fitLength(field, composedFrom ?? answer.value)
				composedFrom = null
			}
			emit('update:values', [field.value])
			void debounceValidate()
		}

		/**
		 * Change input type
		 *
		 * @param validationType new input type
		 */
		const onChangeValidationType = (validationType: string): void => {
			const noLimits = {
				lengthMax: undefined,
				lengthMin: undefined,
				numberExclude: undefined,
				numberInteger: undefined,
				numberMax: undefined,
				numberMin: undefined,
				textContains: undefined,
				textNotContains: undefined,
			}
			if (validationType === 'regex') {
				// Make sure to also submit a regex (even if empty)
				question.onExtraSettingsChange({
					...noLimits,
					validationType,
					validationRegex: validationRegex.value,
				})
			} else {
				// For all other types except regex we close the menu (for regex we keep it open to allow entering a regex)
				isValidationTypeMenuOpen.value = false
				question.onExtraSettingsChange({
					...noLimits,
					validationType:
						validationType === 'text' ? undefined : validationType,
				})
			}
		}

		const numberRules: Record<NumberRestriction, string> = {
			any: t('forms', 'Any number'),
			between: t('forms', 'Between'),
			notBetween: t('forms', 'Not between'),
			greaterThan: t('forms', 'Greater than'),
			atLeast: t('forms', 'At least'),
			lessThan: t('forms', 'Less than'),
			atMost: t('forms', 'At most'),
			equal: t('forms', 'Equal to'),
			notEqual: t('forms', 'Not equal to'),
		}

		const currentNumberRule = computed(() =>
			numberRestriction(extraSettings.value),
		)

		const hasNumberRange = computed(
			() =>
				validationType.value === 'number'
				&& !extraSettings.value.numberExclude,
		)

		/**
		 * Change the number rule, keeping the current numbers where possible
		 *
		 * @param rule the new number rule
		 */
		const onChangeNumberRule = (rule: NumberRestriction): void => {
			question.onExtraSettingsChange(
				numberRestrictionSettings(rule, extraSettings.value),
			)
		}

		/**
		 * Save the number of a rule with one number, setting each bound the rule uses
		 *
		 * @param value the new number
		 */
		const onChangeNumberValue = (value: number | string | null): void => {
			const number = Number.parseFloat(String(value ?? ''))
			if (!isNaN(number)) {
				const { numberMin, numberMax } = extraSettings.value
				question.onExtraSettingsChange({
					numberMin: numberMin === undefined ? undefined : number,
					numberMax: numberMax === undefined ? undefined : number,
				})
			}
		}

		/**
		 * Save a text the answer must or must not contain, an empty text removes the rule
		 *
		 * @param key the rule to change
		 * @param value the new text
		 */
		const onChangeTextRule = (
			key: 'textContains' | 'textNotContains',
			value: number | string | null,
		): void => {
			question.onExtraSettingsChange({
				[key]: String(value ?? '') || undefined,
			})
		}

		/**
		 * Validate and save regex if valid
		 *
		 * Ensures the regex is enclosed with delimters, as required for PCRE,
		 * and regex is only using modifiers supported by JS *and* PHP
		 *
		 * @param event input event
		 * @return true if the regex is valid
		 */
		const onInputRegex = (event: InputEvent | SubmitEvent): boolean => {
			if ('isComposing' in event && event.isComposing) {
				return false
			}

			const regexField = regexInput.value?.$el.querySelector('input')
			if (!regexField) {
				return false
			}
			const validationRegex = regexField.value

			// remove potential previous validity
			regexField.setCustomValidity('')

			if (!validateExpression(validationRegex)) {
				regexField.setCustomValidity(
					t('forms', 'Invalid regular expression'),
				)
				return false
			}

			question.onExtraSettingsChange({ validationRegex })
			return true
		}

		/**
		 * Same as `onInputRegex` but for convinience also closes the menu
		 *
		 * @param event regex submit event
		 */
		const onSubmitRegex = (event: SubmitEvent): void => {
			if (onInputRegex(event)) {
				isValidationTypeMenuOpen.value = false
			}
		}

		return {
			...question,
			...restrictions,
			answerLengthMax,
			onLimitChange,
			extraSettings,
			rootElement,
			IconChevronLeft,
			IconRegex,
			t,
			isNumberRuleMenuOpen,
			validationTypes,
			isValidationTypeMenuOpen,
			submissionInputPlaceholder,
			validationObject,
			validationType,
			validationTypeMenuId,
			validationRegex,
			inputValue,
			input,
			regexInput,
			validate,
			onInput,
			onChangeValidationType,
			currentNumberRule,
			hasNumberRange,
			numberRules,
			onChangeNumberRule,
			onChangeNumberValue,
			onChangeTextRule,
			onInputRegex,
			onSubmitRegex,
		}
	},
})
</script>

<style lang="scss" scoped>
.question__counter {
	color: var(--color-text-maxcontrast);
	text-align: end;
}

.question__input {
	width: 100%;
	min-height: var(--default-clickable-area);

	&:disabled {
		width: calc(100% - var(--default-clickable-area)) !important;
		margin-inline-start: -12px;
	}
}

.validation-type-menu__toggle {
	position: relative;
	inset-inline-end: calc(4px + var(--default-clickable-area));
	inset-block-start: 4px;
}

:deep(input:invalid) {
	// nextcloud/server#36548
	border-color: var(--color-error) !important;
}
</style>
