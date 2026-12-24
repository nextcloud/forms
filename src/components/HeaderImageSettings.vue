<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcSettingsSection
		:name="t('forms', 'Header images')"
		:description="
			t(
				'forms',
				'Images that form editors can pick as header image. A hidden image is no longer offered; forms that show it keep it until their header image is changed.',
			)
		">
		<input
			ref="fileInput"
			type="file"
			class="hidden-visually"
			tabindex="-1"
			aria-hidden="true"
			:accept="ACCEPT"
			@change="onUpload" />
		<NcButton :disabled="uploading" @click="fileInput?.click()">
			{{ t('forms', 'Upload image') }}
		</NcButton>
		<p class="header-image-settings__hint">
			{{
				t(
					'forms',
					'JPEG, PNG, GIF or WebP. Wide images work best, for example 1600 × 400 pixels. The file name is the title until you change it.',
				)
			}}
		</p>
		<NcLoadingIcon v-if="loading" :size="44" />
		<ul v-else class="header-image-settings__images">
			<li v-for="image in images" :key="image.name">
				<img
					:class="{
						'header-image-settings__image--hidden': hidden.includes(
							image.name,
						),
					}"
					:src="toHeaderImagePreviewSrc(image.name)"
					alt="" />
				<NcCheckboxRadioSwitch
					v-if="image.shipped"
					:modelValue="!hidden.includes(image.name)"
					type="switch"
					@update:modelValue="onToggle(image.name, $event)">
					{{ image.title }}
				</NcCheckboxRadioSwitch>
				<div v-else class="header-image-settings__uploaded">
					<div class="header-image-settings__name">
						<span>{{ image.name }}</span>
						<NcButton
							variant="tertiary"
							:aria-label="
								t('forms', 'Delete {title}', { title: image.title })
							"
							@click="onDelete(image)">
							<template #icon>
								<NcIconSvgWrapper :svg="IconDelete" />
							</template>
						</NcButton>
					</div>
					<NcTextField
						v-model="texts[image.name].title"
						:label="t('forms', 'Title')"
						:maxlength="200"
						@blur="onTextsBlur(image)" />
					<NcTextField
						v-model="texts[image.name].alt"
						:label="t('forms', 'Description for screen readers')"
						:maxlength="1024"
						@blur="onTextsBlur(image)" />
				</div>
			</li>
		</ul>
	</NcSettingsSection>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsLibraryImage } from '../types/Entities.d.ts'

