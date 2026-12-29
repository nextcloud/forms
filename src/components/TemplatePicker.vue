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
		<ul class="template-picker" :aria-label="t('forms', 'Templates')">
			<li class="template-picker__item">
				<div
					class="template-picker__preview template-picker__blank"
					aria-hidden="true">
					<NcIconSvgWrapper :svg="FormsAddIcon" :size="40" />
				</div>
				<button
					type="button"
					class="template-picker__button"
					@click="$emit('close', 'blank')">
					{{ t('forms', 'Blank form') }}
				</button>
			</li>
			<li v-for="card in cards" :key="card.id" class="template-picker__item">
				<FormPreview class="template-picker__preview" :form="card" />
				<button
					type="button"
					class="template-picker__button"
					:title="card.name ? `${card.title}\n${card.name}` : card.title"
					@click="$emit('close', card.template)">
					<span dir="auto">{{ card.title }}</span>
					<span v-if="card.name" class="template-picker__name" dir="auto">
						{{ card.name }}
					</span>
				</button>
			</li>
		</ul>
	</NcDialog>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsTemplate } from '../types/Entities.d.ts'

import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { computed, defineComponent } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import FormPreview from './FormPreview.vue'
import FormsAddIcon from '../../img/forms_add.svg?raw'
import { getShareToken } from '../utils/MediaSrc.ts'

/** Number of templates the server lists at most */
const maxTemplates = loadState<number>('forms', 'maxTemplates', 100)

/**
 * Asks whether to start a new form blank or from a template
 */
export default defineComponent({
	name: 'TemplatePicker',

	components: {
		FormPreview,
		NcDialog,
		NcIconSvgWrapper,
		NcNoteCard,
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

	setup(props) {
		/** The templates with the file name where the title is not unique, and only with header images of this server */
		const cards = computed(() =>
			props.templates.map((template) => {
				const { headerImage } = template
				const isLocalImage =
					headerImage?.library || getShareToken(headerImage?.url ?? '')
				return {
					id: template.id,
					template,
					color: template.color,
					headerImage: isLocalImage ? headerImage : null,
					title: template.title || t('forms', 'New form'),
					name: props.templates.some(
						({ id, title }) =>
							id !== template.id && title === template.title,
					)
						? template.name
						: '',
				}
			}),
		)

		return { cards, FormsAddIcon, maxTemplates, t }
	},
})
</script>

<style scoped lang="scss">
.template-picker {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(130px, 1fr));
	gap: calc(4 * var(--default-grid-baseline));
	padding: calc(2 * var(--default-grid-baseline));

	&__item {
		position: relative;
	}

	&__preview {
		position: absolute;
		inset-block-start: 0;
		inset-inline: 0;
		z-index: 1;
		pointer-events: none;
	}

	&__blank {
		display: flex;
		align-items: center;
		justify-content: center;
		aspect-ratio: 16 / 9;
		border: 2px dashed var(--color-border-maxcontrast);
		border-radius: var(--border-radius-large);
	}

	&__item &__button {
		position: relative;
		display: flex;
		flex-direction: column;
		align-items: center;
		width: 100%;
		height: 100%;
		margin: 0;
		padding: calc(2 * var(--default-grid-baseline));
		padding-block-start: calc(56.25% + 2 * var(--default-grid-baseline));
		border: none;
		border-radius: var(--border-radius-large);
		background: none;
		color: var(--color-main-text);
		font-weight: normal;
		text-align: center;
		white-space: normal;
		overflow-wrap: anywhere;

		> span {
			display: -webkit-box;
			overflow: hidden;
			-webkit-box-orient: vertical;
			-webkit-line-clamp: 3;
		}

		&:hover,
		&:focus {
			background-color: color-mix(
				in srgb,
				var(--color-main-text) 8%,
				transparent
			);
		}
	}

	&__name {
		color: var(--color-text-maxcontrast);
	}
}
</style>
