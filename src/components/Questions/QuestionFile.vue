<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<Question
		ref="rootElement"
		v-bind="questionProps"
		:titlePlaceholder="answerType.titlePlaceholder"
		:warningInvalid="answerType.warningInvalid"
		:errorMessage="errorMessage"
		v-on="commonListeners">
		<template #actions>
			<template v-if="!allowedFileTypesDialogOpened">
				<NcActionButton isMenu @click="allowedFileTypesDialogOpened = true">
					<template #icon>
						<NcIconSvgWrapper :svg="IconFileDocumentAlert" />
					</template>
					{{ allowedFileTypesLabel }}
				</NcActionButton>

				<NcActionInput
					type="number"
					:modelValue="maxAllowedFilesCount"
					labelOutside
					:label="t('forms', 'Maximum number of files')"
					:showTrailingButton="false"
					@update:modelValue="onMaxAllowedFilesCountInput" />

				<NcActionInput
					type="number"
					:modelValue="maxFileSizeValue"
					labelOutside
					:showTrailingButton="false"
					:label="t('forms', 'Maximum file size')"
					@update:modelValue="onMaxFileSizeValueInput" />

				<NcActionInput
					type="multiselect"
					:modelValue="maxFileSizeUnit"
					:options="availableUnits"
					:aria-label-combobox="t('forms', 'File size unit')"
					required
					:clearable="false"
					:searchable="false"
					@update:modelValue="onMaxFileSizeUnitInput" />
			</template>

			<template v-else>
				<NcActionSeparator />

				<NcActionButton @click="allowedFileTypesDialogOpened = false">
					<template #icon>
						<NcIconSvgWrapper :svg="IconChevronLeft" />
					</template>
					{{ t('forms', 'Allow only specific file types') }}
				</NcActionButton>

				<NcActionCheckbox
					v-for="({ label: fileTypeLabel }, fileType) in fileTypes"
					:key="fileType"
					:modelValue="allowedFileTypes.includes(fileType)"
					:value="fileType"
					class="file-type-checkbox"
					@update:modelValue="onAllowedFileTypesChange(fileType, $event)">
					{{ fileTypeLabel }}
				</NcActionCheckbox>

				<NcActionInput
					key="allowed-file-extensions-multiselect"
					:label="t('forms', 'Custom file extensions')"
					:aria-label-combobox="t('forms', 'Custom file extensions')"
					type="multiselect"
					multiple
					taggable
					:modelValue="allowedFileExtensions"
					@option:created="onAllowedFileExtensionsAdded"
					@option:deselected="onAllowedFileExtensionsDeleted" />

				<NcActionSeparator />
			</template>
		</template>

		<div
			class="question__content"
			@dragover="onDragOver"
			@dragleave="onDragLeave"
			@drop="onDrop">
			<ul>
				<NcListItem
					v-for="uploadedFile of uploadedFiles"
					:key="uploadedFile.uploadedFileId"
					:name="uploadedFile.fileName"
					compact>
					<template #icon>
						<NcIconSvgWrapper :svg="IconFile" />
					</template>

					<template #actions>
						<NcActionButton
							@click="
								onDeleteUploadedFile(uploadedFile.uploadedFileId)
							">
							<template #icon>
								<NcIconSvgWrapper :svg="IconDelete" />
							</template>
							{{ t('forms', 'Delete') }}
						</NcActionButton>
					</template>
				</NcListItem>
				<NcListItem
					v-for="(activeUpload, index) of activeUploads"
					:key="index"
					:name="activeUpload.name"
					forceDisplayActions
					compact>
					<template #icon>
						<NcLoadingIcon />
					</template>

					<template #subname>
						<div v-if="activeUpload.assembling" class="upload-status">
							<progress
								:aria-label="
									t('forms', 'Assembling file {fileName}', {
										fileName: activeUpload.name,
									})
								" />
							{{ t('forms', 'Assembling file …') }}
						</div>
						<NcProgressBar
							v-else
							:value="activeUpload.progress"
							:aria-label="
								t('forms', 'Upload progress for {fileName}', {
									fileName: activeUpload.name,
								})
							"
							showValue />
					</template>

					<template #actions>
						<NcActionButton
							v-if="activeUpload.upload"
							@click="onCancelUpload(activeUpload)">
							<template #icon>
								<NcIconSvgWrapper :svg="IconClose" />
							</template>
							{{ t('forms', 'Cancel') }}
						</NcActionButton>
					</template>
				</NcListItem>
				<li v-if="uploadedFiles.length < maxAllowedFilesCount">
					<div
						class="question__input-wrapper"
						role="group"
						:aria-labelledby="readOnly ? titleId : undefined"
						:aria-describedby="describedBy"
						:aria-errormessage="hasError ? errorId : undefined"
						:aria-invalid="hasError ? 'true' : undefined">
						<label>
							{{ t('forms', 'Add new file as answer') }}
							<input
								ref="fileInput"
								class="question__file-input"
								type="file"
								:required="isRequired && values.length === 0"
								:disabled="!readOnly"
								:multiple="maxAllowedFilesCount > 1"
								:name="name || undefined"
								:accept="
									accept.length ? accept.join(',') : undefined
								"
								@invalid.prevent="validate"
								@input="onFileInput" />
						</label>
						<NcButton
							class="question__upload-button"
							:aria-label="uploadButtonLabel"
							:disabled="
								!readOnly || values.length >= maxAllowedFilesCount
							"
							variant="tertiary-no-background"
							@click="toggleFileInput">
							<template #icon>
								<NcIconSvgWrapper
									v-if="maxAllowedFilesCount > 1"
									:svg="IconUploadMultiple" />
								<NcIconSvgWrapper v-else :svg="IconUpload" />
							</template>
						</NcButton>
					</div>
				</li>
			</ul>
			<div v-show="isDragover" class="question__drop-area">
				<NcIconSvgWrapper
					v-if="maxAllowedFilesCount > 1"
					:svg="IconUploadMultiple" />
				<NcIconSvgWrapper v-else :svg="IconUpload" />
				{{ t('forms', 'Drop files to upload') }}
			</div>
		</div>
		<template #insert>
			<slot name="insert" />
		</template>
	</Question>