import axios, { isAxiosError } from '@nextcloud/axios'
import { getDialogBuilder, showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { defineComponent, onMounted, reactive, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconDelete from '../../img/symbols/delete.svg?raw'
import logger from '../utils/Logger.ts'
import { toHeaderImagePreviewSrc } from '../utils/MediaSrc.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'

const ACCEPT = 'image/jpeg,image/png,image/gif,image/webp'
const API = 'apps/forms/api/v3/header-images'

export default defineComponent({
	name: 'HeaderImageSettings',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcIconSvgWrapper,
		NcLoadingIcon,
		NcSettingsSection,
		NcTextField,
	},

	props: {
		/**
		 * The file names of the shipped images hidden from the picker
		 */
		hidden: {
			type: Array as PropType<string[]>,
			required: true,
		},
	},

	emits: ['update:hidden'],

	setup(props, { emit }) {
		const images = ref<FormsLibraryImage[]>([])
		const loading = ref(true)
		const uploading = ref(false)
		const fileInput = ref<HTMLInputElement | null>(null)
		const texts = reactive<Record<string, { title: string; alt: string }>>({})

		/**
		 * Show the images and fill the title and description fields of the uploaded ones
		 *
		 * @param list the images of the library
		 */
		function setImages(list: FormsLibraryImage[]): void {
			images.value = list
			for (const image of list.filter(({ shipped }) => !shipped)) {
				texts[image.name] ??= { title: image.title, alt: image.alt }
			}
		}

		onMounted(async () => {
			try {
				setImages(
					OcsResponse2Data<FormsLibraryImage[]>(
						await axios.get(generateOcsUrl(API), {
							params: { includeHidden: true },
						}),
					),
				)
			} catch (error) {
				logger.error('Error while loading the header images', { error })
				showError(t('forms', 'The header images could not be loaded.'))
			} finally {
				loading.value = false
			}
		})

		/**
		 * @param name the file name of a shipped image
		 * @param shown whether the picker offers it
		 */
		function onToggle(name: string, shown: boolean): void {
			emit(
				'update:hidden',
				shown
					? props.hidden.filter((hidden) => hidden !== name)
					: [...props.hidden, name],
			)
		}

		/**
		 * Upload the chosen file and add it to the list
		 */
		async function onUpload(): Promise<void> {
			const file = fileInput.value?.files?.[0]
			if (!file) {
				return
			}
			const data = new FormData()
			data.append('image', file)
			uploading.value = true
			try {
				const image = OcsResponse2Data<FormsLibraryImage>(
					await axios.post(generateOcsUrl(API), data),
				)
				setImages([...images.value, image])
			} catch (error) {
				logger.error('Error while uploading a header image', { error })
				showError(
					(isAxiosError(error) && error.response?.data?.ocs?.meta?.message)
						|| t('forms', 'The image could not be uploaded.'),
				)
			} finally {
				uploading.value = false
				fileInput.value!.value = ''
			}
		}

		/**
		 * Save the title and description of an uploaded image once they were changed
		 *
		 * @param image the uploaded image
		 */
		async function onTextsBlur(image: FormsLibraryImage): Promise<void> {
			const { title, alt } = texts[image.name]!
			if (title === image.title && alt === image.alt) {
				return
			}
			try {
				const saved = OcsResponse2Data<FormsLibraryImage>(
					await axios.patch(
						generateOcsUrl(API + '/{name}', { name: image.name }),
						{ title, alt },
					),
				)
				images.value = images.value.map((item) =>
					item.name === saved.name ? saved : item,
				)
			} catch (error) {
				logger.error('Error while saving the texts of a header image', {
					error,
				})
				showError(
					(isAxiosError(error) && error.response?.data?.ocs?.meta?.message)
						|| t(
							'forms',
							'The title and description could not be saved.',
						),
				)
			}
		}

		/**
		 * Ask before deleting an uploaded image, telling how many forms show it
		 *
		 * @param image the uploaded image
		 */
		async function onDelete(image: FormsLibraryImage): Promise<void> {
			const url = generateOcsUrl(API + '/{name}', { name: image.name })
			let forms: number
			try {
				forms = OcsResponse2Data<{ forms: number }>(
					await axios.get(url + '/usage'),
				).forms
			} catch (error) {
				logger.error('Error while counting the forms of a header image', {
					error,
				})
				showError(t('forms', 'The image could not be deleted.'))
				return
			}
			let confirmed = false
			await getDialogBuilder(t('forms', 'Delete header image'))
				.setText(
					forms === 0
						? t(
								'forms',
								'No form shows {title}. Delete it?',
								{ title: image.title },
								{ escape: false, sanitize: false },
							)
						: n(
								'forms',
								'%n form shows {title} as header image and will show none after it is deleted. Delete it?',
								'%n forms show {title} as header image and will show none after it is deleted. Delete it?',
								forms,
								{ title: image.title },
								{ escape: false, sanitize: false },
							),
				)
				.setButtons([
					{ label: t('forms', 'Cancel'), callback: () => {} },
					{
						label: t('forms', 'Delete'),
						variant: 'error',
						callback: () => {
							confirmed = true
						},
					},
				])
				.build()
				.show()
				.catch(() => {})
			if (!confirmed) {
				return
			}
			try {
				await axios.delete(url)
				images.value = images.value.filter(({ name }) => name !== image.name)
				delete texts[image.name]
			} catch (error) {
				logger.error('Error while deleting a header image', { error })
				showError(t('forms', 'The image could not be deleted.'))
			}
		}

		return {
			ACCEPT,
			fileInput,
			IconDelete,
			images,
			loading,
			onDelete,
			onTextsBlur,
			onToggle,
			onUpload,
			t,
			texts,
			toHeaderImagePreviewSrc,
			uploading,
		}
	},
})
</script>

<style lang="scss" scoped>
.header-image-settings {
	&__hint {
		margin-block: 4px 12px;
		color: var(--color-text-maxcontrast);
	}

	&__images {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
		gap: 12px;

		img {
			display: block;
			width: 100%;
			aspect-ratio: 4 / 1;
			object-fit: cover;
			border-radius: var(--border-radius);
		}
	}

	&__image--hidden {
		filter: grayscale(1);
	}

	&__uploaded {
		display: flex;
		flex-direction: column;
		gap: 4px;
	}

	&__name {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 4px;
		min-height: var(--default-clickable-area);

		span {
			overflow-wrap: anywhere;
		}
	}
}
</style>
