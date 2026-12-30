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
		<input
			ref="replaceInput"
			type="file"
			class="hidden-visually"
			tabindex="-1"
			aria-hidden="true"
			:accept="replaceAccept"
			@change="onReplace" />
		<NcLoadingIcon v-if="loading" :size="44" />
		<template v-else>
			<section
				v-for="group in groups"
				:key="group.id"
				class="header-image-settings__group"
				:aria-labelledby="`header-image-settings-${group.id}`">
				<div class="header-image-settings__heading">
					<h3 :id="`header-image-settings-${group.id}`">
						{{ group.name }}
					</h3>
					<NcCheckboxRadioSwitch
						v-if="group.id === 'shipped'"
						:modelValue="allowShipped"
						:loading="allowShippedLoading"
						type="switch"
						@update:modelValue="$emit('update:allowShipped', $event)">
						{{ t('forms', 'Offer shipped images') }}
					</NcCheckboxRadioSwitch>
					<NcButton
						v-if="group.id === 'uploaded'"
						:disabled="uploading"
						@click="fileInput?.click()">
						<template #icon>
							<NcLoadingIcon v-if="uploading" :size="20" />
							<NcIconSvgWrapper v-else :svg="IconUpload" />
						</template>
						{{ t('forms', 'Upload image') }}
					</NcButton>
				</div>
				<p class="header-image-settings__hint">
					{{ group.hint }}
				</p>
				<ul v-if="group.images.length" class="header-image-settings__images">
					<li
						v-for="image in group.images"
						:key="image.name"
						class="header-image-settings__card">
						<div class="header-image-settings__preview">
							<img
								:class="{
									'header-image-settings__image--hidden':
										hidden.includes(image.name),
								}"
								:src="toHeaderImagePreviewSrc(image.name)"
								alt="" />
							<span
								v-if="hidden.includes(image.name)"
								class="header-image-settings__badge"
								aria-hidden="true">
								<NcIconSvgWrapper
									:svg="IconHidden"
									:size="16"
									inline />
								<span class="header-image-settings__badge-text">
									{{ t('forms', 'Hidden') }}
								</span>
							</span>
						</div>
						<div class="header-image-settings__title">
							<NcCheckboxRadioSwitch
								:modelValue="!hidden.includes(image.name)"
								type="switch"
								@update:modelValue="onToggle(image.name, $event)">
								<span
									class="header-image-settings__name"
									:title="image.title">
									{{ image.title }}
								</span>
							</NcCheckboxRadioSwitch>
							<NcActions
								v-if="!image.shipped"
								:aria-label="
									t(
										'forms',
										'Actions for {title}',
										{ title: image.title },
										{ escape: false, sanitize: false },
									)
								">
								<NcActionButton
									closeAfterClick
									@click="openEdit(image)">
									<template #icon>
										<NcIconSvgWrapper :svg="IconEdit" />
									</template>
									{{ t('forms', 'Edit header image') }}
								</NcActionButton>
								<NcActionButton
									class="action--error"
									closeAfterClick
									@click="onDelete(image)">
									<template #icon>
										<NcIconSvgWrapper :svg="IconDelete" />
									</template>
									{{ t('forms', 'Delete header image') }}
								</NcActionButton>
							</NcActions>
						</div>
						<p class="header-image-settings__alt">
							{{ image.alt }}
						</p>
						<p v-if="!image.shipped" class="header-image-settings__file">
							{{
								t(
									'forms',
									'File: {name}',
									{ name: image.name },
									{ escape: false, sanitize: false },
								)
							}}
						</p>
					</li>
				</ul>
			</section>
		</template>

		<NcDialog
			v-model:open="editOpen"
			:name="
				t(
					'forms',
					'Edit {title}',
					{ title: editing?.title ?? '' },
					{ escape: false, sanitize: false },
				)
			"
			size="normal"
			isForm
			@submit="onSaveEdit">
			<div v-if="editing" class="header-image-settings__edit">
				<div class="header-image-settings__preview">
					<img :src="toHeaderImagePreviewSrc(editing.name)" alt="" />
					<NcButton
						class="header-image-settings__replace"
						variant="tertiary"
						:disabled="replacing"
						@click="replaceInput?.click()">
						<template #icon>
							<NcLoadingIcon v-if="replacing" :size="20" />
							<NcIconSvgWrapper v-else :svg="IconReplace" />
						</template>
						{{ t('forms', 'Replace file') }}
					</NcButton>
				</div>
				<p class="header-image-settings__hint">
					{{
						t(
							'forms',
							'Replacing keeps the file name {name}, so pick an image with the file extension {extensions}. Forms that show it show the new file.',
							{ name: editing.name, extensions: replaceExtensions },
							{ escape: false, sanitize: false },
						)
					}}
				</p>
				<NcTextField
					v-model="editDraft.title"
					:label="t('forms', 'Title')"
					:maxlength="200" />
				<NcTextField
					v-model="editDraft.alt"
					:label="t('forms', 'Description for screen readers')"
					:maxlength="1024" />
			</div>
			<template #actions>
				<NcButton @click="editOpen = false">
					{{ t('forms', 'Cancel') }}
				</NcButton>
				<NcButton type="submit" variant="primary">
					{{ t('forms', 'Save') }}
				</NcButton>
			</template>
		</NcDialog>
	</NcSettingsSection>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsLibraryImage } from '../types/Entities.d.ts'

