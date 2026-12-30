<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section ref="section" class="forms-list">
		<div class="forms-list__title">
			<h2
				:id="headingId"
				ref="heading"
				class="forms-list__heading"
				tabindex="-1">
				{{ name }}
			</h2>
			<NcButton
				:aria-label="toggleLabel"
				:title="toggleLabel"
				variant="tertiary"
				@click="toggleGridView">
				<template #icon>
					<NcIconSvgWrapper :svg="gridView ? IconLists : IconGridView" />
				</template>
			</NcButton>
		</div>
		<p v-if="hint" class="forms-list__hint">
			{{ hint }}
		</p>
		<div
			v-if="forms.length > 0 && !gridView"
			class="forms-list__header"
			aria-hidden="true">
			<span>{{ t('forms', 'Name') }}</span>
			<span class="forms-list__header-details">
				<span
					v-for="column in columns"
					:key="column.key"
					:class="`forms-list__header-${column.key}`">
					{{ column.name }}
				</span>
			</span>
		</div>
		<ul
			v-if="forms.length > 0"
			:class="{ 'forms-list__grid': gridView }"
			:aria-labelledby="headingId">
			<slot v-for="form in forms" :key="form.id" :form="form" />
		</ul>
		<NcEmptyContent v-else :name="emptyName">
			<template #icon>
				<NcIconSvgWrapper :svg="emptyIcon" :size="64" />
			</template>
		</NcEmptyContent>
	</section>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm } from '../types/Entities.d.ts'

import { t } from '@nextcloud/l10n'
import { computed, defineComponent, ref, useId } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import IconGridView from '../../img/symbols/grid_view.svg?raw'
import IconLists from '../../img/symbols/lists.svg?raw'
import { useColumnHeader } from '../composables/useColumnHeader.ts'
import { gridView, toggleGridView } from '../composables/useGridView.ts'

export interface FormsListColumn {
	key: 'date' | 'deleted' | 'responses' | 'sharing'
	name: string
}

/**
 * Forms as a list with columns or as a grid of cards. The default slot renders one form.
 */
export default defineComponent({
	name: 'FormsList',

	components: {
		NcButton,
		NcEmptyContent,
		NcIconSvgWrapper,
	},

	props: {
		/** The heading, which also names the list */
		name: {
			type: String,
			required: true,
		},

		/** Text below the heading */
		hint: {
			type: String,
			default: '',
		},

		forms: {
			type: Array as PropType<FormsForm[]>,
			required: true,
		},

		/** The columns beside the title */
		columns: {
			type: Array as PropType<FormsListColumn[]>,
			required: true,
		},

		/** Shown instead of the list if there are no forms */
		emptyName: {
			type: String,
			required: true,
		},

		emptyIcon: {
			type: String,
			required: true,
		},
	},

	setup(props) {
		const heading = ref<HTMLElement | null>(null)
		const section = ref<HTMLElement | null>(null)
		useColumnHeader(section, () => [props.forms, gridView.value])

		return {
			focusHeading: (): void => heading.value?.focus(),
			gridView,
			heading,
			headingId: useId(),
			section,
			toggleGridView,
			toggleLabel: computed(() =>
				gridView.value
					? t('forms', 'Switch to list view')
					: t('forms', 'Switch to grid view'),
			),

			IconGridView,
			IconLists,
			t,
		}
	},
})
</script>

<style scoped lang="scss">
@use '../scssmixins/formsList.scss' as *;

@include forms-list;
</style>
