<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcDialog
		:name="t('forms', 'New form')"
		:size="templates.length > 2 ? 'large' : 'normal'"
		@closing="$emit('close')">
		<NcNoteCard v-if="templates.length >= maxTemplates" type="info">
			{{
				t(
					'forms',
					'At most {count} templates are shown, the first ones by file name.',
					{ count: maxTemplates },
				)
			}}
		</NcNoteCard>
		<TemplateCards
			:aria-label="t('forms', 'Templates')"
			:templates="templates"
			@choose="$emit('close', $event)" />
	</NcDialog>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsTemplate } from '../types/Entities.d.ts'

import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { defineComponent } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import TemplateCards from './TemplateCards.vue'

/** Number of templates the server lists at most */
const maxTemplates = loadState<number>('forms', 'maxTemplates', 100)

/**
 * Asks whether to start a new form blank or from a template
 */
export default defineComponent({
	name: 'TemplatePicker',

	components: {
		NcDialog,
		NcNoteCard,
		TemplateCards,
	},

	props: {
		templates: {
			type: Array as PropType<FormsTemplate[]>,
			required: true,
		},
	},

	emits: {
		/**
		 * A card was chosen or the dialog was closed
		 *
		 * @param choice The template or 'blank', undefined if the dialog was closed.
		 */
		close: (choice?: FormsTemplate | 'blank') =>
			choice === undefined || choice === 'blank' || typeof choice === 'object',
	},

	setup() {
		return { maxTemplates, t }
	},
})
</script>
