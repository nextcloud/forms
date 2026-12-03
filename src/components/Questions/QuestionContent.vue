<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<Question
		v-bind="questionProps"
		displayOnly
		:titlePlaceholder="answerType.titlePlaceholder"
		:warningInvalid="answerType.warningInvalid"
		v-on="commonListeners" />
</template>

<script lang="ts">
import { defineComponent } from 'vue'
import Question from './Question.vue'
import {
	QUESTION_EMITS,
	QUESTION_PROPS,
	useQuestion,
} from '../../composables/useQuestion.ts'

export default defineComponent({
	name: 'QuestionContent',

	components: {
		Question,
	},

	props: QUESTION_PROPS,
	emits: QUESTION_EMITS,

	setup(props, { emit }) {
		/**
		 * Content blocks take no answer, so they are always valid.
		 *
		 * @return true
		 */
		async function validate(): Promise<boolean> {
			return true
		}

		return {
			...useQuestion(props, { emit }),
			validate,
		}
	},
})
</script>
