<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section class="forms-list">
		<h2 class="forms-list__heading">
			{{ t('forms', 'Archived forms') }}
		</h2>
		<p class="forms-list__hint">
			{{
				t(
					'forms',
					'Archived forms do not accept new responses and cannot be modified.',
				)
			}}
		</p>
		<div v-if="forms.length > 0" class="forms-list__header" aria-hidden="true">
			{{ t('forms', 'Name') }}
		</div>
		<ul v-if="forms.length > 0" :aria-label="t('forms', 'Archived forms')">
			<AppNavigationForm
				v-for="form in forms"
				:key="form.id"
				:form="form"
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
import { defineComponent } from 'vue'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import AppNavigationForm from './AppNavigationForm.vue'
import IconArchive from '../../img/symbols/archive.svg?raw'

export default defineComponent({
	name: 'ArchivedFormsList',

	components: {
		AppNavigationForm,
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

	setup() {
		return {
			IconArchive,
			t,
		}
	},
})
</script>

<style scoped lang="scss">
@use '../scssmixins/formsList.scss' as *;

@include forms-list;
</style>
