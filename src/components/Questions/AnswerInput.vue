<!--
  - SPDX-FileCopyrightText: 2020 John Molakvoæ (skjnldsv) <skjnldsv@protonmail.com>
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<li
		class="question__item"
		:class="{
			'question__item--menu-open': isMenuOpen,
			'question__item--with-target': !!$slots.default,
			'question__item--with-media-button': allowMedia && !answer.local,
			'question__item--with-media': showMedia,
			'question__item--with-actions': !answer.local,
		}"
		@focusout="handleTabbing">
		<div class="question__field">
			<NcIconSvgWrapper
				v-if="!isDropdown"
				:svg="pseudoIcon"
				inline
				class="question__item__pseudoInput" />
			<input
				ref="input"
				v-model="localText"
				:aria-label="ariaLabel"
				:placeholder="placeholder"
				class="question__input"
				:class="{ 'question__input--shifted': !isDropdown }"
				:maxlength="maxOptionLength"
				type="text"
				@input="debounceOnInput"
				@keydown.delete="deleteEntry"
				@keydown.enter.prevent="onEnter"
				@compositionstart="onCompositionStart"
				@compositionend="onCompositionEnd" />
			<!-- Actions for reordering the option  -->
			<div v-if="!answer.local" class="option__actions option__actions--move">
				<NcButton
					v-if="allowMedia"
					:aria-label="
						t('forms', 'Image for option {index}', { index: index + 1 })
					"
					:aria-pressed="showMedia ? 'true' : 'false'"
					variant="tertiary"
					@click="showMedia ? removeMedia() : addMedia()">
					<template #icon>
						<NcIconSvgWrapper
							:svg="showMedia ? IconRemoveMedia : IconAddMedia" />
					</template>
				</NcButton>
				<NcActions
					:id="optionDragMenuId"
					v-model:open="isMenuOpen"
					:container="`#${optionDragMenuId}`"
					:aria-label="t('forms', 'Option actions')"
					class="option__drag-handle"
					variant="tertiary-no-background">
					<template #icon>
						<NcIconSvgWrapper :svg="IconDragIndicator" />
					</template>
					<NcActionButton
						ref="buttonOptionUp"
						:disabled="index === 0"
						@click="onMoveUp">
						<template #icon>
							<NcIconSvgWrapper :svg="IconArrowUp" />
						</template>
						{{ t('forms', 'Move option up') }}
					</NcActionButton>
					<NcActionButton
						ref="buttonOptionDown"
						:disabled="index === maxIndex"
						@click="onMoveDown">
						<template #icon>
							<NcIconSvgWrapper :svg="IconArrowDown" />
						</template>
						{{ t('forms', 'Move option down') }}
					</NcActionButton>
					<NcActionInput
						class="technical-name"
						:label="t('forms', 'Technical name of the option')"
						:labelOutside="false"
						:placeholder="suggestedName"
						:showTrailingButton="!localName && !!suggestedName"
						:trailingButtonLabel="
							t('forms', 'Use the suggested name {name}', {
								name: suggestedName,
							})
						"
						:modelValue="localName"
						:error="!!nameError"
						:helperText="
							nameError
							|| (!localName && suggestedName
								? t(
										'forms',
										'Press Enter to use the suggested name {name}',
										{
											name: suggestedName,
										},
									)
								: '')
						"
						:aria-invalid="nameError ? 'true' : undefined"
						@update:modelValue="onNameChange"
						@submit="onNameSuggestionAccept">
						<template #icon>
							<NcIconSvgWrapper :svg="IconIdentifier" />
						</template>
						{{ t('forms', 'Technical name') }}
					</NcActionInput>
				</NcActions>
			</div>
			<div v-else class="option__actions">
				<NcButton
					:aria-label="t('forms', 'Add a new answer option')"
					variant="tertiary"
					:disabled="isIMEComposing || !canCreateLocalAnswer"
					@click="createLocalAnswer">
					<template #icon>
						<NcIconSvgWrapper :svg="IconPlus" />
					</template>
				</NcButton>
			</div>
		</div>
		<slot />
		<div v-if="!answer.local" class="option__actions">
			<NcButton
				:aria-label="t('forms', 'Delete answer')"
				variant="tertiary"
				@click="deleteEntry">
				<template #icon>
					<NcIconSvgWrapper :svg="IconDelete" />
				</template>
			</NcButton>
		</div>
		<div
			v-if="showMedia"
			class="option__media"
			role="group"
			:aria-label="
				t('forms', 'Image of option {index}', { index: index + 1 })
			">
			<img
				v-if="mediaSrc && !mediaFailed"
				:src="mediaSrc"
				:alt="media?.alt || ''"
				class="option__media-image"
				referrerpolicy="no-referrer"
				loading="lazy"
				@error="mediaFailed = true" />
			<NcTextField
				ref="mediaUrlField"
				:label="t('forms', 'Address of an image')"
				:helperText="
					t(
						'forms',
						'Images shared publicly from this instance are shown below the option.',
					)
				"
				placeholder="https://"
				:modelValue="mediaUrlInput"
				@update:modelValue="onMediaUrlInput"
				@paste="mediaAddress.onPaste"
				@blur="mediaAddress.commit()"
				@keydown.enter="mediaAddress.commit()" />
			<NcTextField
				v-if="mediaUrlInput"
				:label="t('forms', 'Description for screen readers')"
				:modelValue="media?.alt || ''"
				@update:modelValue="onMediaAltChange" />
			<NcNoteCard v-if="media?.editable" type="warning" showAlert>
				{{
					t(
						'forms',
						'Everyone who can open this form can use this share link to change or delete the file. To prevent this, share the file with a link that only allows viewing.',
					)
				}}
			</NcNoteCard>
			<div role="status">
				<NcNoteCard v-if="isMediaHidden" type="warning">
					{{
						t(
							'forms',
							'This address is not an image shared publicly from this instance, so respondents only see the text of the option.',
						)
					}}
				</NcNoteCard>
			</div>
		</div>
	</li>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsMedia, FormsOption } from '../../types/Entities.d.ts'

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import debounce from 'debounce'
import PQueue from 'p-queue'
import { computed, defineComponent, markRaw, nextTick, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconPlus from '../../../img/symbols/add.svg?raw'
import IconAddMedia from '../../../img/symbols/add_photo_alternate.svg?raw'
import IconIdentifier from '../../../img/symbols/badge.svg?raw'
import IconCheckboxBlankOutline from '../../../img/symbols/check_box_outline_blank.svg?raw'
import IconDelete from '../../../img/symbols/delete.svg?raw'
import IconDragIndicator from '../../../img/symbols/drag_indicator.svg?raw'
import IconRemoveMedia from '../../../img/symbols/hide_image.svg?raw'
import IconArrowDown from '../../../img/symbols/keyboard_arrow_down.svg?raw'
import IconArrowUp from '../../../img/symbols/keyboard_arrow_up.svg?raw'
import IconRadioboxBlank from '../../../img/symbols/radio_button_unchecked.svg?raw'
import IconTableColumn from '../../../img/symbols/view_column.svg?raw'
import IconTableRow from '../../../img/symbols/view_stream.svg?raw'
import { useMediaAddressInput } from '../../composables/useMediaAddressInput.ts'
import { INPUT_DEBOUNCE_MS, OptionType } from '../../models/Constants.ts'
import focusActionItem from '../../utils/FocusActionItem.ts'
import logger from '../../utils/Logger.ts'
import { toMediaSrc } from '../../utils/MediaSrc.ts'
import OcsResponse2Data from '../../utils/OcsResponse2Data.ts'
import {
	suggestTechnicalName,
	technicalNameError,
} from '../../utils/TechnicalName.ts'

export default defineComponent({
	name: 'AnswerInput',

	components: {
		NcIconSvgWrapper,
		NcActions,
		NcActionButton,
		NcActionInput,
		NcButton,
		NcNoteCard,
		NcTextField,
	},

	props: {
		answer: {
			type: Object as PropType<FormsOption>,
			required: true,
		},

		index: {
			type: Number,
			required: true,
		},

		takenNames: {
			type: Array as PropType<string[]>,
			default: () => [],
		},

		formId: {
			type: Number,
			required: true,
		},

		isUnique: {
			type: Boolean,
			required: true,
		},

		isDropdown: {
			type: Boolean,
			default: false,
		},

		isRanking: {
			type: Boolean,
			default: false,
		},

		/**
		 * Whether the option may show an image
		 */
		allowMedia: {
			type: Boolean,
			default: false,
		},

		maxIndex: {
			type: Number,
			required: true,
		},

		maxOptionLength: {
			type: Number,
			required: true,
		},

		optionType: {
			type: String,
			required: true,
		},
	},

	emits: [
		'tabbedOut',
		'createAnswer',
		'update:answer',
		'focusNext',
		'delete',
		'moveDown',
		'moveUp',
	],

	setup(props, { emit }) {
		// markRaw: PQueue relies on private class fields, which break when Vue wraps it in a reactive proxy
		const queue = ref(markRaw(new PQueue({ concurrency: 1 })))
		const input = ref<HTMLInputElement | null>(null)
		const buttonOptionDown = ref<{ $el?: HTMLElement } | null>(null)
		const buttonOptionUp = ref<{ $el?: HTMLElement } | null>(null)
		const isIMEComposing = ref(false)
		const isMenuOpen = ref(false)
		const answer = computed(() => props.answer)
		const localText = ref(answer.value.text ?? '')
		const localName = ref(answer.value.name ?? '')
		const nameError = computed(() =>
			technicalNameError(
				localName.value,
				props.takenNames.filter((name) => name !== answer.value.name),
				['other'],
			),
		)
		const suggestedName = computed(() =>
			suggestTechnicalName(localText.value, props.takenNames, ['other']),
		)
		const media = ref<FormsMedia | null>(answer.value.media ?? null)
		const mediaAdded = ref(!!answer.value.media?.url)
		const mediaPending = ref(false)
		const mediaFailed = ref(false)
		const mediaUrlField = ref<{ focus: () => void } | null>(null)
		const mediaUrlInput = ref(media.value?.url ?? '')
		watch(
			() => media.value?.url,
			(url) => {
				mediaUrlInput.value = url ?? ''
			},
		)
		const showMedia = computed(
			() => props.allowMedia && (mediaAdded.value || !!media.value?.url),
		)
		const mediaSrc = computed(() =>
			media.value?.url && media.value.type === 'image'
				? toMediaSrc(media.value.url, 'image', { x: 640, y: 400 })
				: '',
		)
		const isMediaHidden = computed(
			() =>
				!!media.value?.url
				&& !mediaPending.value
				&& (media.value.type !== 'image' || mediaFailed.value),
		)

		const getInputTarget = (
			event: Event | { target: EventTarget | null },
		): HTMLInputElement | null => {
			return event.target instanceof HTMLInputElement ? event.target : null
		}

		const canCreateLocalAnswer = computed(() => {
			if (answer.value.local) {
				return !!localText.value.trim()
			}
			return !!answer.value.text?.trim()
		})

		const ariaLabel = computed(() => {
			if (answer.value.local) {
				if (props.optionType === OptionType.Column) {
					return t('forms', 'Add a new column')
				}
				if (props.optionType === OptionType.Row) {
					return t('forms', 'Add a new row')
				}

				return t('forms', 'Add a new answer option')
			}

			if (props.optionType === OptionType.Column) {
				return t('forms', 'The text of column {index}', {
					index: props.index + 1,
				})
			}

			if (props.optionType === OptionType.Row) {
				return t('forms', 'The text of row {index}', {
					index: props.index + 1,
				})
			}

			return t('forms', 'The text of option {index}', {
				index: props.index + 1,
			})
		})

		const optionDragMenuId = computed(() => {
			return `q${answer.value.questionId}o${answer.value.id}o${props.optionType}__drag_menu`
		})

		const placeholder = computed(() => {
			if (answer.value.local) {
				if (props.optionType === OptionType.Column) {
					return t('forms', 'Add a new column')
				}

				if (props.optionType === OptionType.Row) {
					return t('forms', 'Add a new row')
				}

				return t('forms', 'Add a new answer option')
			}

			if (props.optionType === OptionType.Column) {
				return t('forms', 'Column number {index}', {
					index: props.index + 1,
				})
			}

			if (props.optionType === OptionType.Row) {
				return t('forms', 'Row number {index}', { index: props.index + 1 })
			}

			return t('forms', 'Answer number {index}', { index: props.index + 1 })
		})

		const pseudoIcon = computed(() => {
			if (answer.value.local) {
				return IconPlus
			}

			if (props.optionType === OptionType.Column) {
				return IconTableColumn
			}

			if (props.optionType === OptionType.Row) {
				return IconTableRow
			}

			if (props.isRanking) {
				return IconDragIndicator
			}

			return props.isUnique ? IconRadioboxBlank : IconCheckboxBlankOutline
		})

		// Keep localText in sync when the parent replaces/updates the answer prop
		watch(
			() => props.answer,
			(newVal: FormsOption) => {
				localText.value = newVal?.text ?? ''
				if (!mediaPending.value) {
					media.value = newVal?.media ?? null
				}
			},
			{ deep: true },
		)

		// As data instead of method, to have a separate debounce per AnswerInput
		const debounceOnInput = debounce((event: InputEvent) => {
			void queue.value.add(() => onInput(event))
		}, INPUT_DEBOUNCE_MS)

		const handleTabbing = (): void => {
			emit('tabbedOut', props.optionType)
		}

		/**
		 * Focus the current answer input.
		 */
		const focus = (): void => {
			input.value?.focus()
		}

		/**
		 * Handle text input change from the form field.
		 *
		 * @param event The input event that triggered the save.
		 */
		async function onInput(
			event: InputEvent | { target: HTMLInputElement; isComposing?: boolean },
		): Promise<void> {
			const target = getInputTarget(event)
			if (!target) {
				return
			}

			if (answer.value.local) {
				localText.value = target.value
				return
			}

			if (!event.isComposing && !isIMEComposing.value && target.value !== '') {
				// clone answer
				const answerCopy = { ...answer.value }
				if (!input.value) {
					return
				}
				answerCopy.text = target.value

				await updateAnswer(answerCopy)

				// Forward changes, but use the current input text to avoid erasing
				// any in-between changes while updating the answer
				answerCopy.text = input.value.value
				emit('update:answer', props.index, answerCopy)
			}
		}

		/**
		 * Handle Enter key: create local answer or move focus
		 *
		 * @param e The keyboard event.
		 */
		const onEnter = (e: KeyboardEvent): void => {
			if (answer.value.local) {
				void createLocalAnswer(e)
				return
			}
			focusNextInput(e)
		}

		/**
		 * Create a new local answer option from the current input value.
		 *
		 * @param e The triggering event, if any.
		 */
		async function createLocalAnswer(
			e?: Event & { isComposing?: boolean },
		): Promise<void> {
			if (isIMEComposing.value || e?.isComposing) {
				return
			}

			const value = localText.value ?? ''
			if (!value.trim()) {
				return
			}

			const answerValue = {
				...answer.value,
				text: value,
				local: false,
			}

			queue.value.pause()
			try {
				// Forward changes, but use current answer.text to avoid erasing
				// any in-between changes while creating the answer
				const newAnswer = await createAnswer(answerValue)
				if (!input.value) {
					return
				}
				newAnswer.text = value
				localText.value = ''
				emit('createAnswer', props.index, newAnswer)
			} finally {
				// Clear pending update tasks (stale PATCHes) before resuming processing
				queue.value.clear()
				queue.value.start()
			}
		}

		/**
		 * Move focus to the next answer input when Enter is pressed.
		 *
		 * @param e The keyboard event.
		 */
		function focusNextInput(e: Event & { isComposing?: boolean }): void {
			if (isIMEComposing.value || e?.isComposing) {
				return
			}
			if (props.index <= props.maxIndex) {
				emit('focusNext', props.index, props.optionType)
			}
		}

		/**
		 * Remove the current option when the delete action is triggered.
		 *
		 * @param e The input or button event.
		 */
		const deleteEntry = async (
			e: Event & { isComposing?: boolean; type: string },
		): Promise<void> => {
			if (isIMEComposing.value || e?.isComposing) {
				return
			}

			if (answer.value.local) {
				return
			}

			if (e.type !== 'click' && (input.value?.value.length ?? 0) !== 0) {
				return
			}

			// Dismiss delete key action
			e.preventDefault()
			void queue.value.add(() => {
				emit('delete', props.answer)
				queue.value.pause()
				queue.value.clear()
			})
		}

		/**
		 * Save a newly created option to the server.
		 *
		 * @param answer The answer payload to create.
		 * @return The saved server response item.
		 */
		async function createAnswer(answer: FormsOption): Promise<FormsOption> {
			try {
				const response = await axios.post(
					generateOcsUrl(
						'apps/forms/api/v3/forms/{id}/questions/{questionId}/options',
						{
							id: props.formId,
							questionId: answer.questionId,
						},
					),
					{
						optionTexts: [answer.text],
						optionType: answer.optionType,
					},
				)
				logger.debug('Created answer', { answer })

				// Was synced once, this is now up to date with the server
				delete answer.local
				return (OcsResponse2Data(response) as FormsOption[])[0]
			} catch (error) {
				logger.error('Error while saving answer', { answer, error })
				showError(answerSaveError(error))
			}

			return answer
		}

		/**
		 * Persist a changed answer text to the server after debounce.
		 *
		 * @param answer The updated answer payload.
		 */
		async function updateAnswer(answer: FormsOption): Promise<void> {
			try {
				await axios.patch(
					generateOcsUrl(
						'apps/forms/api/v3/forms/{id}/questions/{questionId}/options/{optionId}',
						{
							id: props.formId,
							questionId: answer.questionId,
							optionId: answer.id,
						},
					),
					{
						keyValuePairs: {
							text: answer.text,
						},
					},
				)
				logger.debug('Updated answer', { answer })
			} catch (error) {
				logger.error('Error while saving answer', { answer, error })
				showError(answerSaveError(error))
			}
		}

		const debounceSaveMedia = debounce(() => {
			void queue.value.add(saveMedia)
		}, INPUT_DEBOUNCE_MS)

		/**
		 * Save the entered address of the image once it differs from the saved one
		 */
		function commitMediaUrl(): void {
			const url = mediaUrlInput.value
			if (url === (media.value?.url ?? '')) {
				return
			}
			mediaFailed.value = false
			media.value =
				url || media.value?.alt
					? { url: url || null, alt: media.value?.alt ?? null, type: null }
					: null
			mediaPending.value = true
			debounceSaveMedia()
		}

		const mediaAddress = useMediaAddressInput(commitMediaUrl)

		/**
		 * Show the fields for an image and move the focus to its address
		 */
		async function addMedia(): Promise<void> {
			mediaAdded.value = true
			await nextTick()
			mediaUrlField.value?.focus()
		}

		/**
		 * Hide the fields for an image and remove the saved image
		 */
		function removeMedia(): void {
			mediaAdded.value = false
			mediaAddress.cancel()
			if (media.value) {
				media.value = null
				mediaPending.value = true
				debounceSaveMedia()
				debounceSaveMedia.flush()
			}
		}

		/**
		 * @param value the new address of the image
		 */
		function onMediaUrlInput(value: string | number): void {
			mediaUrlInput.value = String(value)
			mediaAddress.onInput(mediaUrlInput.value)
		}

		/**
		 * @param value the new description of the image
		 */
		function onMediaAltChange(value: string | number): void {
			media.value = { ...media.value, alt: String(value) || null }
			mediaPending.value = true
			debounceSaveMedia()
		}

		/**
		 * Save the image of the option and take over the type the server detected for its address
		 */
		async function saveMedia(): Promise<void> {
			const saved = media.value
			const url = generateOcsUrl(
				'apps/forms/api/v3/forms/{id}/questions/{questionId}',
				{ id: props.formId, questionId: answer.value.questionId },
			)
			try {
				const response = await axios.patch(
					url + '/options/' + answer.value.id,
					{ keyValuePairs: { media: saved } },
				)
				let stored = saved
				if (response.headers['x-forms-adjusted']) {
					const question = OcsResponse2Data<{ options: FormsOption[] }>(
						await axios.get(url),
					)
					stored =
						question.options.find(({ id }) => id === answer.value.id)
							?.media ?? saved
				}
				if (media.value === saved) {
					media.value = stored
					mediaPending.value = false
				}
				emit('update:answer', props.index, {
					...answer.value,
					text: input.value?.value || answer.value.text,
					media: stored,
				})
			} catch (error) {
				logger.error('Error while saving the image of the option', {
					error,
				})
				showError(t('forms', 'Error while saving the image'))
				mediaPending.value = false
			}
		}

		/**
		 * The server message for a rejected slot, or the generic save error.
		 *
		 * @param error The failed request
		 */
		function answerSaveError(error: unknown): string {
			const message = (
				error as {
					response?: { data?: { ocs?: { meta?: { message?: string } } } }
				}
			)?.response?.data?.ocs?.meta?.message
			return message || t('forms', 'Error while saving the answer')
		}

		const saveName = debounce(async (name: string) => {
			try {
				await axios.patch(
					generateOcsUrl(
						'apps/forms/api/v3/forms/{id}/questions/{questionId}/options/{optionId}',
						{
							id: props.formId,
							questionId: props.answer.questionId,
							optionId: props.answer.id,
						},
					),
					{ keyValuePairs: { name } },
				)
				emit('update:answer', props.index, { ...props.answer, name })
			} catch (error) {
				logger.error('Error while saving the technical name', { error })
				showError(answerSaveError(error))
			}
		}, INPUT_DEBOUNCE_MS)

		/**
		 * Keep the entered technical name and save it once it can be used
		 *
		 * @param value The entered name
		 */
		function onNameChange(value: string | number): void {
			localName.value = String(value)
			if (nameError.value) {
				saveName.clear()
				return
			}
			saveName(localName.value)
		}

		/**
		 * Take the suggested technical name while no name is entered
		 */
		function onNameSuggestionAccept(): void {
			if (!localName.value && suggestedName.value) {
				onNameChange(suggestedName.value)
			}
		}

		/**
		 * Move the current answer down in the list.
		 */
		const onMoveDown = (): void => {
			emit('moveDown')
			focusButton(
				props.index < props.maxIndex - 1
					? 'buttonOptionDown'
					: 'buttonOptionUp',
			)
		}

		/**
		 * Move the current answer up in the list.
		 */
		const onMoveUp = (): void => {
			emit('moveUp')
			focusButton(props.index > 1 ? 'buttonOptionUp' : 'buttonOptionDown')
		}

		/**
		 * Restore focus to the move button after reordering.
		 *
		 * @param refName The target button reference name.
		 */
		function focusButton(refName: 'buttonOptionDown' | 'buttonOptionUp'): void {
			nextTick(() => {
				const button =
					refName === 'buttonOptionDown'
						? buttonOptionDown.value
						: buttonOptionUp.value
				focusActionItem(button?.$el)
			})
		}

		/**
		 * Track the start of an IME composition sequence.
		 */
		const onCompositionStart = (): void => {
			isIMEComposing.value = true
		}

		/**
		 * Flush a pending input after IME composition ends.
		 *
		 * @param event The composition event.
		 */
		const onCompositionEnd = (
			event: CompositionEvent & { isComposing?: boolean },
		): void => {
			const target = getInputTarget(event)
			isIMEComposing.value = false
			if (!event.isComposing && target) {
				void onInput({ target, isComposing: event.isComposing })
			}
		}

		return {
			IconArrowDown,
			IconArrowUp,
			IconDelete,
			IconAddMedia,
			IconDragIndicator,
			IconIdentifier,
			IconPlus,
			IconRemoveMedia,
			addMedia,
			isMediaHidden,
			mediaFailed,
			media,
			mediaSrc,
			mediaAddress,
			mediaUrlField,
			mediaUrlInput,
			onMediaAltChange,
			onMediaUrlInput,
			removeMedia,
			showMedia,
			buttonOptionDown,
			buttonOptionUp,
			canCreateLocalAnswer,
			ariaLabel,
			optionDragMenuId,
			placeholder,
			pseudoIcon,
			input,
			localText,
			localName,
			nameError,
			onNameChange,
			onNameSuggestionAccept,
			suggestedName,
			isIMEComposing,
			isMenuOpen,
			debounceOnInput,
			handleTabbing,
			focus,
			onEnter,
			createLocalAnswer,
			deleteEntry,
			onMoveDown,
			onMoveUp,
			onCompositionStart,
			onCompositionEnd,
			t,
		}
	},
})
</script>

<style lang="scss" scoped>
.question__item {
	position: relative;
	display: inline-flex;
	min-height: var(--default-clickable-area);
	width: 100%;

	&--menu-open {
		z-index: 2;
	}

	&:not(&--with-target) {
		padding-block: calc(var(--default-grid-baseline) / 2);
	}

	.question__field {
		display: contents;
	}

	&__pseudoInput {
		color: var(--color-primary-element);
		margin-inline-start: 2px;
		z-index: 1;
	}

	.option__actions {
		display: flex;
		position: absolute;
		align-items: center;
		gap: var(--default-grid-baseline);
		inset-block-start: 0;
		inset-inline-end: 12px;
		height: 100%;

		&--move {
			inset-inline-end: calc(
				12px + var(--default-clickable-area) + var(--default-grid-baseline)
			);
		}
	}

	.option__drag-handle {
		color: var(--color-text-maxcontrast);
		cursor: grab;
		margin-block: auto;

		&:hover,
		&:focus,
		&:focus-within {
			color: var(--color-main-text);
		}

		&:active {
			cursor: grabbing;
		}

		> * {
			cursor: grab;
		}
	}

	.question__input {
		width: calc(100% - var(--default-clickable-area));
		position: relative;
		inset-inline-start: -12px;
		unicode-bidi: plaintext;
		/* stylelint-disable-next-line csstools/use-logical */
		text-align: left;
		margin-inline-end: -12px !important;

		&:dir(rtl) {
			text-align: right;
		}

		&--shifted {
			inset-inline-start: calc(-1 * var(--default-clickable-area));
			padding-inline-start: calc(
				var(--default-clickable-area) + var(--default-grid-baseline)
			) !important;
		}
	}

	&--with-target {
		container-type: inline-size;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--default-grid-baseline);
		padding-inline-end: calc(var(--clickable-area-large) - 2px);

		.question__field {
			display: inline-flex;
			position: relative;
			flex: 1 1 0;
			min-width: 0;
			min-height: var(--default-clickable-area);

			.question__input {
				flex: 1 1 auto;
				width: auto;
				min-width: 0;

				&--shifted {
					margin-inline-end: calc(
						-1 * var(--default-clickable-area)
					) !important;
				}
			}

			.option__actions--move {
				inset-inline-end: var(--default-grid-baseline);
			}
		}
	}
}

