<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<img
		v-if="readOnly && src && !failed"
		:src="src"
		:alt="headerImage?.alt ?? ''"
		class="form-header-image form-header-image__image"
		referrerpolicy="no-referrer"
		@error="failed = true" />

	<div
		v-else-if="!readOnly"
		class="form-header-image"
		:class="{ 'form-header-image--empty': !headerImage }">
		<div
			v-if="headerImage"
			ref="frame"
			class="form-header-image__frame"
			role="group"
			:aria-label="t('forms', 'Header image')">
			<img
				v-if="src && !failed"
				:src="src"
				:alt="headerImage.alt ?? ''"
				class="form-header-image__image"
				referrerpolicy="no-referrer"
				@error="failed = true" />
			<div
				v-else
				class="form-header-image__image form-header-image__missing" />
			<div class="form-header-image__actions">
				<NcButton
					class="form-header-image__overlay"
					variant="tertiary"
					:aria-label="compact ? t('forms', 'Change') : undefined"
					:title="compact ? t('forms', 'Change') : undefined"
					@click="openPicker">
					<template #icon>
						<NcIconSvgWrapper :svg="IconChange" />
					</template>
					<template v-if="!compact">
						{{ t('forms', 'Change') }}
					</template>
				</NcButton>
				<NcButton
					class="form-header-image__overlay"
					variant="tertiary"
					:aria-label="t('forms', 'Remove header image')"
					:title="t('forms', 'Remove header image')"
					@click="onRemove">
					<template #icon>
						<NcIconSvgWrapper :svg="IconRemoveMedia" />
					</template>
				</NcButton>
			</div>
			<NcButton
				ref="altButton"
				class="form-header-image__overlay form-header-image__alt"
				variant="tertiary"
				:aria-label="compact ? t('forms', 'Alt text') : undefined"
				:title="compact ? t('forms', 'Alt text') : undefined"
				@click="openAltDialog">
				<template #icon>
					<NcIconSvgWrapper :svg="IconEdit" />
				</template>
				<template v-if="!compact">
					{{ t('forms', 'Alt text') }}
				</template>
			</NcButton>
		</div>

		<NcNoteCard v-if="headerImage && src && failed" type="warning">
			{{
				library
					? t(
							'forms',
							'This image is no longer available in the library. Choose another one or remove it.',
						)
					: t(
							'forms',
							'The header image could not be loaded. Check that its share still exists and allows downloads.',
						)
			}}
		</NcNoteCard>
		<NcNoteCard v-if="src && !failed && headerImage?.alt == null" type="info">
			{{
				t(
					'forms',
					'The header image has no description for screen readers. Add one with "Alt text", or mark the image as decorative there.',
				)
			}}
		</NcNoteCard>
		<NcNoteCard v-if="editable" type="warning" showAlert>
			{{
				t(
					'forms',
					'Everyone who can open this form can use this share link to change or delete the file. To prevent this, share the file with a link that only allows viewing.',
				)
			}}
		</NcNoteCard>

		<HeaderImagePicker
			v-model:open="pickerOpen"
			:selected="library"
			:url="pickerUrl"
			:rejected="rejected && pickerUrl === submittedUrl"
			:maxUrlLength="maxStringLengths?.headerImageUrl"
			@select="onPick"
			@link="onLink" />

		<NcDialog
			v-model:open="altOpen"
			:name="t('forms', 'Alt text')"
			size="small"
			isForm
			@submit="onSaveAlt">
			<MediaDescription
				v-model:alt="altDraft"
				isImage
				:maxlength="maxStringLengths?.headerImageAlt" />
			<template #actions>
				<NcButton @click="altOpen = false">
					{{ t('forms', 'Cancel') }}
				</NcButton>
				<NcButton type="submit" variant="primary">
					{{ t('forms', 'Save') }}
				</NcButton>
			</template>
		</NcDialog>
	</div>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsHeaderImage, FormsLibraryImage } from '../types/Entities.d.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, defineComponent, onBeforeUnmount, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import HeaderImagePicker from './HeaderImagePicker.vue'
import MediaDescription from './MediaDescription.vue'
import IconEdit from '../../img/symbols/edit.svg?raw'
import IconRemoveMedia from '../../img/symbols/hide_image.svg?raw'
import IconChange from '../../img/symbols/swap_horiz.svg?raw'
import { toHeaderImageSrc } from '../utils/MediaSrc.ts'

const COMPACT_WIDTH = 480

