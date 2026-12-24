<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div v-if="!readOnly || (src && !failed)" class="form-header-image">
		<img
			v-if="src && !failed"
			:src="src"
			:alt="headerImage?.alt ?? ''"
			class="form-header-image__image"
			referrerpolicy="no-referrer"
			@error="failed = true" />

		<div
			v-if="!readOnly"
			class="form-header-image__fields"
			role="group"
			:aria-label="t('forms', 'Header image')">
			<NcNoteCard v-if="src && failed" type="warning">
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
			<NcNoteCard v-if="editable" type="warning" showAlert>
				{{
					t(
						'forms',
						'Everyone who can open this form can use this share link to change or delete the file. To prevent this, share the file with a link that only allows viewing.',
					)
				}}
			</NcNoteCard>
			<NcTextField
				ref="urlField"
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
				:maxlength="maxStringLengths?.headerImageUrl"
				placeholder="https://"
				:modelValue="url"
				@update:modelValue="onUrlInput"
				@paste="address.onPaste"
				@blur="address.commit()"
				@keydown.enter="onUrlEnter" />
			<NcButton
				class="form-header-image__library"
				variant="secondary"
				@click="pickerOpen = true">
				{{ t('forms', 'Choose from library') }}
			</NcButton>
			<HeaderImagePicker
				v-model:open="pickerOpen"
				:selected="library"
				@select="onPick" />
			<NcTextField
				v-if="headerImage"
				:label="t('forms', 'Description for screen readers')"
				:helperText="
					t('forms', 'Leave it empty if the image is only decorative.')
				"
				:maxlength="maxStringLengths?.headerImageAlt"
				:disabled="invalid"
				:modelValue="alt"
				@update:modelValue="onAltChange"
				@blur="saveAlt.flush()" />
			<NcButton
				class="form-header-image__remove"
				variant="tertiary"
				@click="onRemove">
				<template #icon>
					<NcIconSvgWrapper :svg="IconRemoveMedia" />
				</template>
				{{ t('forms', 'Remove header image') }}
			</NcButton>
		</div>
	</div>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsHeaderImage, FormsLibraryImage } from '../types/Entities.d.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import debounce from 'debounce'
import { computed, defineComponent, onBeforeUnmount, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import HeaderImagePicker from './HeaderImagePicker.vue'
import IconRemoveMedia from '../../img/symbols/hide_image.svg?raw'
import { useMediaAddressInput } from '../composables/useMediaAddressInput.ts'
import { INPUT_DEBOUNCE_MS } from '../models/Constants.ts'
import { getShareToken, toHeaderImageSrc } from '../utils/MediaSrc.ts'

export default defineComponent({
	name: 'FormHeaderImage',

	components: {
		HeaderImagePicker,
		NcButton,
		NcIconSvgWrapper,
		NcNoteCard,
		NcTextField,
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
		 * Show the image only, without the fields to change it
		 */
		readOnly: {
			type: Boolean,
			default: false,
		},

		/**
		 * Whether the server rejected the last address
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

	setup(props, { emit, expose }) {
		const url = ref(props.headerImage?.url ?? '')
		const alt = ref(props.headerImage?.alt ?? '')
		const library = ref(props.headerImage?.library ?? '')
		const pickerOpen = ref(false)
		const committedUrl = ref(url.value)
		const failed = ref(false)
		let unmounted = false
		const urlField = ref<{ focus: () => void } | null>(null)

		const src = computed(() =>
			toHeaderImageSrc(props.headerImage, { x: 1600, y: 1600 }),
		)
		const editable = computed(() => props.headerImage?.editable === true)
		const invalid = computed(
			() =>
				url.value !== ''
				&& (props.rejected || getShareToken(url.value) === null),
		)
		watch(src, () => {
			failed.value = false
		})

		/**
		 * Save the committed address with the entered description, or else the picked library image; an empty
		 * address without a library image removes the image
		 */
		function save(): void {
			if (committedUrl.value === '') {
				emit(
					'update:headerImage',
					library.value
						? { library: library.value, alt: alt.value || null }
						: null,
				)
			} else if (getShareToken(committedUrl.value) !== null) {
				emit('update:headerImage', {
					url: committedUrl.value,
					alt: alt.value || null,
				})
			}
		}

		const saveAlt = debounce(() => {
			if (!props.rejected || committedUrl.value === '') {
				save()
			}
		}, INPUT_DEBOUNCE_MS)

		watch(
			() => props.rejected,
			(rejected) => {
				if (rejected && committedUrl.value === '' && library.value) {
					library.value = props.headerImage?.library ?? ''
					alt.value = props.headerImage?.alt ?? ''
					showError(
						t(
							'forms',
							'This image is no longer available in the library. Choose another one or remove it.',
						),
					)
				}
			},
		)
		onBeforeUnmount(() => {
			unmounted = true
			saveAlt.clear()
		})

		/**
		 * Save the entered address once it differs from the last committed one, or again while it differs from the
		 * stored one after a save that failed
		 *
		 * @param retry whether to send an address that is not stored again
		 */
		function commitUrl(retry: boolean): void {
			if (unmounted) {
				return
			}
			if (
				url.value !== committedUrl.value
				|| (retry && url.value !== (props.headerImage?.url ?? ''))
			) {
				committedUrl.value = url.value
				if (getShareToken(url.value) !== null) {
					library.value = ''
				}
				saveAlt.clear()
				save()
			}
		}

		const address = useMediaAddressInput(commitUrl)

		/**
		 * @param value the new address
		 */
		function onUrlInput(value: string | number): void {
			url.value = String(value).trim()
			address.onInput(url.value)
		}

		/**
		 * Load the image again and commit the address, also one whose save failed
		 */
		function onUrlEnter(): void {
			failed.value = false
			address.commit(true)
		}

		/**
		 * @param value the new description
		 */
		function onAltChange(value: string | number): void {
			alt.value = String(value)
			saveAlt()
		}

		/**
		 * Show a library image instead of the address, with its description for screen readers
		 *
		 * @param image the picked library image
		 */
		function onPick(image: FormsLibraryImage): void {
			pickerOpen.value = false
			address.cancel()
			saveAlt.clear()
			url.value = ''
			committedUrl.value = ''
			library.value = image.name
			alt.value = image.alt
			failed.value = false
			save()
		}

		/**
		 * Remove the image and close the fields
		 */
		function onRemove(): void {
			saveAlt.clear()
			address.cancel()
			emit('remove')
		}

		expose({
			/**
			 * Move the focus to the address field
			 */
			focus: () => urlField.value?.focus(),
		})

		return {
			address,
			alt,
			editable,
			failed,
			IconRemoveMedia,
			invalid,
			library,
			onAltChange,
			onPick,
			onRemove,
			onUrlEnter,
			onUrlInput,
			pickerOpen,
			saveAlt,
			src,
			t,
			url,
			urlField,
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

	&__fields {
		display: flex;
		flex-direction: column;
		gap: 8px;
	}

	&__library,
	&__remove {
		align-self: flex-start;
	}
}
</style>
