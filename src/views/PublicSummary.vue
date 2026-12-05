<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcAppContent
		class="app-content--public"
		:pageHeading="
			activeView.id === 'summary'
				? t('forms', 'Summary of responses')
				: t('forms', 'Responses')
		"
		:pageTitle="`${form.title || t('forms', 'Form')} - ${t('forms', 'Forms')}`">
		<div class="public-summary">
			<header>
				<h2 class="form-title" dir="auto">
					{{ form.title || t('forms', 'Form') }}
				</h2>
				<p v-if="!loading && !error" class="info-message">
					{{
						n(
							'forms',
							'{count} response',
							'{count} responses',
							submissionsCount,
							{
								count: submissionsCount,
							},
						)
					}}
				</p>
				<PillMenu
					v-if="
						showsResponses && !loading && !error && submissionsCount > 0
					"
					:active="activeView"
					:options="views"
					:groupLabel="t('forms', 'View mode')"
					class="view-switcher"
					@update:active="onViewChange" />
			</header>

			<NcEmptyContent
				v-if="loading"
				class="forms-emptycontent"
				:name="t('forms', 'Loading responses …')">
				<template #icon>
					<NcLoadingIcon :size="64" />
				</template>
			</NcEmptyContent>

			<NcEmptyContent
				v-else-if="error"
				class="forms-emptycontent"
				:name="t('forms', 'An error occurred while loading responses')">
				<template #icon>
					<NcIconSvgWrapper :svg="IconPoll" :size="64" />
				</template>
			</NcEmptyContent>

			<NcEmptyContent
				v-else-if="submissionsCount === 0"
				class="forms-emptycontent"
				:name="t('forms', 'No responses yet')">
				<template #icon>
					<NcIconSvgWrapper :svg="IconPoll" :size="64" />
				</template>
			</NcEmptyContent>

			<section v-else-if="activeView.id === 'summary'">
				<ResultsSummaryList
					:formQuestions="form.questions"
					:questions="summarizedQuestions"
					:summaries="summaries"
					:submissionsCount="submissionsCount" />
			</section>

			<NcEmptyContent
				v-else-if="loadingResponses"
				class="forms-emptycontent"
				:name="t('forms', 'Loading responses …')">
				<template #icon>
					<NcLoadingIcon :size="64" />
				</template>
			</NcEmptyContent>

			<NcEmptyContent
				v-else-if="responsesError"
				class="forms-emptycontent"
				:name="t('forms', 'An error occurred while loading responses')">
				<template #icon>
					<NcIconSvgWrapper :svg="IconPoll" :size="64" />
				</template>
			</NcEmptyContent>

			<section v-else>
				<Submission
					v-for="submission in responses"
					:key="submission.id"
					:formHash="form.hash"
					:submission="submission"
					:questions="questions"
					:canDeleteSubmission="false"
					:canEditSubmission="false" />

				<PaginationToolbar
					v-model:offset="offset"
					:limit="RESPONSES_PER_PAGE"
					:totalItemsCount="submissionsCount" />
			</section>
		</div>
	</NcAppContent>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type {
	FormsForm,
	FormsQuestion,
	FormsQuestionSummary,
	FormsSubmission,
	FormsSummary,
} from '../types/Entities.d.ts'

import IconPoll from '@material-symbols/svg-400/outlined/bar_chart.svg?raw'
import axios from '@nextcloud/axios'
import { n, t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, defineComponent, onMounted, ref, watch } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import PaginationToolbar from '../components/PaginationToolbar.vue'
import PillMenu from '../components/PillMenu.vue'
import ResultsSummaryList from '../components/Results/ResultsSummaryList.vue'
import Submission from '../components/Results/Submission.vue'
import { formatDateAnswers, formatDateSummaries } from '../utils/DateAnswers.ts'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'

interface ResponsesResponse {
	submissions: FormsSubmission[]
	questions: FormsQuestion[]
	filteredSubmissionsCount: number
}

interface View {
	id: 'summary' | 'responses'
	title: string
}

const RESPONSES_PER_PAGE = 20

