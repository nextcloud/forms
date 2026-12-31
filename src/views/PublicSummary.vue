<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcAppContent
		:pageHeading="
			activeView === 'summary'
				? t('forms', 'Summary of responses')
				: t('forms', 'Responses')
		"
		:pageTitle="`${form.title || t('forms', 'Form')} - ${t('forms', 'Forms')}`">
		<PublicTopBar
			:active="activeView"
			:formUrl="formUrl"
			:showsResponses="showsResponses"
			@update:active="onViewChange" />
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
					<NcIconSvgWrapper :svg="IconInsertChartFill" :size="64" />
				</template>
			</NcEmptyContent>

			<NcEmptyContent
				v-else-if="submissionsCount === 0"
				class="forms-emptycontent"
				:name="t('forms', 'No responses yet')">
				<template #icon>
					<NcIconSvgWrapper :svg="IconInsertChartFill" :size="64" />
				</template>
			</NcEmptyContent>

			<section v-else-if="activeView === 'summary'">
				<ResultsSummaryList
					:formQuestions="form.questions"
					:questions="summarizedQuestions"
					:summaries="summaries"
					:submissionsCount="submissionsCount" />
			</section>

			<NcEmptyContent
				v-else-if="loadingResponses && responses.length === 0"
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
					<NcIconSvgWrapper :svg="IconInsertChartFill" :size="64" />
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

import axios from '@nextcloud/axios'
import { n, t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, defineComponent, onMounted, ref, watch } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import PaginationToolbar from '../components/PaginationToolbar.vue'
import PublicTopBar from '../components/PublicTopBar.vue'
import ResultsSummaryList from '../components/Results/ResultsSummaryList.vue'
import Submission from '../components/Results/Submission.vue'
import IconInsertChartFill from '../../img/symbols/insert_chart-fill.svg?raw'
import { formatDateAnswers, formatDateSummaries } from '../utils/DateAnswers.ts'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'
import { getLinkHash } from '../utils/PrefilledLink.ts'

interface ResponsesResponse {
	submissions: FormsSubmission[]
	questions: FormsQuestion[]
	filteredSubmissionsCount: number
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
		PublicTopBar,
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

		formUrl: {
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
		const activeView = ref<'summary' | 'responses'>(
			props.showsResponses && /^#responses(&|$)/.test(window.location.hash)
				? 'responses'
				: 'summary',
		)
		const responses = ref<FormsSubmission[]>([])
		const loadingResponses = ref(false)
		const responsesError = ref(false)
		const offset = ref(0)
		let responsesRequest = 0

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
			const request = ++responsesRequest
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
				if (request === responsesRequest) {
					responses.value = formatDateAnswers(
						data.submissions,
						data.questions,
					)
				}
			} catch (exception) {
				logger.error('Error while loading the responses', { exception })
				if (request === responsesRequest) {
					responsesError.value = true
				}
			} finally {
				if (request === responsesRequest) {
					loadingResponses.value = false
				}
			}
		}

		/**
		 * Switch between the summary and the responses
		 *
		 * @param view the view to show
		 */
		function onViewChange(view: 'summary' | 'responses'): void {
			activeView.value = view
			window.history.replaceState(
				null,
				'',
				window.location.pathname
					+ window.location.search
					+ getLinkHash(view === 'responses'),
			)
			if (view === 'responses') {
				void loadResponses()
			}
		}

		if (activeView.value === 'responses') {
			void loadResponses()
		}

		watch(offset, () => {
			void loadResponses()
		})

		return {
			IconInsertChartFill,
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
			submissionsCount,
			summaries,
			summarizedQuestions,
			t,
		}
	},
})
</script>

<style lang="scss" scoped>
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
	}
}
</style>
