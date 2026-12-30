<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<FormsList
		:name="t('forms', 'Archived forms')"
		:hint="
			t(
				'forms',
				'Archived forms do not accept new responses and cannot be modified.',
			)
		"
		:forms="forms"
		:columns="[
			{ key: 'responses', name: t('forms', 'Responses') },
			{ key: 'date', name: t('forms', 'Modified') },
		]"
		:emptyName="t('forms', 'No archived forms')"
		:emptyIcon="IconArchive">
		<template #default="{ form }">
			<AppNavigationForm
				:form="form"
				:grid="gridView"
				showDetails
				:readOnly="!ownFormIds.has(form.id)"
				forceDisplayActions
				@archiveToggled="$emit('archiveToggled', $event)"
				@clone="$emit('clone', $event)"
				@delete="
					(id, permanent, item) => $emit('delete', id, permanent, item)
				" />
		</template>
	</FormsList>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm } from '../types/Entities.d.ts'

import { t } from '@nextcloud/l10n'
import { defineComponent } from 'vue'
import AppNavigationForm from './AppNavigationForm.vue'
import FormsList from './FormsList.vue'
import IconArchive from '../../img/symbols/archive.svg?raw'
import { gridView } from '../composables/useGridView.ts'

export default defineComponent({
	name: 'ArchivedFormsList',

	components: {
		AppNavigationForm,
		FormsList,
	},

	props: {
		forms: {
			type: Array as PropType<FormsForm[]>,
			required: true,
		},

		/** Ids of the forms the user owns */
		ownFormIds: {
			type: Object as PropType<Set<number>>,
			required: true,
		},
	},

	emits: ['archiveToggled', 'clone', 'delete'],

	setup() {
		return { gridView, IconArchive, t }
	},
})
</script>