export default defineComponent({
	name: 'PublicSummary',

	components: {
		NcAppContent,
		NcEmptyContent,
		NcIconSvgWrapper,
		NcLoadingIcon,
		PaginationToolbar,
		PillMenu,
		ResultsSummaryList,
		Submission,
	},

	props: {
		form: {
			type: Object as PropType<FormsForm>,
			required: true,
		},

		shareHash: {
			type: String,
			required: true,
		},

		showsResponses: {
			type: Boolean,
			default: false,
		},
	},

	setup(props) {
		const loading = ref(true)
		const error = ref(false)
		const questions = ref<FormsQuestion[]>([])
		const summaries = ref<Record<number, FormsQuestionSummary>>({})
		const submissionsCount = ref(0)
		const views: View[] = [
			{ id: 'summary', title: t('forms', 'Summary') },
			{ id: 'responses', title: t('forms', 'Responses') },
		]
		const activeView = ref<View>(views[0])
		const responses = ref<FormsSubmission[]>([])
		const loadingResponses = ref(false)
		const responsesError = ref(false)
		const offset = ref(0)

		const summarizedQuestions = computed(() =>
			questions.value.filter((question) => question.id in summaries.value),
		)

		onMounted(async () => {
			try {
				const data = OcsResponse2Data<FormsSummary>(
					await axios.get(
						generateOcsUrl(
							'apps/forms/api/v3/forms/{id}/summary/{hash}',
							{
								id: props.form.id,
								hash: props.shareHash,
							},
						),
					),
				)
				questions.value = data.questions
				summaries.value = formatDateSummaries(data.summaries, data.questions)
				submissionsCount.value = data.submissionsCount
			} catch (exception) {
				logger.error('Error while loading the summary', { exception })
				error.value = true
			} finally {
				loading.value = false
			}
		})

		/**
		 * Load the page of responses at the current offset
		 */
		async function loadResponses(): Promise<void> {
			loadingResponses.value = true
			responsesError.value = false
			try {
				const data = OcsResponse2Data<ResponsesResponse>(
					await axios.get(
						generateOcsUrl(
							'apps/forms/api/v3/forms/{id}/responses/{hash}?limit={limit}&offset={offset}',
							{
								id: props.form.id,
								hash: props.shareHash,
								limit: RESPONSES_PER_PAGE,
								offset: offset.value,
							},
						),
					),
				)
				responses.value = formatDateAnswers(data.submissions, data.questions)
			} catch (exception) {
				logger.error('Error while loading the responses', { exception })
				responsesError.value = true
			} finally {
				loadingResponses.value = false
			}
		}

		/**
		 * Switch between the summary and the responses
		 *
		 * @param view the view to show
		 */
		function onViewChange(view: View): void {
			activeView.value = view
			if (view.id === 'responses') {
				void loadResponses()
			}
		}

		watch(offset, () => {
			void loadResponses()
		})

		return {
			IconPoll,
			RESPONSES_PER_PAGE,
			activeView,
			error,
			loading,
			loadingResponses,
			n,
			offset,
			onViewChange,
			questions,
			responses,
			responsesError,
			views,
			submissionsCount,
			summaries,
			summarizedQuestions,
			t,
		}
	},
})
</script>

<style lang="scss" scoped>
.app-content--public:not(.app-forms-embedded *) {
	padding-block-start: 50px;
}

.public-summary {
	display: flex;
	align-items: center;
	flex-direction: column;

	&:not(.app-forms-embedded *) {
		min-height: 100%;
	}

	.forms-emptycontent {
		flex: 1;
	}

	header,
	section {
		width: 100%;
		max-width: 750px;
	}

	header {
		margin-block-end: 24px;
		padding-inline: calc(var(--default-clickable-area) / 2 + 18px);

		.form-title {
			font-size: 28px;
			font-weight: bold;
			line-height: 34px;
			margin-block: 32px 4px;
			overflow-wrap: anywhere;
		}

		.info-message {
			color: var(--color-text-maxcontrast);
		}

		.view-switcher {
			margin-block-start: 12px;
		}
	}
}
</style>