.question__item--with-media-button .question__input {
	padding-inline-end: calc(
		var(--default-clickable-area) + var(--default-grid-baseline)
	) !important;
}

/*
 * Keep long option text from running underneath the move/delete actions.
 *
 * The actions span 12px to 104px from the inline end of the row
 * (12px to 152px with the media button): delete at 12px, move offset by
 * one clickable area plus the grid baseline. The shifted field's
 * inline-end edge already sits 66px from the row end (44px narrower than
 * the row, shifted over the 20px pseudo icon and its 2px margin), so
 * only the 38px overlap plus one grid baseline of clearance needs
 * reserving. Dropdown rows are not shifted; their field edge sits 56px
 * from the row end, so the overlap is 48px. The media button widens the
 * actions' span by one clickable area plus the grid baseline; the totals
 * below replace the existing media reserve above.
 *
 * Scoped to rows that actually have move/delete actions: the local
 * add-option row only has the plus button, which the shifted field
 * already clears. Grid rows (--with-target) are excluded: they reserve
 * the delete button via the row's own padding and place the move action
 * inside the field, so their geometry differs.
 */
.question__item--with-actions:not(.question__item--with-target)
	.question__input {
	padding-inline-end: calc(var(--default-clickable-area) + 8px) !important;

	&--shifted {
		padding-inline-end: calc(var(--default-clickable-area) - 2px) !important;
	}
}

