<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcButton
		:aria-label="label"
		:title="label"
		variant="tertiary"
		@click="toggleGridView">
		<template #icon>
			<NcIconSvgWrapper :svg="gridView ? IconLists : IconGridView" />
		</template>
	</NcButton>
</template>

<script lang="ts">
import { t } from '@nextcloud/l10n'
import { computed, defineComponent } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import IconGridView from '../../img/symbols/grid_view.svg?raw'
import IconLists from '../../img/symbols/lists.svg?raw'
import { gridView, toggleGridView } from '../composables/useGridView.ts'

/**
 * Switches the lists of forms between rows and a grid of cards
 */
export default defineComponent({
	name: 'GridViewToggle',

	components: {
		NcButton,
		NcIconSvgWrapper,
	},

	setup() {
		return {
			gridView,
			label: computed(() =>
				gridView.value
					? t('forms', 'Switch to list view')
					: t('forms', 'Switch to grid view'),
			),

			toggleGridView,
			IconGridView,
			IconLists,
		}
	},
})
</script>
