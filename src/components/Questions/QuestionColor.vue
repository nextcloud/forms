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
		<div
			class="question__content"
			role="group"
			:aria-labelledby="readOnly ? titleId : undefined">
			<NcColorPicker
				:modelValue="pickedColor"
				advancedFields
				@update:modelValue="onUpdatePickedColor">
				<span>
					<NcButton
						:disabled="!readOnly"
						:aria-describedby="buttonDescribedBy">
						{{ colorPickerPlaceholder }}
					</NcButton>
				</span>
			</NcColorPicker>
			<div class="color__answer">
				<div
					:style="{ 'background-color': pickedColor }"
					class="color__field">
					<NcButton
						v-if="pickedColor !== '' && !isRequired"
						class="color__field__button"
						:aria-label="t('forms', 'Clear selected color')"
						variant="tertiary"
						@click="onUpdatePickedColor('')">
						<template #icon>
							<NcIconSvgWrapper :svg="IconClose" />
						</template>
					</NcButton>
				</div>
				<span v-if="pickedColor !== ''" :id="pickedColorId" dir="ltr">
					{{ pickedColor }}
				</span>
			</div>
		</div>
		<template #insert>
			<slot name="insert" />
		</template>
	</Question>
</template>

<script lang="ts">
import { t } from '@nextcloud/l10n'
import { computed, defineComponent, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcColorPicker from '@nextcloud/vue/components/NcColorPicker'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import Question from './Question.vue'
import IconClose from '../../../img/symbols/close.svg?raw'
import {
	QUESTION_EMITS,
	QUESTION_PROPS,
	useQuestion,
} from '../../composables/useQuestion.ts'

export default defineComponent({
	name: 'QuestionColor',

	components: {
		NcIconSvgWrapper,
		NcButton,
		NcColorPicker,
		Question,
	},

	props: QUESTION_PROPS,
	emits: [...QUESTION_EMITS, 'update:values'],

	setup(props, { emit }) {
		const rootElement = ref<{ $el?: HTMLElement } | null>(null)
		const question = useQuestion(props, { emit, rootElement })
		const values = computed(() => {
			return props.values as Array<string | null | undefined>
		})

		const colorPickerPlaceholder = computed(() => {
			return props.readOnly
				? props.answerType.submitPlaceholder
				: props.answerType.createPlaceholder
		})

		const pickedColor = computed(() => {
			return values.value[0] ?? ''
		})

		const pickedColorId = computed(() => `q${props.index}_picked_color`)

		const buttonDescribedBy = computed(() => {
			return (
				[
					pickedColor.value !== '' ? pickedColorId.value : '',
					question.describedBy.value,
				]
					.filter(Boolean)
					.join(' ') || undefined
			)
		})

		const validate = async (): Promise<boolean> => {
			if (props.isRequired && pickedColor.value === '') {
				question.errorMessage.value = t(
					'forms',
					'You must answer this question',
				)
				return false
			}

			question.errorMessage.value = null
			return true
		}

		const onUpdatePickedColor = (color: string | undefined): void => {
			emit('update:values', [color ?? ''])
		}

		return {
			...question,
			rootElement,
			IconClose,
			t,
			colorPickerPlaceholder,
			pickedColor,
			pickedColorId,
			buttonDescribedBy,
			validate,
			onUpdatePickedColor,
		}
	},
})
</script>

<style lang="scss" scoped>
.question__content {
	align-items: center;
	display: flex;
	flex-wrap: wrap;
	gap: calc(2 * var(--default-grid-baseline)) var(--clickable-area-small);
}

.color__answer {
	align-items: center;
	display: flex;
	gap: calc(var(--clickable-area-small) / 2);
}

.color__field {
	width: 100px;
	height: var(--default-clickable-area);
	border-radius: var(--border-radius-element);

	&__button {
		position: relative;
		margin-inline-start: calc(100% - var(--default-clickable-area));
	}
}
</style>
