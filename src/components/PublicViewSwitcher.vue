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

type PublicView = 'form' | 'summary' | 'responses'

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

		/**
		 * Whether the link also shows the individual responses
		 */
		showsResponses: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['update:active'],

	setup(props, { emit }) {
		const options = computed<PublicViewOption[]>(() => [
			{ id: 'form', title: t('forms', 'Form') },
			{ id: 'summary', title: t('forms', 'Summary') },
			...(props.showsResponses
				? [{ id: 'responses' as const, title: t('forms', 'Responses') }]
				: []),
		])

		const activeOption = computed(
			() =>
				options.value.find((option) => option.id === props.active)
				?? options.value[0],
		)

		/**
		 * Open the page of the chosen view, or emit the chosen view when it is on the summary page as well
		 *
		 * @param option the chosen view
		 */
		function onUpdateActive(option: PublicViewOption): void {
			if (option.id === props.active) {
				return
			}
			if (option.id === 'form') {
				window.location.assign(props.formUrl)
			} else if (props.active === 'form') {
				window.location.assign(
					option.id === 'responses'
						? props.summaryUrl + '#responses'
						: props.summaryUrl,
				)
			} else {
				emit('update:active', option.id)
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
