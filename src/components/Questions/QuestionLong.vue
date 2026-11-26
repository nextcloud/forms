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
		<template #actions>
			<NcActionCheckbox
				:modelValue="!!extraSettings.lengthMin"
				@update:modelValue="
					(checked) => onLimitChange('lengthMin', checked ? 1 : null, true)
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
		</template>
		<div class="question__content">
			<textarea
				ref="textarea"
				:aria-labelledby="readOnly ? titleId : undefined"
				:aria-describedby="describedBy"
				:aria-errormessage="hasError ? errorId : undefined"
				:aria-invalid="hasError ? 'true' : undefined"
				:placeholder="submissionInputPlaceholder"
				:disabled="!readOnly"
				:required="isRequired"
				:value="textareaValue"
				dir="auto"
				class="question__text"
				:minlength="extraSettings.lengthMin || 1"
				:name="name || undefined"
				@invalid.prevent="validate"
				@input="onInput"
				@compositionend="onInput"
				@keypress="autoSizeText" />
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
	RestrictionSettings,
} from '../../composables/useRestrictions.ts'

import { t } from '@nextcloud/l10n'
import debounce from 'debounce'
import { computed, defineComponent, nextTick, onDeactivated, ref, watch } from 'vue'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import Question from './Question.vue'
import {
	QUESTION_EMITS,
	QUESTION_PROPS,
	useQuestion,
} from '../../composables/useQuestion.ts'
import { useRestrictions } from '../../composables/useRestrictions.ts'
import { INPUT_DEBOUNCE_MS } from '../../models/Constants.ts'

export default defineComponent({
	name: 'QuestionLong',

	components: {
		NcActionCheckbox,
		NcActionInput,
		Question,
	},

	props: QUESTION_PROPS,
	emits: [...QUESTION_EMITS, 'update:values'],

	setup(props, { emit }) {
		const textarea = ref<HTMLTextAreaElement | null>(null)
		const rootElement = ref<{ $el?: HTMLElement } | null>(null)
		const values = computed(() => {
			return props.values as Array<
				string | number | readonly string[] | null | undefined
			>
		})
		const extraSettings = computed(
			() => (props.extraSettings as RestrictionSettings | undefined) ?? {},
		)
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

		const submissionInputPlaceholder = computed(() => {
			if (props.readOnly) {
				return props.answerType.submitPlaceholder
			}
			return props.answerType.createPlaceholder
		})

		const textareaValue = computed(() => {
			return (values.value[0] ?? null) as
				string | number | readonly string[] | null | undefined
		})

		const autoSizeText = (): void => {
			const field = textarea.value
			if (!field) {
				return
			}
			field.style.cssText = 'height:auto; padding:0'
			field.style.cssText = `height: ${field.scrollHeight + 28}px`
		}

		watch(
			() => values.value,
			() => {
				nextTick(() => {
					autoSizeText()
				})
			},
			{ immediate: true },
		)

		const validate = async (): Promise<boolean> => {
			if (
				props.isRequired
				&& (values.value.length === 0 || values.value[0] === '')
			) {
				question.errorMessage.value = t(
					'forms',
					'You must answer this question',
				)
				return false
			}

			const restrictionError = restrictions.restrictionError(answer.value)
			if (restrictionError) {
				question.errorMessage.value = restrictionError
				return false
			}

			question.errorMessage.value = null
			return true
		}

		const debounceValidate = debounce(async () => {
			await validate()
		}, INPUT_DEBOUNCE_MS)
		onDeactivated(() => debounceValidate.clear())

		let composedFrom: string | null = null
		const onInput = (event: Event): void => {
			const field = textarea.value
			if (!field) {
				return
			}
			if ((event as InputEvent).isComposing) {
				composedFrom ??= answer.value
			} else {
				restrictions.fitLength(field, composedFrom ?? answer.value)
				composedFrom = null
			}
			emit('update:values', [field.value])
			void debounceValidate()
		}

		return {
			...question,
			...restrictions,
			answerLengthMax,
			onLimitChange,
			t,
			extraSettings,
			rootElement,
			textarea,
			submissionInputPlaceholder,
			textareaValue,
			autoSizeText,
			validate,
			onInput,
		}
	},
})
</script>

<style lang="scss" scoped>
.question__counter {
	color: var(--color-text-maxcontrast);
	text-align: end;
}

.question__text {
	width: 100%;
	resize: none;

	&:disabled {
		// Just overrides Server CSS-Styling for disabled inputs. -> Not Good??
		background-color: var(--color-main-background);
		color: var(--color-main-text);
		width: calc(100% - var(--default-clickable-area)) !important;
		margin-inline-start: -12px;
	}
}
</style>
