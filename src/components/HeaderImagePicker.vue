<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcDialog
		:open="open"
		:name="t('forms', 'Choose a header image')"
		size="large"
		@update:open="$emit('update:open', $event)">
		<NcLoadingIcon v-if="loading" :size="44" />
		<NcNoteCard v-else-if="failed" type="error">
			{{ t('forms', 'The header images could not be loaded.') }}
		</NcNoteCard>
		<ul v-else class="header-image-picker">
			<li v-for="image in images" :key="image.name">
				<button
					type="button"
					class="header-image-picker__image"
					:aria-pressed="image.name === selected ? 'true' : 'false'"
					@click="$emit('select', image)">
					<img
						:src="toHeaderImagePreviewSrc(image.name)"
						alt=""
						loading="lazy" />
					<span>{{ image.title }}</span>
				</button>
			</li>
		</ul>
	</NcDialog>
</template>

<script lang="ts">
import type { FormsLibraryImage } from '../types/Entities.d.ts'

import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { defineComponent, ref, watch } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import logger from '../utils/Logger.ts'
import { toHeaderImagePreviewSrc } from '../utils/MediaSrc.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'

export default defineComponent({
	name: 'HeaderImagePicker',

	components: {
		NcDialog,
		NcLoadingIcon,
		NcNoteCard,
	},

	props: {
		/**
		 * Whether the dialog is shown
		 */
		open: {
			type: Boolean,
			default: false,
		},

		/**
		 * The file name of the library image the form shows, if any
		 */
		selected: {
			type: String,
			default: '',
		},
	},

	emits: ['update:open', 'select'],

	setup(props) {
		const images = ref<FormsLibraryImage[]>([])
		const loading = ref(false)
		const failed = ref(false)

		watch(
			() => props.open,
			async (open) => {
				if (!open || loading.value) {
					return
				}
				loading.value = true
				failed.value = false
				try {
					images.value = OcsResponse2Data<FormsLibraryImage[]>(
						await axios.get(
							generateOcsUrl('apps/forms/api/v3/header-images'),
						),
					)
				} catch (error) {
					logger.error('Error while loading the header images', { error })
					failed.value = true
				} finally {
					loading.value = false
				}
			},
			{ immediate: true },
		)

		return {
			failed,
			images,
			loading,
			t,
			toHeaderImagePreviewSrc,
		}
	},
})
</script>

<style lang="scss" scoped>
.header-image-picker {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
	gap: 12px;
	padding-block: 4px 12px;

	&__image {
		display: flex;
		flex-direction: column;
		gap: 4px;
		width: 100%;
		height: auto;
		margin: 0;
		padding: 4px;
		border: 2px solid transparent;
		border-radius: var(--border-radius-large);
		background: none;
		color: var(--color-main-text);
		text-align: start;
		font-weight: normal;
		cursor: pointer;

		&:hover {
			background-color: var(--color-background-hover);
		}

		&:focus-visible {
			outline: 2px solid var(--color-main-text);
			outline-offset: 2px;
		}

		&[aria-pressed='true'] {
			border-color: var(--color-primary-element);
		}

		img {
			display: block;
			width: 100%;
			aspect-ratio: 4 / 1;
			object-fit: cover;
			border-radius: var(--border-radius);
		}
	}
}
</style>