</template>

<script lang="ts">
import type { IUpload, Uploader } from '@nextcloud/files/upload'
import type { UploadedFileValue } from '../../utils/FileUpload.ts'

import IconChevronLeft from '@material-symbols/svg-400/outlined/chevron_left.svg?raw'
import IconClose from '@material-symbols/svg-400/outlined/close.svg?raw'
import IconDelete from '@material-symbols/svg-400/outlined/delete.svg?raw'
import IconFile from '@material-symbols/svg-400/outlined/draft.svg?raw'
import IconFileDocumentAlert from '@material-symbols/svg-400/outlined/quick_reference.svg?raw'
import IconUpload from '@material-symbols/svg-400/outlined/upload.svg?raw'
import IconUploadMultiple from '@material-symbols/svg-400/outlined/upload_file.svg?raw'
import { showError } from '@nextcloud/dialogs'
import { formatFileSize } from '@nextcloud/files'
import { n, t } from '@nextcloud/l10n'
import { computed, defineComponent, onMounted, reactive, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar'
import Question from './Question.vue'
import {
	QUESTION_EMITS,
	QUESTION_PROPS,
	useQuestion,
} from '../../composables/useQuestion.ts'
import fileTypes from '../../models/FileTypes.ts'
import {
	createPublicUploader,
	createUploadShare,
	registerUploadedFile,
	uploadFilesLegacy,
	waitForUploadFinished,
} from '../../utils/FileUpload.ts'
import logger from '../../utils/Logger.ts'

/**
 * A constant object representing file size units in bytes.
 *
 * @example
 * ```typescript
 * const kilobytes = FILE_SIZE_UNITS.kb; // 1024
 * const megabytes = FILE_SIZE_UNITS.mb; // 1048576
 * const gigabytes = FILE_SIZE_UNITS.gb; // 1073741824
 * ```
 */
const FILE_SIZE_UNITS = {
	kb: 1024,
	mb: 1024 ** 2,
	gb: 1024 ** 3,
}

type FileSizeUnit = keyof typeof FILE_SIZE_UNITS

type ActiveUpload = {
	name: string
	progress: number
	// server-side processing without measurable progress, e.g. chunk assembly
	assembling: boolean
	upload?: IUpload
	cancelled: boolean
}

type QuestionFileExtraSettings = {
	allowedFileExtensions?: string[]
	allowedFileTypes?: string[]
	maxAllowedFilesCount?: number
	maxFileSize?: number
}

export default defineComponent({
	name: 'QuestionFile',
	components: {
		NcIconSvgWrapper,
		NcActionButton,
		NcActionCheckbox,
		NcActionInput,
		NcActionSeparator,
		NcButton,
		NcListItem,
		NcLoadingIcon,
		NcProgressBar,
		Question,
	},

	props: QUESTION_PROPS,
	emits: [...QUESTION_EMITS, 'update:values'],

	setup(props, { emit }) {
		const rootElement = ref<{ $el?: HTMLElement } | null>(null)
		const question = useQuestion(props, { emit, rootElement })
		const values = computed<UploadedFileValue[]>(() => {
			return props.values as UploadedFileValue[]
		})
		const extraSettings = computed<QuestionFileExtraSettings>(() => {
			return (
				(props.extraSettings as QuestionFileExtraSettings | undefined) ?? {}
			)
		})
		const fileInput = ref<HTMLInputElement | null>(null)
		const activeUploads = ref<ActiveUpload[]>([])
		const isDragover = ref(false)
		const maxFileSizeUnit = ref<FileSizeUnit>(
			Object.keys(FILE_SIZE_UNITS)[0] as FileSizeUnit,
		)
		const maxFileSizeValue = ref(0)
		const allowedFileTypesDialogOpened = ref(false)

		const availableUnits = computed<FileSizeUnit[]>(() => {
			return Object.keys(FILE_SIZE_UNITS) as FileSizeUnit[]
		})

		const uploadedFiles = computed<UploadedFileValue[]>(() => {
			return values.value
		})

		const maxAllowedFilesCount = computed<number>(() => {
			return extraSettings.value.maxAllowedFilesCount ?? 1
		})

		const uploadButtonLabel = computed<string>(() => {
			return n(
				'forms',
				'Upload a file',
				'Upload files',
				maxAllowedFilesCount.value,
			)
		})

		const canUploadFiles = computed<boolean>(() => {
			return (
				props.readOnly
				&& uploadedFiles.value.length + activeUploads.value.length
					< maxAllowedFilesCount.value
			)
		})

		const allowedFileExtensions = computed<string[]>(() => {
			return extraSettings.value.allowedFileExtensions ?? []
		})

		const allowedFileTypes = computed<string[]>(() => {
			return extraSettings.value.allowedFileTypes ?? []
		})

		const allowedFileTypesLabel = computed<string>(() => {
			const allowedFileTypeLabels: string[] = []
			if (extraSettings.value.allowedFileTypes?.length) {
				allowedFileTypeLabels.push(
					...extraSettings.value.allowedFileTypes.map(
						(type: string) => fileTypes[type].label,
					),
				)
			}

			if (extraSettings.value.allowedFileExtensions?.length) {
				allowedFileTypeLabels.push(
					...extraSettings.value.allowedFileExtensions,
				)
			}
			if (allowedFileTypeLabels.length) {
				return t('forms', 'Allowed file types: {fileTypes}.', {
					fileTypes: allowedFileTypeLabels.join(', '),
				})
			}

			return t('forms', 'All file types are allowed.')
		})

		onMounted(() => {
			if (extraSettings.value.maxFileSize) {
				const maxFileSize = extraSettings.value.maxFileSize
				Object.keys(FILE_SIZE_UNITS).forEach((unit) => {
					const typedUnit = unit as FileSizeUnit
					if (maxFileSize > FILE_SIZE_UNITS[typedUnit]) {
						maxFileSizeUnit.value = typedUnit
					}
				})
				maxFileSizeValue.value =
					maxFileSize / FILE_SIZE_UNITS[maxFileSizeUnit.value]
			}
		})

		const toggleFileInput = (): void => {
			;(fileInput.value as HTMLInputElement | undefined)?.click()
		}

		const onCancelUpload = (activeUpload: ActiveUpload): void => {
			activeUpload.cancelled = true
			activeUpload.upload?.cancel()
		}

		const showUploadError = (error: unknown): void => {
			const errorResponse = (
				error as {
					response?: {
						status?: number
						data?: { ocs?: { meta?: { message?: string } } }
					}
				}
			).response
			const message = errorResponse?.data?.ocs?.meta?.message
			if (errorResponse?.status === 429) {
				showError(
					t(
						'forms',
						'Too many submissions. Please wait a minute and try again.',
					),
				)
			} else if (message) {
				showError(
					t(
						'forms',
						'There was an error during submitting the file: {message}.',
						{ message },
					),
				)
			} else {
				showError(
					t('forms', 'There was an error during submitting the file.'),
				)
			}
		}

		/**
		 * Update an active upload entry from a multipart progress event
		 *
		 * Once the request body was sent the server processes the files, so
		 * the entry switches to the indeterminate assembling state.
		 *
		 * @param activeUpload the upload entry to update
		 * @param event the progress event
		 * @param event.loaded bytes transferred so far
		 * @param event.total total bytes to transfer, if known
		 */
		const updateLegacyProgress = (
			activeUpload: ActiveUpload,
			event: { loaded: number; total?: number },
		): void => {
			if (!event.total) {
				return
			}
			activeUpload.progress = Math.min(
				100,
				Math.round((event.loaded / event.total) * 100),
			)
			activeUpload.assembling = event.loaded >= event.total
		}

		// Prop updates are applied asynchronously, so the last emitted values
		// are tracked to not drop files when multiple uploads finish in the
		// same tick
		let emittedValues: UploadedFileValue[] | null = null

		/**
		 * Append a finished upload to the question values
		 *
		 * @param uploadedFile the registered file or `null` for failed uploads
		 */
		const emitUploadedFile = (uploadedFile: UploadedFileValue | null): void => {
			if (uploadedFile === null) {
				return
			}
			emittedValues = [...(emittedValues ?? values.value), uploadedFile]
			emit('update:values', emittedValues)
		}

		/**
		 * Upload a single file to the upload share and register it
		 *
		 * Falls back to the legacy multipart endpoint if the WebDAV upload
		 * fails. Returns `null` for cancelled or failed files.
		 *
		 * @param uploader uploader targeting the upload share
		 * @param shareToken token of the upload share
		 * @param file file to upload
		 */
		const uploadFile = async (
			uploader: Uploader,
			shareToken: string,
			file: File,
		): Promise<UploadedFileValue | null> => {
			const activeUpload = reactive<ActiveUpload>({
				name: file.name,
				progress: 0,
				assembling: false,
				cancelled: false,
			})
			activeUploads.value.push(activeUpload)

			try {
				// resolves once the upload is scheduled, the returned upload
				// tracks progress and completion via its events
				const upload = await uploader.upload(`/${file.name}`, file)
				activeUpload.upload = upload
				if (activeUpload.cancelled) {
					upload.cancel()
				}
				upload.addEventListener('progress', () => {
					if (upload.totalBytes > 0) {
						activeUpload.progress = Math.min(
							100,
							Math.round(
								(upload.uploadedBytes / upload.totalBytes) * 100,
							),
						)
						// chunks are assembled once all bytes were sent
						activeUpload.assembling =
							upload.uploadedBytes >= upload.totalBytes
					}
				})

				if (!(await waitForUploadFinished(upload))) {
					throw new Error(
						activeUpload.cancelled
							? 'Upload cancelled'
							: 'Upload failed',
					)
				}

				activeUpload.assembling = true
				return await registerUploadedFile(
					props.formId,
					props.id,
					shareToken,
					file.name,
				)
			} catch (error) {
				if (activeUpload.cancelled) {
					return null
				}

				logger.warn(
					'WebDAV upload failed, falling back to multipart upload',
					{ error },
				)
				activeUpload.progress = 0
				activeUpload.assembling = false
				try {
					const [uploadedFile] = await uploadFilesLegacy(
						props.formId,
						props.id,
						[file],
						(event) => updateLegacyProgress(activeUpload, event),
					)
					return activeUpload.cancelled ? null : (uploadedFile ?? null)
				} catch (legacyError) {
					logger.error('Error while uploading the file', {
						error: legacyError,
					})
					showUploadError(legacyError)
					return null
				}
			} finally {
				activeUploads.value.splice(
					activeUploads.value.indexOf(activeUpload),
					1,
				)
			}
		}

		/**
		 * Validate and upload the given files
		 *
		 * @param files files to validate and upload
		 */
		const handleFiles = async (files: File[]): Promise<void> => {
			const remainingCount =
				maxAllowedFilesCount.value
				- uploadedFiles.value.length
				- activeUploads.value.length
			if (files.length > remainingCount) {
				showError(
					t(
						'forms',
						'This question allows a maximum of {maxAllowedFilesCount} files.',
						{ maxAllowedFilesCount: maxAllowedFilesCount.value },
					),
				)
				files = files.slice(0, Math.max(remainingCount, 0))
				if (files.length === 0) {
					return
				}
			}

			let fileInvalid = false
			files.forEach((file) => {
				if (
					extraSettings.value.maxFileSize
					&& extraSettings.value.maxFileSize > 0
					&& file.size > extraSettings.value.maxFileSize
				) {
					showError(
						t(
							'forms',
							'The file {fileName} is too large. The maximum file size is {maxFileSize}.',
							{
								fileName: file.name,
								maxFileSize: formatFileSize(
									extraSettings.value.maxFileSize,
								),
							},
						),
					)

					fileInvalid = true
				}
			})

			if (fileInvalid) {
				return
			}

			// reset the emission base when no uploads are in flight, so a
			// stale base does not carry over between batches
			if (activeUploads.value.length === 0) {
				emittedValues = null
			}
			try {
				const shareToken = await createUploadShare(props.formId, props.id)
				const uploader = await createPublicUploader(shareToken)

				// emit each file as soon as its upload finished
				await Promise.all(
					files.map((file) =>
						uploadFile(uploader, shareToken, file).then(
							emitUploadedFile,
						),
					),
				)
			} catch (error) {
				logger.warn(
					'Could not create upload share, falling back to multipart upload',
					{ error },
				)
				// the legacy endpoint uploads all files in a single request,
				// so the entries share the same progress
				const batchUploads = files.map((file) =>
					reactive<ActiveUpload>({
						name: file.name,
						progress: 0,
						assembling: false,
						cancelled: false,
					}),
				)
				activeUploads.value.push(...batchUploads)
				try {
					;(
						await uploadFilesLegacy(
							props.formId,
							props.id,
							files,
							(event) =>
								batchUploads.forEach((batchUpload) =>
									updateLegacyProgress(batchUpload, event),
								),
						)
					).forEach(emitUploadedFile)
				} catch (legacyError) {
					logger.error('Error while uploading the files', {
						error: legacyError,
					})
					showUploadError(legacyError)
				} finally {
					batchUploads.forEach((batchUpload) =>
						activeUploads.value.splice(
							activeUploads.value.indexOf(batchUpload),
							1,
						),
					)
				}
			}
		}

		const onFileInput = async (): Promise<void> => {
			const currentInput = fileInput.value
			if (!currentInput?.files) {
				return
			}

			const files = [...currentInput.files]
			currentInput.value = ''

			await handleFiles(files)
		}

		let dragoverTimer: ReturnType<typeof setTimeout> | undefined

		const onDragOver = (event: DragEvent): void => {
			// needed to keep the drag/drop events chain working
			event.preventDefault()

			if (
				canUploadFiles.value
				&& event.dataTransfer?.types.includes('Files')
			) {
				isDragover.value = true

				// Firefox may not emit a dragleave event, so the state is
				// reset when the continuous dragover events stop
				// https://bugzilla.mozilla.org/show_bug.cgi?id=656164
				clearTimeout(dragoverTimer)
				dragoverTimer = setTimeout(() => (isDragover.value = false), 1000)
			}
		}

		const onDragLeave = (event: DragEvent): void => {
			// only reset when leaving the drop zone, not when entering
			// a child element, to avoid flickering
			const currentTarget = event.currentTarget as HTMLElement
			if (!currentTarget.contains(event.relatedTarget as Node | null)) {
				isDragover.value = false
			}
		}

		const onDrop = async (event: DragEvent): Promise<void> => {
			isDragover.value = false
			clearTimeout(dragoverTimer)

			if (!event.dataTransfer?.types.includes('Files')) {
				return
			}
			event.preventDefault()
			event.stopPropagation()

			if (!canUploadFiles.value) {
				return
			}
			await handleFiles([...(event.dataTransfer.files ?? [])])
		}

		const onMaxAllowedFilesCountInput = (
			maxAllowedFilesCountValue: number | string,
		): void => {
			question.onExtraSettingsChange({
				maxAllowedFilesCount: parseInt(
					String(maxAllowedFilesCountValue),
					10,
				),
			})
		}

		const onMaxFileSizeValueInput = (
			newMaxFileSizeValue: number | string,
		): void => {
			maxFileSizeValue.value = Number(newMaxFileSizeValue)
			const maxFileSize = Math.round(
				Number(newMaxFileSizeValue) * FILE_SIZE_UNITS[maxFileSizeUnit.value],
			)

			question.onExtraSettingsChange({ maxFileSize })
		}

		const onMaxFileSizeUnitInput = (newMaxFileSizeUnit: FileSizeUnit): void => {
			maxFileSizeUnit.value = newMaxFileSizeUnit
			const maxFileSize = Math.round(
				maxFileSizeValue.value * FILE_SIZE_UNITS[newMaxFileSizeUnit],
			)

			question.onExtraSettingsChange({ maxFileSize })
		}

		const onAllowedFileTypesChange = (
			fileType: string,
			allowed: boolean,
		): void => {
			let allowedFileTypesList = extraSettings.value.allowedFileTypes ?? []

			if (allowed) {
				allowedFileTypesList.push(fileType)
			} else {
				allowedFileTypesList = allowedFileTypesList.filter(
					(type) => type !== fileType,
				)
			}

			question.onExtraSettingsChange({
				allowedFileTypes: allowedFileTypesList,
			})
		}

		const onAllowedFileExtensionsAdded = (fileExtension: string): void => {
			const allowedFileExtensionsList =
				extraSettings.value.allowedFileExtensions ?? []
			allowedFileExtensionsList.push(fileExtension)
			question.onExtraSettingsChange({
				allowedFileExtensions: allowedFileExtensionsList,
			})
		}

		const onAllowedFileExtensionsDeleted = (fileExtension: string): void => {
			let allowedFileExtensionsList =
				extraSettings.value.allowedFileExtensions ?? []
			allowedFileExtensionsList = allowedFileExtensionsList.filter(
				(extension) => extension !== fileExtension,
			)

			question.onExtraSettingsChange({
				allowedFileExtensions: allowedFileExtensionsList,
			})
		}

		const onDeleteUploadedFile = (uploadedFileId: number | string): void => {
			// emittedValues may contain files not yet visible in props
			const remainingValues = (emittedValues ?? values.value).filter(
				(value) => value.uploadedFileId !== uploadedFileId,
			)
			emittedValues = remainingValues

			emit('update:values', remainingValues)
		}

		const validate = async (): Promise<boolean> => {
			if (activeUploads.value.length > 0) {
				question.errorMessage.value = t(
					'forms',
					'Please wait until the file has been uploaded.',
				)
				return false
			}

			if (props.isRequired && uploadedFiles.value.length === 0) {
				question.errorMessage.value = t(
					'forms',
					'You must answer this question',
				)
				return false
			}

			question.errorMessage.value = null
			return true
		}

		return {
			...question,
			rootElement,
			values,
			IconChevronLeft,
			IconClose,
			IconDelete,
			IconFile,
			IconFileDocumentAlert,
			IconUpload,
			IconUploadMultiple,
			t,
			fileInput,
			fileTypes,
			activeUploads,
			isDragover,
			maxFileSizeUnit,
			maxFileSizeValue,
			allowedFileTypesDialogOpened,
			availableUnits,
			uploadedFiles,
			maxAllowedFilesCount,
			uploadButtonLabel,
			allowedFileExtensions,
			allowedFileTypes,
			allowedFileTypesLabel,
			toggleFileInput,
			onCancelUpload,
			onFileInput,
			onDragOver,
			onDragLeave,
			onDrop,
			onMaxAllowedFilesCountInput,
			onMaxFileSizeValueInput,
			onMaxFileSizeUnitInput,
			onAllowedFileTypesChange,
			onAllowedFileExtensionsAdded,
			onAllowedFileExtensionsDeleted,
			onDeleteUploadedFile,
			validate,
		}
	},
})
</script>

<style scoped lang="scss">
.upload-status {
	display: flex;
	align-items: center;
	gap: calc(2 * var(--default-grid-baseline));

	progress {
		flex-grow: 1;
		height: var(--default-grid-baseline);
		border: none;
		accent-color: var(--color-primary-element);
	}
}

.file-type-checkbox {
	margin-inline-start: 30px;
}

.question {
	&__content {
		position: relative;
	}

	&__drop-area {
		position: absolute;
		inset: 0;
		z-index: 10;
		display: flex;
		align-items: center;
		justify-content: center;
		gap: calc(2 * var(--default-grid-baseline));
		color: var(--color-primary-element);
		background: var(--color-primary-element-light);
		border: 2px dashed var(--color-primary-element);
		border-radius: var(--border-radius-element, var(--border-radius-large));
		opacity: 0.9;
		// keep the overlay from triggering dragleave flicker
		pointer-events: none;
	}

	&--editable {
		.question__input-wrapper {
			margin-inline-start: -13px;
		}
	}

	&__input-wrapper {
		--focus-offset: calc(
			(var(--border-width-input-focused, 2px) - var(--border-width-input, 2px))
		);
		box-sizing: border-box;
		display: flex;
		align-items: center;
		justify-content: space-between;
		border: var(--border-width-input, 2px) solid var(--color-border-dark);
		border-radius: var(--border-radius-element, var(--border-radius-large));
		padding-inline: calc(3 * var(--default-grid-baseline)) var(--focus-offset);
		padding-block: var(--focus-offset);
		height: var(--default-clickable-area);
		width: 100%;
		max-width: 300px;
		position: relative;

		label {
			color: var(--color-text-maxcontrast);

			&:has(input:disabled) {
				cursor: default;
			}

			&:has(input:enabled)::after {
				content: '';
				position: absolute;
				inset: 0;
				cursor: pointer;
			}
		}

		&:hover,
		&:focus-within {
			border-color: var(--color-main-text);
			border-width: var(--border-width-input-focused, 2px);
			padding-block: 0;
			padding-inline: calc(
					3 * var(--default-grid-baseline) - var(--focus-offset)
				)
				0;
		}
	}

	&__upload-button {
		position: relative;
		z-index: 1;
	}

	&__file-input {
		height: 1px;
		inset-block-start: 0;
		inset-inline-start: 0;
		opacity: 0 !important;
		pointer-events: none;
		position: absolute;
		width: 1px;
	}
}
</style>
