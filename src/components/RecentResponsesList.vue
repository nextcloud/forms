<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section ref="section" class="forms-list">
		<h2 :id="headingId" class="hidden-visually">
			{{ t('forms', 'Recent responses') }}
		</h2>
		<template v-if="shownResponses.length > 0">
			<div class="forms-list__header" aria-hidden="true">
				<span>{{ t('forms', 'Form') }}</span>
				<span class="forms-list__header-details">
					<span class="recent-responses__respondent">
						{{ t('forms', 'Respondent') }}
					</span>
					<span class="recent-responses__date">
						{{ t('forms', 'Submitted') }}
					</span>
				</span>
			</div>
			<ul :aria-labelledby="headingId">
				<NcListItem
					v-for="response in shownResponses"
					:key="response.id"
					v-bind="responsesLink(response)"
					compact
					:name="formTitle(response)">
					<template #icon>
						<FormPreview :form="response.form" thumbnail />
					</template>
					<template #name>
						<span v-if="isPhone" class="recent-responses__title">
							<span
								class="recent-responses__form"
								:title="formTitle(response)">
								{{ formTitle(response) }}
							</span>
							<span class="hidden-visually">
								{{ t('forms', 'Submitted') }}
							</span>
							<NcDateTime
								class="recent-responses__time"
								:timestamp="response.timestamp * 1000"
								relativeTime="short"
								ignoreSeconds />
						</span>
						<span v-else :title="formTitle(response)">
							{{ formTitle(response) }}
						</span>
					</template>
					<template v-if="isPhone" #subname>
						<NcUserBubble v-bind="respondent(response)" />
					</template>
					<template v-else #details>
						<span
							class="recent-responses__respondent"
							:title="response.userDisplayName">
							<NcUserBubble v-bind="respondent(response)" />
						</span>
						<span class="recent-responses__date">
							<span class="hidden-visually">
								{{ t('forms', 'Submitted') }}
							</span>
							<NcDateTime
								:timestamp="response.timestamp * 1000"
								ignoreSeconds />
						</span>
					</template>
				</NcListItem>
			</ul>
		</template>
		<NcEmptyContent
			v-else
			:name="
				{
					loading: t('forms', 'Loading responses …'),
					failed: t('forms', 'Could not load the recent responses'),
					loaded: t('forms', 'No recent responses'),
				}[status]
			"
			:role="status === 'failed' ? 'alert' : 'status'">
			<template #icon>
				<NcLoadingIcon v-if="status === 'loading'" :size="64" />
				<NcIconSvgWrapper v-else :svg="IconInsertChart" :size="64" />
			</template>
		</NcEmptyContent>
	</section>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm, FormsRecentSubmission } from '../types/Entities.d.ts'

import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl, generateUrl, getBaseUrl } from '@nextcloud/router'
import { useIsDarkTheme } from '@nextcloud/vue'
import { useMediaQuery } from '@vueuse/core'
import { computed, defineComponent, ref, useId, watch } from 'vue'
import { useRouter } from 'vue-router'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcUserBubble from '@nextcloud/vue/components/NcUserBubble'
import FormPreview from './FormPreview.vue'
import IconInsertChart from '../../img/symbols/insert_chart.svg?raw'
import { useColumnHeader } from '../composables/useColumnHeader.ts'
import { PERMISSION_TYPES } from '../models/Permissions.ts'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'

const recentResponsesCount = 50

/**
 * The newest responses to all forms whose responses the user may see
 */
export default defineComponent({
	name: 'RecentResponsesList',

	components: {
		FormPreview,
		NcDateTime,
		NcEmptyContent,
		NcIconSvgWrapper,
		NcListItem,
		NcLoadingIcon,
		NcUserBubble,
	},

	props: {
		/** The forms the app lists, by their id. Responses to a form that leaves the list are no longer shown */
		forms: {
			type: Object as PropType<Map<number, FormsForm>>,
			required: true,
		},
	},

	setup(props) {
		const router = useRouter()
		const section = ref<HTMLElement | null>(null)
		const responses = ref<FormsRecentSubmission[]>([])
		const status = ref<'loading' | 'loaded' | 'failed'>('loading')
		const knownFormIds = new Set(props.forms.keys())
		const shownResponses = computed(() =>
			responses.value.filter(
				({ formId }) => props.forms.has(formId) || !knownFormIds.has(formId),
			),
		)
		const isPhone = useMediaQuery('(max-width: 768px)')
		const isDarkTheme = useIsDarkTheme()
		useColumnHeader(section, () => [shownResponses.value, isPhone.value])

		/**
		 * The properties of the user bubble of who sent a response, with a question mark as avatar for anonymous responses
		 *
		 * @param response The response
		 */
		const respondent = (response: FormsRecentSubmission) => ({
			displayName: response.userDisplayName,
			...(response.isAnonymous
				? {
						avatarImage: generateUrl(
							isDarkTheme.value
								? 'avatar/guest/{name}/64/dark'
								: 'avatar/guest/{name}/64',
							{ name: '?' },
							{ baseURL: getBaseUrl() },
						),
					}
				: { user: response.userId }),
		})

		/**
		 * The link to the responses to a form, which reloads the page if the app does not list the form with its results
		 *
		 * @param response A response to the form
		 */
		const responsesLink = (response: FormsRecentSubmission) => {
			const to = {
				name: 'results.responses',
				params: { hash: response.form.hash },
			}
			return props.forms
				.get(response.formId)
				?.permissions.includes(PERMISSION_TYPES.PERMISSION_RESULTS)
				? { to }
				: { href: router.resolve(to).href, target: '_self' }
		}

		let loads = 0
		const load = async (): Promise<void> => {
			const current = ++loads
			status.value = 'loading'
			try {
				const loaded = OcsResponse2Data<FormsRecentSubmission[]>(
					await axios.get(
						generateOcsUrl('apps/forms/api/v3/submissions'),
						{
							params: { limit: recentResponsesCount },
						},
					),
				)
				if (current === loads) {
					responses.value = loaded
					status.value = 'loaded'
				}
			} catch (error) {
				logger.error('Unable to load the recent responses', { error })
				if (current === loads) {
					status.value = 'failed'
				}
			}
		}
		void load()

		watch(
			() => [...props.forms.keys()].sort().join(),
			() => {
				props.forms.forEach((form) => knownFormIds.add(form.id))
				void load()
			},
		)

		const formTitle = (response: FormsRecentSubmission): string =>
			response.form.title || t('forms', 'New form')

		return {
			formTitle,
			headingId: useId(),
			IconInsertChart,
			isPhone,
			respondent,
			responsesLink,
			section,
			shownResponses,
			status,
			t,
		}
	},
})
</script>

<style scoped lang="scss">
@use '../scssmixins/formsList.scss' as *;

@include forms-list;

.recent-responses__respondent,
.recent-responses__date {
	display: inline-block;
	width: calc(var(--default-clickable-area) * 5);
	overflow: hidden;
	text-align: end;
	text-overflow: ellipsis;
	vertical-align: bottom;
	white-space: nowrap;
}

.recent-responses__respondent {
	display: inline-flex;
	width: calc(var(--default-clickable-area) * 7);
}

.recent-responses__title {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 2);
	justify-content: space-between;
}

.recent-responses__form {
	overflow: hidden;
	text-overflow: ellipsis;
}

.recent-responses__time {
	flex-shrink: 0;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
}

:deep(.list-item__anchor:has(.recent-responses__title)) {
	align-items: start;
}
</style>
