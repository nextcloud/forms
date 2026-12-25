<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcDialog
		:open="open"
		:name="t('forms', 'Choose a header image')"
		size="large"
		isForm
		@submit="onUse"
		@update:open="$emit('update:open', $event)">
		<div class="header-image-picker">
			<NcRadioGroup
				v-model="source"
				:label="t('forms', 'Source of the header image')"
				hideLabel>
				<NcRadioGroupButton value="library" :label="t('forms', 'Library')" />
				<NcRadioGroupButton
					value="link"
					:label="t('forms', 'Link from Files')" />
			</NcRadioGroup>

			<template v-if="source === 'library'">
				<NcLoadingIcon v-if="loading" :size="44" />
				<NcNoteCard v-else-if="failed" type="error">
					{{ t('forms', 'The header images could not be loaded.') }}
				</NcNoteCard>
				<ul v-else class="header-image-picker__images">
					<li v-for="image in images" :key="image.name">
						<button
							type="button"
							class="header-image-picker__image"
							:aria-pressed="image.name === picked ? 'true' : 'false'"
							@click="picked = image.name"
							@dblclick="onUse">
							<span class="header-image-picker__frame">
								<img
									:src="toHeaderImagePreviewSrc(image.name)"
									alt=""
									loading="lazy" />
								<NcIconSvgWrapper
									v-if="image.name === picked"
									class="header-image-picker__check"
									:svg="IconCheck"
									:size="16" />
							</span>
							<span
								class="header-image-picker__title"
								:title="image.title">
								{{ image.title }}
							</span>
						</button>
					</li>
				</ul>
			</template>

			<template v-else>
				<NcTextField
					:label="t('forms', 'Link of the header image')"
					:helperText="
						invalid
							? t(
									'forms',
									'Use the public share link of an image from this instance, without a password and with downloads allowed.',
								)
							: t(
									'forms',
									'Share an image publicly in Files and paste its link. Wide images work best, for example 1600 × 400 pixels; the image is cropped to that shape.',
								)
					"
					:error="invalid"
					:aria-invalid="invalid ? 'true' : undefined"
					:maxlength="maxUrlLength"
					placeholder="https://"
					:modelValue="link"
					@update:modelValue="onLinkInput" />
				<div v-if="previewSrc" class="header-image-picker__preview">
					<span>{{ t('forms', 'Preview, cropped as on the form') }}</span>
					<img
						v-if="!previewFailed"
						:src="previewSrc"
						alt=""
						referrerpolicy="no-referrer"
						@error="previewFailed = true" />
					<NcNoteCard v-else type="warning">
						{{
							t(
								'forms',
								'The header image could not be loaded. Check that its share still exists and allows downloads.',
							)
						}}
					</NcNoteCard>
				</div>
			</template>
		</div>

		<template #actions>
			<NcButton @click="$emit('update:open', false)">
				{{ t('forms', 'Cancel') }}
			</NcButton>
			<NcButton type="submit" variant="primary" :disabled="!usable">
				{{ t('forms', 'Use image') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script lang="ts">
import type { FormsLibraryImage } from '../types/Entities.d.ts'

import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, defineComponent, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconCheck from '../../img/symbols/check.svg?raw'
import logger from '../utils/Logger.ts'
import {
	getShareToken,
	toHeaderImagePreviewSrc,
	toHeaderImageSrc,
} from '../utils/MediaSrc.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'

export default defineComponent({
	name: 'HeaderImagePicker',

	components: {
		NcButton,
		NcDialog,
		NcIconSvgWrapper,
		NcLoadingIcon,
		NcNoteCard,
		NcRadioGroup,
		NcRadioGroupButton,
		NcTextField,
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

		/**
		 * The share link the form shows, or the one the server rejected last
		 */
		url: {
			type: String,
			default: '',
		},

		/**
		 * Whether the server rejected the share link given as url
		 */
		rejected: {
			type: Boolean,
			default: false,
		},

		/**
		 * The length limit of the share link
		 */
		maxUrlLength: {
			type: Number,
			default: undefined,
		},
	},

	emits: ['update:open', 'select', 'link'],

	setup(props, { emit }) {
		const images = ref<FormsLibraryImage[]>([])
		const loading = ref(false)
		const failed = ref(false)
		const source = ref<'library' | 'link'>('library')
		const picked = ref('')
		const link = ref('')
		const previewFailed = ref(false)

		const linkValid = computed(() => getShareToken(link.value) !== null)
		const invalid = computed(
			() =>
				link.value !== ''
				&& (!linkValid.value
					|| (props.rejected && link.value === props.url)),
		)
		const previewSrc = computed(() =>
			linkValid.value && !invalid.value
				? toHeaderImageSrc({ url: link.value }, { x: 1600, y: 1600 })
				: '',
		)
		const usable = computed(() =>
			source.value === 'library'
				? picked.value !== ''
				: linkValid.value && !invalid.value,
		)
		watch(previewSrc, () => {
			previewFailed.value = false
		})

		/**
		 * Load the library images
		 */
		async function loadImages(): Promise<void> {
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
		}

		watch(
			() => props.open,
			(open) => {
				if (!open) {
					return
				}
				source.value = props.url ? 'link' : 'library'
				picked.value = props.selected
				link.value = props.url
				previewFailed.value = false
				if (!loading.value) {
					loadImages()
				}
			},
			{ immediate: true },
		)

		/**
		 * @param value the entered share link
		 */
		function onLinkInput(value: string | number): void {
			link.value = String(value).trim()
		}

		/**
		 * Hand over the picked library image or the entered share link and close the dialog; an unchanged choice
		 * only closes it
		 */
		function onUse(): void {
			if (!usable.value) {
				return
			}
			if (source.value === 'library') {
				const image = images.value.find(({ name }) => name === picked.value)
				if (image && image.name !== props.selected) {
					emit('select', image)
				}
			} else if (link.value !== props.url || props.rejected) {
				emit('link', link.value)
			}
			emit('update:open', false)
		}

		return {
			failed,
			IconCheck,
			images,
			invalid,
			link,
			loading,
			onLinkInput,
			onUse,
			picked,
			previewFailed,
			previewSrc,
			source,
			t,
			toHeaderImagePreviewSrc,
			usable,
		}
	},
})
</script>

<style lang="scss" scoped>
.header-image-picker {
	display: flex;
	flex-direction: column;
	gap: 16px;
	padding-block: 4px 12px;

	&__images {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
		gap: 12px;

		> li {
			min-width: 0;
		}
	}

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
			font-weight: bold;
		}

		img {
			display: block;
			width: 100%;
			aspect-ratio: 4 / 1;
			object-fit: cover;
			border-radius: var(--border-radius);
		}
	}

	&__title {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	&__frame {
		position: relative;
		display: block;
	}

	&__check {
		position: absolute;
		inset: 0;
		margin: auto;
		width: 24px;
		height: 24px;
		border-radius: 50%;
		background-color: var(--color-primary-element);
		color: var(--color-primary-element-text);
		box-shadow: 0 0 0 2px var(--color-main-background);
	}

	&__preview {
		display: flex;
		flex-direction: column;
		gap: 4px;
		color: var(--color-text-maxcontrast);

		img {
			display: block;
			width: 100%;
			aspect-ratio: 4 / 1;
			object-fit: cover;
			border-radius: var(--border-radius-large);
		}
	}
}
</style>
