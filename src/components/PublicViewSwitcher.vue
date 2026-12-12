<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<PillMenu
		:active="activeOption"
		:options="options"
		:groupLabel="t('forms', 'View mode')"
		@update:active="onUpdateActive" />
</template>

<script lang="ts">
import type { PropType } from 'vue'

import { t } from '@nextcloud/l10n'
import { computed, defineComponent } from 'vue'
import PillMenu from './PillMenu.vue'

type PublicView = 'form' | 'summary'

type PublicViewOption = {
	id: PublicView
	title: string
}

export default defineComponent({
	name: 'PublicViewSwitcher',

	components: {
		PillMenu,
	},

	props: {
		/**
		 * The view of the current page
		 */
		active: {
			type: String as PropType<PublicView>,
			required: true,
		},

		/**
		 * The link to the form, needed on the summary page
		 */
		formUrl: {
			type: String,
			default: '',
		},

		/**
		 * The link to the summary of the results, needed on the form page
		 */
		summaryUrl: {
			type: String,
			default: '',
		},
	},

	setup(props) {
		const options: PublicViewOption[] = [
			{ id: 'form', title: t('forms', 'Form') },
			{ id: 'summary', title: t('forms', 'Summary') },
		]

		const activeOption = computed(
			() => options.find((option) => option.id === props.active) ?? options[0],
		)

		/**
		 * Open the page of the chosen view
		 *
		 * @param option the chosen view
		 */
		function onUpdateActive(option: PublicViewOption): void {
			if (option.id !== props.active) {
				window.location.assign(
					option.id === 'form' ? props.formUrl : props.summaryUrl,
				)
			}
		}

		return {
			activeOption,
			onUpdateActive,
			options,
			t,
		}
	},
})
</script>