.question__item--with-actions.question__item--with-media-button:not(
		.question__item--with-target
	)
	.question__input {
	padding-inline-end: calc(2 * var(--default-clickable-area) + 12px) !important;

	&--shifted {
		padding-inline-end: calc(2 * var(--default-clickable-area) + 2px) !important;
	}
}

.question__item--with-media {
	flex-wrap: wrap;

	.option__actions {
		height: calc(
			var(--default-clickable-area) + var(--default-grid-baseline) + 6px
		);
	}

	&.question__item--with-target .option__actions--move {
		height: 100%;
	}
}

.question__item--with-target > .option__actions {
	height: calc(var(--default-clickable-area) + 10px);
}

.option__media {
	display: flex;
	flex-direction: column;
	flex-basis: 100%;
	gap: calc(2 * var(--default-grid-baseline));
	min-width: 0;
	padding-block: calc(2 * var(--default-grid-baseline));
	padding-inline: calc(var(--clickable-area-small) + var(--default-grid-baseline))
		calc(var(--default-clickable-area) + 12px);

	.question__item--with-target & {
		padding-inline-end: 0;
	}

	&-image {
		align-self: flex-start;
		max-width: 100%;
		max-height: 200px;
		border-radius: var(--border-radius);
		object-fit: contain;
	}
}

@container (max-width: 480px) {
	.question__item--with-target .question__field {
		flex-basis: 100%;
	}

	.question__item--with-target > .option__actions {
		height: calc(var(--default-clickable-area) + 6px);
	}
}

.technical-name :deep(.input-field__helper-text-message) {
	white-space: normal;
	contain: inline-size;
}
</style>