export default defineComponent({
	name: 'FormHeaderImage',

	components: {
		HeaderImagePicker,
		MediaDescription,
		NcButton,
		NcDialog,
		NcIconSvgWrapper,
		NcNoteCard,
	},

	props: {
		/**
		 * The stored header image, or null for none
		 */
		headerImage: {
			type: Object as PropType<FormsHeaderImage | null>,
			default: null,
		},

		/**
		 * Show the image only, without the buttons to change it
		 */
		readOnly: {
			type: Boolean,
			default: false,
		},

		/**
		 * Whether the server rejected the last header image
		 */
		rejected: {
			type: Boolean,
			default: false,
		},

		/**
		 * The length limits of the address and the description
		 */
		maxStringLengths: {
			type: Object as PropType<Record<string, number> | null>,
			default: null,
		},
	},

	emits: ['update:headerImage', 'remove'],

	setup(props, { emit }) {
		const failed = ref(false)
		const pickerOpen = ref(false)
		const altOpen = ref(false)
		const altDraft = ref<string | null>(null)
		const submittedUrl = ref('')
		const submittedLibrary = ref(false)
		const frame = ref<HTMLElement | null>(null)
		const altButton = ref<{ $el: HTMLElement } | null>(null)
		const compact = ref(false)
		const resizeObserver = new ResizeObserver(([entry]) => {
			compact.value = entry!.contentRect.width < COMPACT_WIDTH
		})
		watch(frame, (element, previous) => {
			if (previous) {
				resizeObserver.unobserve(previous)
			}
			if (element) {
				resizeObserver.observe(element)
			}
		})
		onBeforeUnmount(() => resizeObserver.disconnect())

		const src = computed(() =>
			toHeaderImageSrc(props.headerImage, { x: 1600, y: 1600 }),
		)
		const library = computed(() => props.headerImage?.library ?? '')
		const editable = computed(() => props.headerImage?.editable === true)
		const pickerUrl = computed(() =>
			props.rejected && !submittedLibrary.value
				? submittedUrl.value
				: (props.headerImage?.url ?? ''),
		)
		watch(src, () => {
			failed.value = false
		})

		watch(
			() => props.rejected,
			(rejected) => {
				if (!rejected) {
					return
				}
				if (submittedLibrary.value) {
					showError(
						t(
							'forms',
							'This image is no longer available in the library. Choose another one or remove it.',
						),
					)
				} else {
					pickerOpen.value = true
				}
			},
		)

		/**
		 * Open the dialog to choose the header image
		 */
		function openPicker(): void {
			pickerOpen.value = true
		}

		/**
		 * Show a library image with its description for screen readers
		 *
		 * @param image the picked library image
		 */
		function onPick(image: FormsLibraryImage): void {
			submittedLibrary.value = true
			emit('update:headerImage', {
				library: image.name,
				alt: image.alt || null,
			})
		}

		/**
		 * Show the image of a public share link, keeping the description of an image from a link before
		 *
		 * @param url the share link
		 */
		function onLink(url: string): void {
			submittedLibrary.value = false
			submittedUrl.value = url
			emit('update:headerImage', {
				url,
				alt: props.headerImage?.url ? props.headerImage.alt || null : null,
			})
		}

		/**
		 * Open the dialog to describe the image
		 */
		function openAltDialog(): void {
			altDraft.value = props.headerImage?.alt ?? null
			altOpen.value = true
		}

		/**
		 * Store the entered description with the shown image
		 */
		function onSaveAlt(): void {
			altOpen.value = false
			const image = props.headerImage
			if (!image) {
				return
			}
			const alt = altDraft.value && (altDraft.value.trim() || null)
			submittedLibrary.value = Boolean(image.library)
			submittedUrl.value = image.url ?? ''
			emit(
				'update:headerImage',
				image.library
					? { library: image.library, alt }
					: { url: image.url, alt },
			)
		}

		/**
		 * Remove the image
		 */
		function onRemove(): void {
			emit('remove')
		}

		/**
		 * Move the focus to the button to describe the shown image
		 */
		function focus(): void {
			altButton.value?.$el.focus()
		}

		return {
			altButton,
			altDraft,
			altOpen,
			compact,
			editable,
			failed,
			focus,
			frame,
			IconChange,
			IconEdit,
			IconRemoveMedia,
			library,
			onLink,
			onPick,
			onRemove,
			onSaveAlt,
			openAltDialog,
			openPicker,
			pickerOpen,
			pickerUrl,
			src,
			submittedUrl,
			t,
		}
	},
})
</script>

<style lang="scss" scoped>
.form-header-image {
	display: flex;
	flex-direction: column;
	gap: 8px;

	&__image {
		display: block;
		width: 100%;
		aspect-ratio: 4 / 1;
		object-fit: cover;
		border-radius: var(--border-radius-large);
	}

	&__missing {
		background-color: var(--color-background-dark);
	}

	&--empty {
		display: contents;
	}

	&__frame {
		position: relative;
	}

	&__actions {
		position: absolute;
		inset-block-start: 8px;
		inset-inline-end: 8px;
		display: flex;
		gap: 4px;
	}

	&__frame &__alt {
		position: absolute;
		inset-block-end: 8px;
		inset-inline-start: 8px;
	}

	&__frame &__overlay.button-vue {
		background-color: var(--color-main-background-blur);
		backdrop-filter: var(--filter-background-blur);

		&:hover:not(:disabled),
		&:focus-visible {
			background-color: var(--color-background-hover);
		}
	}
}
</style>
