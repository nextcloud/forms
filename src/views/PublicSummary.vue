<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcAppContent
		class="app-content--public"
		:pageHeading="t('forms', 'Summary of responses')"
		:pageTitle="`${form.title || t('forms', 'Form')} - ${t('forms', 'Forms')}`">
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
			<PublicViewSwitcher
				active="summary"
				:formUrl="formUrl"
				class="view-switcher" />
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

		<section v-else>
			<ResultsSummaryList
				:formQuestions="form.questions"
				:questions="summarizedQuestions"
				:summaries="summaries"
				:submissionsCount="submissionsCount" />
		</section>
	</NcAppContent>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type {
	FormsForm,
	FormsQuestion,
	FormsQuestionSummary,
	FormsSummary,
} from '../types/Entities.d.ts'

import IconInsertChartFill from '@material-symbols/svg-400/outlined/insert_chart-fill.svg?raw'
import axios from '@nextcloud/axios'
import { n, t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, defineComponent, onMounted, ref } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import PublicViewSwitcher from '../components/PublicViewSwitcher.vue'
import ResultsSummaryList from '../components/Results/ResultsSummaryList.vue'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'

export default defineComponent({
	name: 'PublicSummary',

	components: {
		NcAppContent,
		NcEmptyContent,
		NcIconSvgWrapper,
		NcLoadingIcon,
		PublicViewSwitcher,
		ResultsSummaryList,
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
	},

	setup(props) {
		const loading = ref(true)
		const error = ref(false)
		const questions = ref<FormsQuestion[]>([])
		const summaries = ref<Record<number, FormsQuestionSummary>>({})
		const submissionsCount = ref(0)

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
				summaries.value = Object.fromEntries(
					data.summaries.map((summary) => [summary.questionId, summary]),
				)
				submissionsCount.value = data.submissionsCount
			} catch (exception) {
				logger.error('Error while loading the summary', { exception })
				error.value = true
			} finally {
				loading.value = false
			}
		})

		return {
			IconInsertChartFill,
			error,
			loading,
			n,
			submissionsCount,
			summaries,
			summarizedQuestions,
			t,
		}
	},
})
</script>

<style lang="scss" scoped>
.forms-emptycontent {
	height: 100%;
}

.app-content {
	display: flex;
	align-items: center;
	flex-direction: column;

	&--public:not(.app-forms-embedded *) {
		padding-block-start: 50px;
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
