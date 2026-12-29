<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<ul class="template-cards" :class="{ 'template-cards--row': row }">
		<li class="template-cards__item">
			<div
				class="template-cards__preview template-cards__blank"
				aria-hidden="true">
				<NcIconSvgWrapper :svg="FormsIcon" :size="40" />
			</div>
			<button
				type="button"
				class="template-cards__button"
				@click="$emit('choose', 'blank')">
				{{ t('forms', 'Blank form') }}
			</button>
		</li>
		<li v-for="card in cards" :key="card.id" class="template-cards__item">
			<FormPreview class="template-cards__preview" :form="card" />
			<button
				type="button"
				class="template-cards__button"
				:title="card.name ? `${card.title}\n${card.name}` : card.title"
				@click="$emit('choose', card.template)">
				<span dir="auto">{{ card.title }}</span>
				<span v-if="card.name" class="template-cards__name" dir="auto">
					{{ card.name }}
				</span>
			</button>
		</li>
		<li v-if="row && templates?.length === 0" class="template-cards__item">
			<div
				class="template-cards__preview template-cards__blank"
				aria-hidden="true">
				<NcIconSvgWrapper :svg="IconUpload" :size="40" />
			</div>
			<button
				type="button"
				class="template-cards__button"
				@click="$emit('import')">
				{{ t('forms', 'Import form') }}
			</button>
		</li>
		<li v-else-if="row && templates" class="template-cards__item">
			<div
				class="template-cards__preview template-cards__all"
				aria-hidden="true">
				<NcLoadingIcon v-if="loading" :size="40" />
				<img v-else :src="AllTemplatesImage" alt="" />
			</div>
			<button
				type="button"
				class="template-cards__button"
				:aria-busy="loading"
				@click="$emit('showAll')">
				{{ t('forms', 'All templates') }}
			</button>
		</li>
	</ul>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsTemplate } from '../types/Entities.d.ts'

import { t } from '@nextcloud/l10n'
import { computed, defineComponent } from 'vue'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import FormPreview from './FormPreview.vue'
import AllTemplatesImage from '../../img/all_templates.svg'
import FormsIcon from '../../img/forms-dark.svg?raw'
import IconUpload from '../../img/symbols/upload.svg?raw'
import { getShareToken } from '../utils/MediaSrc.ts'

/**
 * Cards to create a new form blank or from a template
 */
export default defineComponent({
	name: 'TemplateCards',

	components: {
		FormPreview,
		NcIconSvgWrapper,
		NcLoadingIcon,
	},

	props: {
		/** The templates to offer, null until they are loaded */
		templates: {
			type: Array as PropType<FormsTemplate[] | null>,
			default: null,
		},

		/**
		 * Show the cards of at most four templates in a single row that ends with a card for all templates,
		 * or with one to import a form if there are no templates.
		 * It needs a parent that is a size container and leaves out the templates without room.
		 */
		row: {
			type: Boolean,
			default: false,
		},

		/** Whether all templates are being loaded */
		loading: {
			type: Boolean,
			default: false,
		},
	},

	emits: {
		/**
		 * A card was chosen
		 *
		 * @param choice The template, or 'blank' for a form without one.
		 */
		choose: (choice: FormsTemplate | 'blank') =>
			choice === 'blank' || typeof choice === 'object',

		import: () => true,
		showAll: () => true,
	},

	setup(props) {
		/** The templates with the file name where the title is not unique, and only with header images of this server */
		const cards = computed(() =>
			props.templates?.map((template) => {
				const { headerImage } = template
				const isLocalImage =
					headerImage?.library || getShareToken(headerImage?.url ?? '')
				return {
					id: template.id,
					template,
					color: template.color,
					headerImage: isLocalImage ? headerImage : null,
					title: template.title || t('forms', 'New form'),
					name: props.templates?.some(
						({ id, title }) =>
							id !== template.id && title === template.title,
					)
						? template.name
						: '',
				}
			}),
		)

		return { AllTemplatesImage, cards, FormsIcon, IconUpload, t }
	},
})
</script>

<style scoped lang="scss">
.template-cards {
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
			background-color: var(--color-background-hover);
		}
	}

	&__name {
		color: var(--color-text-maxcontrast);
	}

	&__all {
		display: flex;
		align-items: center;
		justify-content: center;
		aspect-ratio: 16 / 9;
		border-radius: var(--border-radius-large);
		background-image: linear-gradient(
			to right,
			var(--color-background-dark),
			var(--color-background-darker)
		);
		overflow: hidden;

		img {
			width: 100%;
			height: 100%;
			object-fit: cover;
		}
	}

	&--row {
		--cards: 6;
		grid-template-columns: none;
		grid-auto-flow: column;
		grid-auto-columns: min(
			320px,
			(100cqi - var(--default-grid-baseline)) / var(--cards) - 3 *
				var(--default-grid-baseline)
		);
		gap: calc(3 * var(--default-grid-baseline));
	}

	@for $cards from 5 through 2 {
		@container (width < #{($cards + 1) * 216px + 4px}) {
			&--row {
				--cards: #{$cards};
			}

			&--row &__item:nth-child(n + #{$cards}):not(:last-child) {
				display: none;
			}
		}
	}

	&--row &__preview {
		inset-block-start: calc(2 * var(--default-grid-baseline));
		inset-inline: calc(2 * var(--default-grid-baseline));
		width: auto;
	}

	&--row &__button {
		align-items: flex-start;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-container, var(--border-radius-large));
		text-align: start;

		> span {
			-webkit-line-clamp: 2;
		}
	}
}
</style>
