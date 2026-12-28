<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcDialog
		:name="t('forms', 'Form created with changes')"
		:buttons="buttons"
		@closing="$emit('close')">
		<p>{{ t('forms', 'These parts were left out.') }}</p>
		<section
			v-for="({ heading, items }, index) in blocks"
			:key="heading"
			class="form-import-notice">
			<h3 :id="`${id}-${index}`" class="form-import-notice__heading">
				{{ heading }}
			</h3>
			<ul class="form-import-notice__list" :aria-labelledby="`${id}-${index}`">
				<li v-for="item in items" :key="item">
					<bdi>{{ item }}</bdi>
				</li>
			</ul>
		</section>
	</NcDialog>
</template>

<script lang="ts">
import type { PropType } from 'vue'

import { t } from '@nextcloud/l10n'
import { defineComponent, useId } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'

export interface NoticeBlock {
	heading: string
	items: string[]
}

/**
 * Lists what was left out of a form created from a file or a template
 */
export default defineComponent({
	name: 'FormImportNoticeDialog',

	components: {
		NcDialog,
	},

	props: {
		/** The names of what was left out, grouped by the reason */
		blocks: {
			type: Array as PropType<NoticeBlock[]>,
			required: true,
		},
	},

	emits: ['close'],

	setup(props, { emit }) {
		const buttons = [
			{
				label: t('forms', 'Close'),
				callback: () => emit('close'),
			},
		]

		return { buttons, id: useId(), t }
	},
})
</script>

<style scoped>
.form-import-notice {
	margin-block: 12px;
}

.form-import-notice__heading {
	margin-block: 0 4px;
	font-size: inherit;
	font-weight: bold;
}

.form-import-notice__list {
	padding-inline-start: 24px;
	list-style: disc;
	overflow-wrap: anywhere;
}
</style>