import axios, { isAxiosError } from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, defineComponent, nextTick, onMounted, reactive, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconDelete from '../../img/symbols/delete.svg?raw'
import IconEdit from '../../img/symbols/edit.svg?raw'
import IconReplace from '../../img/symbols/swap_horiz.svg?raw'
import IconUpload from '../../img/symbols/upload.svg?raw'
import IconHidden from '../../img/symbols/visibility_off.svg?raw'
import confirmDestructive, { focusMenuButton } from '../utils/ConfirmDestructive.ts'
import logger from '../utils/Logger.ts'
import {
	renewHeaderImageVersion,
	toHeaderImagePreviewSrc,
} from '../utils/MediaSrc.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'

const ACCEPT = 'image/jpeg,image/png,image/gif,image/webp'
const EXTENSIONS = [['jpg', 'jpeg'], ['png'], ['gif'], ['webp']]
const API = 'apps/forms/api/v3/header-images'

export default defineComponent({
	name: 'HeaderImageSettings',

	components: {
		NcActionButton,
		NcActions,
		NcButton,
		NcCheckboxRadioSwitch,
		NcDialog,
		NcIconSvgWrapper,
		NcLoadingIcon,
		NcSettingsSection,
		NcTextField,
	},

	props: {
		/**
		 * The file names of the images hidden from the picker
		 */
		hidden: {
			type: Array as PropType<string[]>,
			required: true,
		},

		/**
		 * Whether the picker offers the shipped images
		 */
		allowShipped: {
			type: Boolean,
			required: true,
		},

		/**
		 * Whether the setting of offering the shipped images is being saved
		 */
		allowShippedLoading: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['update:hidden', 'update:allowShipped'],

	setup(props, { emit }) {
		const images = ref<FormsLibraryImage[]>([])
		const loading = ref(true)
		const uploading = ref(false)
		const fileInput = ref<HTMLInputElement | null>(null)
		const replaceInput = ref<HTMLInputElement | null>(null)
		const replacing = ref(false)
		const editOpen = ref(false)
		const editing = ref<FormsLibraryImage | null>(null)
		const editDraft = reactive({ title: '', alt: '' })

		const groups = computed(() => [
			{
				id: 'uploaded',
				name: t('forms', 'Uploaded'),
				hint: t(
					'forms',
					'JPEG, PNG, GIF or WebP. Wide images work best, for example 1600 × 400 pixels. The file name is the title until you change it.',
				),
				images: images.value.filter(({ shipped }) => !shipped),
			},
			{
				id: 'shipped',
				name: t('forms', 'Shipped with Forms'),
				hint: props.allowShipped
					? t(
							'forms',
							'Their titles and descriptions are translated into the language of each user.',
						)
					: t(
							'forms',
							'Turned off: form editors are offered none of them, also none that later versions of Forms add. Forms that show one keep it until their header image is changed.',
						),
				images: props.allowShipped
					? images.value.filter(({ shipped }) => shipped)
					: [],
			},
		])
		const replaceExtensionList = computed(() => {
			const extension =
				editing.value?.name.split('.').pop()?.toLowerCase() ?? ''
			return EXTENSIONS.find((list) => list.includes(extension)) ?? [extension]
		})
		const replaceAccept = computed(() =>
			replaceExtensionList.value.map((extension) => `.${extension}`).join(','),
		)
		const replaceExtensions = computed(() =>
			replaceExtensionList.value
				.map((extension) => `.${extension}`)
				.join(', '),
		)

		/**
		 * Show the uploaded images by name, then the shipped ones
		 *
		 * @param list the images of the library
		 */
		function setImages(list: FormsLibraryImage[]): void {
			const uploaded = list
				.filter(({ shipped }) => !shipped)
				.sort((a, b) =>
					a.name.localeCompare(b.name, undefined, {
						numeric: true,
						sensitivity: 'base',
					}),
				)
			images.value = [...uploaded, ...list.filter(({ shipped }) => shipped)]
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
		 * @param name the file name of an image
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
		 * Open the dialog to edit the title, description and file of an uploaded image
		 *
		 * @param image the uploaded image
		 */
		function openEdit(image: FormsLibraryImage): void {
			focusMenuButton()
			editing.value = image
			editDraft.title = image.title
			editDraft.alt = image.alt
			editOpen.value = true
		}

		/**
		 * Save the title and description of the edited image if they were changed
		 */
		async function onSaveEdit(): Promise<void> {
			const image = editing.value
			if (!image) {
				return
			}
			const { title, alt } = editDraft
			if (title === image.title && alt === image.alt) {
				editOpen.value = false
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
				editOpen.value = false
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
		 * Replace the file of the edited image with the chosen one, if its extension matches the file name
		 */
		async function onReplace(): Promise<void> {
			const file = replaceInput.value?.files?.[0]
			const image = editing.value
			replaceInput.value!.value = ''
			if (!file || !image) {
				return
			}
			const extension = file.name.split('.').pop()?.toLowerCase() ?? ''
			if (!replaceExtensionList.value.includes(extension)) {
				showError(
					t(
						'forms',
						'"{file}" cannot replace {name}. Choose an image with the file extension {extensions}.',
						{
							file: file.name,
							name: image.name,
							extensions: replaceExtensions.value,
						},
						{ escape: false, sanitize: false },
					),
				)
				return
			}
			const data = new FormData()
			data.append('image', file)
			replacing.value = true
			try {
				await axios.post(
					generateOcsUrl(API + '/{name}', { name: image.name }),
					data,
				)
				renewHeaderImageVersion(image.name)
			} catch (error) {
				logger.error('Error while replacing a header image', { error })
				showError(
					(isAxiosError(error) && error.response?.data?.ocs?.meta?.message)
						|| t('forms', 'The image could not be replaced.'),
				)
			} finally {
				replacing.value = false
			}
		}

		/**
		 * Ask before deleting an uploaded image, telling how many forms show it. Deleting it
		 * moves the focus to the actions of the image next to it, or to the upload button.
		 *
		 * @param image the uploaded image
		 */
		async function onDelete(image: FormsLibraryImage): Promise<void> {
			focusMenuButton()
			const card = document.activeElement?.closest('li')
			const group = card?.closest('section')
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
			const confirmed = await confirmDestructive({
				name: t('forms', 'Delete header image'),
				text:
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
				labelConfirm: t('forms', 'Delete'),
				labelReject: t('forms', 'Cancel'),
			})
			if (!confirmed) {
				return
			}
			try {
				await axios.delete(url)
				const next =
					card?.nextElementSibling ?? card?.previousElementSibling ?? group
				images.value = images.value.filter(({ name }) => name !== image.name)
				if (props.hidden.includes(image.name)) {
					emit(
						'update:hidden',
						props.hidden.filter((hidden) => hidden !== image.name),
					)
				}
				await nextTick()
				if (document.activeElement === document.body) {
					next?.querySelector('button')?.focus()
				}
			} catch (error) {
				logger.error('Error while deleting a header image', { error })
				showError(t('forms', 'The image could not be deleted.'))
			}
		}

		return {
			ACCEPT,
			editDraft,
			editing,
			editOpen,
			fileInput,
			groups,
			IconDelete,
			IconEdit,
			IconHidden,
			IconReplace,
			IconUpload,
			loading,
			onDelete,
			onReplace,
			onSaveEdit,
			onToggle,
			onUpload,
			openEdit,
			toHeaderImagePreviewSrc,
			replaceAccept,
			replaceExtensions,
			replaceInput,
			replacing,
			t,
			uploading,
		}
	},
})
</script>

<style lang="scss" scoped>
.header-image-settings {
	&__group + &__group {
		margin-block-start: calc(var(--default-grid-baseline) * 6);
	}

	&__heading {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: calc(var(--default-grid-baseline) * 2);

		h3 {
			margin: 0;
			font-weight: bold;
		}
	}

	&__hint {
		margin-block: 4px 12px;
		color: var(--color-text-maxcontrast);
	}

	&__images {
		display: grid;
		grid-template-columns: repeat(
			auto-fill,
			minmax(calc(var(--default-clickable-area) * 6), 1fr)
		);
		gap: calc(var(--default-grid-baseline) * 3);
	}

	&__card {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
		padding: calc(var(--default-grid-baseline) * 2);
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-container, var(--border-radius-large));
	}

	&__preview {
		position: relative;

		img {
			display: block;
			width: 100%;
			aspect-ratio: 4 / 1;
			object-fit: cover;
			border-radius: var(--border-radius-large);
		}
	}

	&__image--hidden {
		filter: grayscale(1);
	}

	&__badge {
		position: absolute;
		inset-block-start: var(--default-grid-baseline);
		inset-inline-end: var(--default-grid-baseline);
		display: inline-flex;
		align-items: center;
		gap: var(--default-grid-baseline);
		padding-block: 2px;
		max-width: calc(100% - var(--default-grid-baseline) * 2);
		box-sizing: border-box;
		padding-inline: calc(var(--default-grid-baseline) * 1.75)
			calc(var(--default-grid-baseline) * 2);
		border-radius: var(--border-radius-pill);
		background-color: var(--color-main-background-blur);
		backdrop-filter: var(--filter-background-blur);
		color: var(--color-main-text);
		font-size: var(--font-size-small);
		font-weight: bold;
	}

	&__badge .icon-vue {
		position: relative;
		inset-block-start: 0.5px;
	}

	&__badge-text {
		position: relative;
		inset-block-start: 1px;
		min-width: 0;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	&__title {
		display: flex;
		align-items: center;
		gap: var(--default-grid-baseline);

		.checkbox-radio-switch {
			flex: 1;
			min-width: 0;
			margin-inline-start: calc(var(--default-grid-baseline) * -2);
		}
	}

	&__name {
		display: -webkit-box;
		-webkit-box-orient: vertical;
		-webkit-line-clamp: 2;
		line-clamp: 2;
		overflow: hidden;
		overflow-wrap: anywhere;
	}

	&__alt {
		display: -webkit-box;
		-webkit-box-orient: vertical;
		-webkit-line-clamp: 2;
		line-clamp: 2;
		overflow: hidden;
		color: var(--color-text-maxcontrast);
	}

	&__file {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
		overflow-wrap: anywhere;
	}

	&__edit {
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 3);
		margin-block-end: calc(var(--default-grid-baseline) * 3.5);

		.header-image-settings__hint {
			margin: calc(var(--default-grid-baseline) * -2) 0 0;
		}
	}

	&__preview &__replace.button-vue {
		position: absolute;
		inset-block-start: calc(var(--default-grid-baseline) * 2);
		inset-inline-end: calc(var(--default-grid-baseline) * 2);
		background-color: var(--color-main-background-blur);
		backdrop-filter: var(--filter-background-blur);

		&:hover:not(:disabled),
		&:focus-visible {
			background-color: var(--color-background-hover);
		}
	}
}
</style>
