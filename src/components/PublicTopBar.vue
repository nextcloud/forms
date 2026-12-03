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
			:variant="view.id === active ? 'primary' : 'tertiary'">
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

import IconInsertChartFill from '@material-symbols/svg-400/outlined/insert_chart-fill.svg?raw'
import IconInsertChart from '@material-symbols/svg-400/outlined/insert_chart.svg?raw'
import IconVisibilityFill from '@material-symbols/svg-400/outlined/visibility-fill.svg?raw'
import IconVisibility from '@material-symbols/svg-400/outlined/visibility.svg?raw'
import { t } from '@nextcloud/l10n'
import { useIsSmallMobile } from '@nextcloud/vue'
import { computed, defineComponent } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

type PublicViewId = 'form' | 'summary'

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
	},

	setup(props) {
		const isMobile = useIsSmallMobile()

		const views = computed(() => {
			const summaryUrl =
				props.active === 'form'
					? props.summaryUrl
					: window.location.pathname + window.location.search
			return [
				{
					ariaLabel: t('forms', 'View form'),
					href: props.formUrl || window.location.href,
					icon: IconVisibility,
					iconActive: IconVisibilityFill,
					title: t('forms', 'Form'),
					id: 'form' as PublicViewId,
				},
				{
					ariaLabel: t('forms', 'Show summary'),
					href: summaryUrl,
					icon: IconInsertChart,
					iconActive: IconInsertChartFill,
					title: t('forms', 'Summary'),
					id: 'summary' as PublicViewId,
				},
			]
		})

		return {
			isMobile,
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
