<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<nav class="top-bar" :aria-label="t('forms', 'View mode')">
		<NcButton
			v-for="view in views"
			:key="view.id"
			:href="view.href"
			:aria-current="view.id === active ? 'page' : undefined"
			:aria-label="isMobile ? view.ariaLabel : undefined"
			:variant="view.id === active ? 'primary' : 'tertiary'"
			@click="onClick($event, view.id)">
			<template #icon>
				<NcIconSvgWrapper
					:svg="view.id === active ? view.iconActive : view.icon" />
			</template>
			<template v-if="!isMobile" #default>
				{{ view.title }}
			</template>
		</NcButton>
	</nav>
</template>

<script lang="ts">
import type { PropType } from 'vue'

import { t } from '@nextcloud/l10n'
import { useIsSmallMobile } from '@nextcloud/vue'
import { computed, defineComponent } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import IconInsertChartFill from '../../img/symbols/insert_chart-fill.svg?raw'
import IconInsertChart from '../../img/symbols/insert_chart.svg?raw'
import IconListAltFill from '../../img/symbols/list_alt-fill.svg?raw'
import IconListAlt from '../../img/symbols/list_alt.svg?raw'
import IconVisibilityFill from '../../img/symbols/visibility-fill.svg?raw'
import IconVisibility from '../../img/symbols/visibility.svg?raw'
import { getLinkHash } from '../utils/PrefilledLink.ts'

type PublicViewId = 'form' | 'summary' | 'responses'

export default defineComponent({
	name: 'PublicTopBar',

	components: {
		NcButton,
		NcIconSvgWrapper,
	},

	props: {
		/**
		 * The view of the current page
		 */
		active: {
			type: String as PropType<PublicViewId>,
			required: true,
		},

		/**
		 * URL of the form, required on the summary page
		 */
		formUrl: {
			type: String,
			default: '',
		},

		/**
		 * URL of the summary, required on the form page
		 */
		summaryUrl: {
			type: String,
			default: '',
		},

		/**
		 * Whether the link shows the individual responses
		 */
		showsResponses: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['update:active'],

	setup(props, { emit }) {
		const isMobile = useIsSmallMobile()

		const views = computed(() => {
			const summaryUrl =
				props.active === 'form'
					? props.summaryUrl
					: window.location.pathname + window.location.search
			const options = [
				{
					ariaLabel: t('forms', 'View form'),
					href: props.formUrl
						? props.formUrl + getLinkHash()
						: window.location.href,
					icon: IconVisibility,
					iconActive: IconVisibilityFill,
					title: t('forms', 'Form'),
					id: 'form' as PublicViewId,
				},
				{
					ariaLabel: t('forms', 'Show summary'),
					href: summaryUrl + getLinkHash(),
					icon: IconInsertChart,
					iconActive: IconInsertChartFill,
					title: t('forms', 'Summary'),
					id: 'summary' as PublicViewId,
				},
			]
			if (props.showsResponses) {
				options.push({
					ariaLabel: t('forms', 'Show responses'),
					href: summaryUrl + getLinkHash(true),
					icon: IconListAlt,
					iconActive: IconListAltFill,
					title: t('forms', 'Responses'),
					id: 'responses',
				})
			}
			return options
		})

		/**
		 * Switch between the summary and the responses without loading the page again
		 *
		 * @param event The click event of the link
		 * @param id The view of the link
		 */
		const onClick = (event: MouseEvent, id: PublicViewId): void => {
			if (
				props.active !== 'form'
				&& id !== 'form'
				&& !event.ctrlKey
				&& !event.metaKey
				&& !event.shiftKey
			) {
				event.preventDefault()
				emit('update:active', id)
			}
		}

		return {
			isMobile,
			onClick,
			t,
			views,
		}
	},
})
</script>

<style lang="scss" scoped>
.top-bar {
	display: flex;
	align-items: center;
	align-self: flex-end;
	justify-content: flex-end;
	gap: var(--default-grid-baseline);
	padding: var(--app-navigation-padding);
	position: sticky;
	top: 0;
	z-index: 100;
}
</style>
