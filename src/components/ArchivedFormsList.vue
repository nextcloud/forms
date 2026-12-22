<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section ref="section" class="forms-list">
		<div class="forms-list__title">
			<h2 class="forms-list__heading">
				{{ t('forms', 'Archived forms') }}
			</h2>
			<NcButton
				:aria-label="
					gridView
						? t('forms', 'Switch to list view')
						: t('forms', 'Switch to grid view')
				"
				:title="
					gridView
						? t('forms', 'Switch to list view')
						: t('forms', 'Switch to grid view')
				"
				variant="tertiary"
				@click="toggleGridView">
				<template #icon>
					<NcIconSvgWrapper :svg="gridView ? IconLists : IconGridView" />
				</template>
			</NcButton>
		</div>
		<p class="forms-list__hint">
			{{
				t(
					'forms',
					'Archived forms do not accept new responses and cannot be modified.',
				)
			}}
		</p>
		<div
			v-if="forms.length > 0 && !gridView"
			class="forms-list__header"
			aria-hidden="true">
			<span>{{ t('forms', 'Name') }}</span>
			<span class="forms-list__header-details">
				<span class="forms-list__header-responses">
					{{ t('forms', 'Responses') }}
				</span>
				<span class="forms-list__header-date">
					{{ t('forms', 'Modified') }}
				</span>
			</span>
		</div>
		<ul
			v-if="forms.length > 0"
			:class="{ 'forms-list__grid': gridView }"
			:aria-label="t('forms', 'Archived forms')">
			<AppNavigationForm
				v-for="form in forms"
				:key="form.id"
				:form="form"
				:details="relativeDate(form.lastUpdated)"
				:detailsLabel="
					t(
						'forms',
						'Modified {relativeDate}',
						{ relativeDate: relativeDate(form.lastUpdated) },
						{ escape: false, sanitize: false },
					)
				"
				:grid="gridView"
				forceDisplayActions
				@clone="$emit('clone', $event)"
				@delete="(id, permanent) => $emit('delete', id, permanent)" />
		</ul>
		<NcEmptyContent v-else :name="t('forms', 'No archived forms')">
			<template #icon>
				<NcIconSvgWrapper :svg="IconArchive" :size="64" />
			</template>
		</NcEmptyContent>
	</section>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm } from '../types/Entities.d.ts'

import { t } from '@nextcloud/l10n'
import { defineComponent, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import AppNavigationForm from './AppNavigationForm.vue'
import IconArchive from '../../img/symbols/archive.svg?raw'
import IconGridView from '../../img/symbols/grid_view.svg?raw'
import IconLists from '../../img/symbols/lists.svg?raw'
import { useColumnHeader } from '../composables/useColumnHeader.ts'
import { gridView, toggleGridView } from '../composables/useGridView.ts'
import { relativeDate } from '../utils/RelativeDate.ts'

export default defineComponent({
	name: 'ArchivedFormsList',

	components: {
		AppNavigationForm,
		NcButton,
		NcEmptyContent,
		NcIconSvgWrapper,
	},

	props: {
		forms: {
			type: Array as PropType<FormsForm[]>,
			required: true,
		},
	},

	emits: ['clone', 'delete'],

	setup(props) {
		const section = ref<HTMLElement | null>(null)
		useColumnHeader(section, () => [props.forms, gridView.value])

		return {
			section,
			gridView,
			relativeDate,
			toggleGridView,
			IconArchive,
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
