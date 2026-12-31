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
				:class="{ 'hidden-visually': hideTitle }"
				tabindex="-1">
				{{ name }}
			</h2>
			<GridViewToggle v-if="!hideTitle" />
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
import { defineComponent, ref, useId } from 'vue'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import GridViewToggle from './GridViewToggle.vue'
import { useColumnHeader } from '../composables/useColumnHeader.ts'
import { gridView } from '../composables/useGridView.ts'

export interface FormsListColumn {
	key: 'date' | 'deleted' | 'responses' | 'sharing'
	name: string
}

/**
 * Forms as a list with columns or as a grid of cards. The slot renders one form.
 */
export default defineComponent({
	name: 'FormsList',

	components: {
		GridViewToggle,
		NcEmptyContent,
		NcIconSvgWrapper,
	},

	props: {
		/** The heading, which also names the list */
		name: {
			type: String,
			required: true,
		},

		/** Leave the heading to screen readers, and the button to switch to the grid to the parent */
		hideTitle: {
			type: Boolean,
			default: false,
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
			t,
		}
	},
})
</script>

<style scoped lang="scss">
@use '../scssmixins/formsList.scss' as *;

@include forms-list;
</style>
