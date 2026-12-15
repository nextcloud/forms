<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcButton :href="href" variant="secondary">
		<template #icon>
			<NcIconSvgWrapper :svg="IconInsertChart" />
		</template>
		{{ t('forms', 'See results') }}
	</NcButton>
</template>

<script lang="ts">
import IconInsertChart from '@material-symbols/svg-400/outlined/insert_chart.svg?raw'
import { t } from '@nextcloud/l10n'
import { defineComponent } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

export default defineComponent({
	name: 'SeeResultsButton',

	components: {
		NcButton,
		NcIconSvgWrapper,
	},

	props: {
		href: {
			type: String,
			required: true,
		},
	},

	setup() {
		return {
			IconInsertChart,
			t,
		}
	},
})
</script>
