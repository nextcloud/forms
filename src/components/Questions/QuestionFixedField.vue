<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<Question
		v-bind="questionProps"
		:titlePlaceholder="answerType.titlePlaceholder"
		:errorMessage="errorMessage">
		<div class="fixed-field">
			<span
				v-if="type === 'color'"
				class="fixed-field__color"
				:style="{ backgroundColor: answerText }" />
			<component
				:is="type === 'long' ? 'textarea' : 'input'"
				class="fixed-field__input"
				readonly
				dir="auto"
				:value="answerText"
				:aria-labelledby="titleId"
				:aria-describedby="describedBy" />
		</div>
	</Question>
</template>

<script lang="ts">
import type { FormsQuestion } from '../../types/Entities.d.ts'

import { computed, defineComponent } from 'vue'
import Question from './Question.vue'
import {
	QUESTION_EMITS,
	QUESTION_PROPS,
	useQuestion,
} from '../../composables/useQuestion.ts'
import { formatDate } from '../../utils/DateAnswers.ts'

/**
 * An answer respondents cannot change, for the question types with a single field
 */
export default defineComponent({
	name: 'QuestionFixedField',

	components: {
		Question,
	},

	props: QUESTION_PROPS,
	emits: [...QUESTION_EMITS],

	setup(props, { emit }) {
		const question = useQuestion(props, { emit })

		const answerText = computed(() => {
			const values = (props.values as unknown[]).map(String)
			switch (props.type) {
				case 'date':
				case 'datetime':
				case 'time':
					return values
						.map((value) =>
							formatDate(props.type as FormsQuestion['type'], value),
						)
						.join(' – ')
				case 'dropdown':
					return (
						props.options.find(
							(option) => String(option.id) === values[0],
						)?.text ?? ''
					)
				default:
					return values[0] ?? ''
			}
		})

		return {
			...question,
			answerText,
			validate: (): Promise<boolean> => Promise.resolve(true),
		}
	},
})
</script>

<style lang="scss" scoped>
.fixed-field {
	display: flex;
	align-items: center;
	gap: calc(2 * var(--default-grid-baseline));

	&__input {
		flex: 1;
		width: 100%;
		min-height: var(--default-clickable-area);
		margin: 0;
		padding: calc(2 * var(--default-grid-baseline))
			calc(3 * var(--default-grid-baseline));
		border: 1px solid var(--color-border-maxcontrast);
		border-radius: var(--border-radius-element);
		background-color: var(--color-background-dark);
		color: var(--color-main-text);
		cursor: default;
		field-sizing: content;
		resize: vertical;
	}

	&:dir(rtl) &__input {
		text-align: right;
	}

	&__color {
		width: var(--default-clickable-area);
		height: var(--default-clickable-area);
		border: 1px solid var(--color-border-maxcontrast);
		border-radius: var(--border-radius-element);
	}
}
</style>
