<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div>
		<template v-for="question in summaryItems" :key="question.id">
			<div
				v-if="
					question.type === QUESTION_TYPE_SECTION
					&& !isEmptySection(question)
				"
				class="results-section">
				<h3 v-if="hasTitle(question)" dir="auto">{{ question.text }}</h3>
				<NcRichText
					v-if="question.description"
					class="results-section__description"
					dir="auto"
					:text="question.description"
					useExtendedMarkdown />
			</div>
			<ResultsSummary
				v-else-if="question.type !== QUESTION_TYPE_SECTION"
				:question="question"
				:headingLevel="questionIdsInSection.has(question.id) ? 4 : 3"
				:summary="summaries[question.id]"
				:submissionsCount="submissionsCount" />
		</template>
	</div>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsQuestion, FormsQuestionSummary } from '../../types/Entities.d.ts'

import { computed, defineComponent } from 'vue'
import NcRichText from '@nextcloud/vue/components/NcRichText'
import ResultsSummary from './ResultsSummary.vue'
import {
	getQuestionIdsInSections,
	hasTitle,
	isEmptySection,
	QUESTION_TYPE_SECTION,
} from '../../utils/Sections.ts'

export default defineComponent({
	name: 'ResultsSummaryList',

	components: {
		NcRichText,
		ResultsSummary,
	},

	props: {
		/**
		 * The questions and sections of the form in their order
		 */
		formQuestions: {
			type: Array as PropType<FormsQuestion[]>,
			default: () => [],
		},

		/**
		 * The questions to summarize
		 */
		questions: {
			type: Array as PropType<FormsQuestion[]>,
			required: true,
		},

		summaries: {
			type: Object as PropType<Record<number, FormsQuestionSummary>>,
			required: true,
		},

		submissionsCount: {
			type: Number,
			required: true,
		},
	},

	setup(props) {
		const summaryItems = computed<FormsQuestion[]>(() => {
			const byId = new Map(
				props.questions.map((question) => [question.id, question]),
			)
			const items = props.formQuestions.flatMap((question) =>
				question.type === QUESTION_TYPE_SECTION
					? [question]
					: (byId.get(question.id) ?? []),
			)
			return items.length - props.questions.length
				=== items.filter(({ type }) => type === QUESTION_TYPE_SECTION).length
				? items
				: props.questions
		})
		const questionIdsInSection = computed(() =>
			getQuestionIdsInSections(summaryItems.value),
		)

		return {
			QUESTION_TYPE_SECTION,
			hasTitle,
			isEmptySection,
			summaryItems,
			questionIdsInSection,
		}
	},
})
</script>

<style lang="scss" scoped>
.results-section {
	padding-inline: var(--default-clickable-area) 16px;
	margin-block: 32px 8px;

	h3 {
		font-size: 24px;
		font-weight: bold;
		padding-block-end: 8px;
		border-block-end: 1px solid var(--color-border);
	}

	&__description {
		color: var(--color-text-maxcontrast);
		margin-block-start: 8px;
	}
}
</style>
