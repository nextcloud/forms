<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<li
		class="question"
		:class="{
			'question--editable': !readOnly,
			'question--section': readOnly && isSection,
			'question--fixed': fixedAnswer,
		}"
		:aria-label="
			isSection
				? readOnly
					? undefined
					: t('forms', 'Section number {index}', { index })
				: t('forms', 'Question number {index}', { index })
		"
		:aria-labelledby="isSection && readOnly && titled ? titleId : undefined">
		<!-- Drag handle -->
		<!-- TODO: implement arrow key mapping to reorder question -->
		<div
			v-if="!readOnly && !isSection"
			class="question__drag-handle"
			:class="{
				'question__drag-handle--shiftup': shiftDragHandle,
			}">
			<NcButton
				ref="buttonUp"
				:aria-label="t('forms', 'Move question up')"
				:disabled="!canMoveUp"
				class="question__drag-handle-button"
				variant="tertiary-no-background"
				@click.stop="onMoveUp">
				<template #icon>
					<NcIconSvgWrapper :svg="IconArrowUp" />
				</template>
			</NcButton>
			<NcIconSvgWrapper :svg="IconDragIndicator" />
			<NcButton
				ref="buttonDown"
				:aria-label="t('forms', 'Move question down')"
				:disabled="!canMoveDown"
				class="question__drag-handle-button"
				variant="tertiary-no-background"
				@click.stop="onMoveDown">
				<template #icon>
					<NcIconSvgWrapper :svg="IconArrowDown" />
				</template>
			</NcButton>
		</div>

		<div v-if="hasSectionBar" class="question__section-bar">
			<span class="question__section-bar__label">
				{{
					t('forms', 'Section {index} of {total}', {
						index,
						total: sectionCount,
					})
				}}
			</span>
			<span
				v-if="isShuffled"
				class="question__section-bar__shuffled"
				role="img"
				:aria-label="t('forms', 'Questions in this section are shuffled')"
				:title="t('forms', 'Questions in this section are shuffled')">
				<NcIconSvgWrapper :svg="IconShuffle" :size="16" />
			</span>
			<div :id="sectionBarMenuId" class="question__section-bar__menu" />
		</div>

		<!-- Header -->
		<div class="question__header">
			<p v-if="hiddenNote" class="question__header__hidden">
				<NcIconSvgWrapper inline :svg="IconVisibilityOff" />
				{{ hiddenNote }}
			</p>
			<div v-if="!readOnly" class="hidden-visually" aria-live="polite">
				{{ hiddenAnnouncement }}
			</div>
			<p
				v-if="!readOnly && readOnlyLinks > 0"
				class="question__header__hidden">
				<NcIconSvgWrapper inline :svg="IconLock" />
				{{
					n(
						'forms',
						'%n link has a read-only answer for this question.',
						'%n links have a read-only answer for this question.',
						readOnlyLinks,
					)
				}}
			</p>
			<div
				class="question__header__title"
				:class="{ 'question__header__title--menu-in-bar': hasSectionBar }">
				<input
					v-if="!readOnly"
					:placeholder="titlePlaceholder"
					:aria-label="
						isSection
							? t('forms', 'Title of section number {index}', {
									index,
								})
							: t('forms', 'Title of question number {index}', {
									index,
								})
					"
					:value="text"
					class="question__header__title__text question__header__title__text__input"
					type="text"
					dir="auto"
					minlength="1"
					:maxlength="maxStringLengths.questionText"
					required
					@input="onTitleChange" />
				<component
					:is="`h${headingLevel}`"
					v-else-if="titled"
					:id="titleId"
					class="question__header__title__text"
					dir="auto">
					<NcIconSvgWrapper
						v-if="fixedAnswer"
						class="question__header__title__lock"
						inline
						:name="t('forms', 'Read-only')"
						:size="18"
						:svg="IconLock"
						:title="t('forms', 'Read-only')" />{{
						fixedAnswer ? ` ${computedText}` : computedText
					}}</component
				>
				<div
					v-if="!readOnly && !questionValid"
					:title="warningInvalid"
					class="question__header__title__warning"
					tabindex="0">
					<NcIconSvgWrapper :svg="IconAlertCircleOutline" />
				</div>
				<Teleport
					v-if="!readOnly"
					:to="sectionMenuTarget"
					:disabled="!hasSectionBar"
					defer>
					<NcActions
						:id="actionsId"
						ref="actions"
						v-model:open="isActionsOpen"
						:ariaLabel="
							isSection
								? t('forms', 'Actions for section {index}', {
										index,
									})
								: undefined
						"
						forceMenu
						placement="bottom-end"
						class="question__header__title__menu"
						@closed="onActionsClosed">
						<template v-if="isRequired && !isSection" #icon>
							<IconOverlay>
								<template #overlay>
									<NcIconSvgWrapper :svg="IconAsterisk" inline />
								</template>
								<NcIconSvgWrapper :svg="IconDotsHorizontal" />
							</IconOverlay>
						</template>
						<NcActionCheckbox
							v-if="!displayOnly && !isSection"
							:modelValue="isRequired"
							@update:modelValue="onRequiredChange">
							<!-- TRANSLATORS Making this question necessary to be answered when submitting to a form -->
							{{ t('forms', 'Required') }}
						</NcActionCheckbox>
						<NcActionCheckbox
							v-if="canBePrefilled"
							:modelValue="hidden"
							@update:modelValue="onHiddenChange">
							<!-- TRANSLATORS Setting of a question: the form does not show it to respondents -->
							{{ t('forms', 'Hidden') }}
						</NcActionCheckbox>
						<NcActionCheckbox
							v-if="
								jumps
								&& !isSection
								&& (jumps.canGoTo || jumps.canNext)
							"
							:modelValue="jumps.enabled"
							@update:modelValue="onJumpsEnabledChange">
							{{
								jumps.canGoTo
									? t('forms', 'Go to based on answer')
									: t('forms', 'Go to after this question')
							}}
						</NcActionCheckbox>
						<slot name="actions" />
						<NcActionButton
							v-if="isSection && (canMoveUp || canMoveDown)"
							closeAfterClick
							@click="$emit('moveSection')">
							<template #icon>
								<NcIconSvgWrapper :svg="IconSwapVert" />
							</template>
							{{ t('forms', 'Move section') }}
						</NcActionButton>
						<NcActionButton
							v-if="!showMedia"
							closeAfterClick
							@click="onAddMedia">
							<template #icon>
								<NcIconSvgWrapper :svg="IconAddMedia" />
							</template>
							{{ t('forms', 'Add image, video or audio') }}
						</NcActionButton>
						<NcActionButton
							v-else-if="!displayOnly"
							closeAfterClick
							@click="onRemoveMedia">
							<template #icon>
								<NcIconSvgWrapper :svg="IconRemoveMedia" />
							</template>
							{{ t('forms', 'Remove image, video or audio') }}
						</NcActionButton>
						<NcActionInput
							v-if="!displayOnly && !isSection"
							class="technical-name"
							:label="t('forms', 'Technical name of the question')"
							:labelOutside="false"
							:placeholder="suggestedName"
							:showTrailingButton="!name && !!suggestedName"
							:trailingButtonLabel="
								t('forms', 'Use the suggested name {name}', {
									name: suggestedName,
								})
							"
							:modelValue="name"
							:error="!!nameError"
							:helperText="
								nameError
								|| (!name && suggestedName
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
						<NcActionButton
							v-if="!isSection"
							closeAfterClick
							@click="onClone">
							<template #icon>
								<NcIconSvgWrapper :svg="IconContentCopy" />
							</template>
							{{ t('forms', 'Copy question') }}
						</NcActionButton>
						<NcActionButton
							v-if="!isSection && type !== 'datetime'"
							closeAfterClick
							@click="$emit('copyTo')">
							<template #icon>
								<NcIconSvgWrapper :svg="IconCopyAll" />
							</template>
							{{ t('forms', 'Copy to another form') }}
						</NcActionButton>
						<NcActionButton
							class="action--error"
							closeAfterClick
							@click="onDelete">
							<template #icon>
								<NcIconSvgWrapper :svg="IconDelete" />
							</template>
							{{
								isSection
									? t('forms', 'Delete section')
									: t('forms', 'Delete question')
							}}
						</NcActionButton>
					</NcActions>
				</Teleport>
			</div>
			<div
				v-if="hasDescription || !readOnly"
				class="question__header__description">
				<NcRichText
					v-if="!readOnly && !isEditingDescription && hasDescription"
					class="question__header__description__output question__header__description__preview"
					role="textbox"
					aria-multiline="true"
					:aria-label="
						isSection
							? t('forms', 'Description of section number {index}', {
									index,
								})
							: t('forms', 'Description of question number {index}', {
									index,
								})
					"
					dir="auto"
					tabindex="0"
					:text="description"
					useExtendedMarkdown
					@click="startEditingDescription"
					@focus="startEditingDescription" />
				<textarea
					v-else-if="!readOnly"
					ref="descriptionField"
					dir="auto"
					:value="description"
					:aria-label="
						isSection
							? t('forms', 'Description of section number {index}', {
									index,
								})
							: t('forms', 'Description of question number {index}', {
									index,
								})
					"
					:placeholder="
						t(
							'forms',
							'Description (formatting using Markdown is supported)',
						)
					"
					:maxlength="maxStringLengths.questionDescription"
					class="question__header__description__input"
					@focus="startEditingDescription"
					@input="onDescriptionChange"
					@blur="stopEditingDescription" />
				<NcRichText
					v-else
					:id="descriptionId"
					class="question__header__description__output"
					dir="auto"
					:text="description"
					useExtendedMarkdown />
			</div>
			<QuestionMedia
				v-if="showMedia"
				ref="mediaFields"
				class="question__header__media"
				:index="index"
				:media="media"
				:readOnly="readOnly"
				@update:media="$emit('update:media', $event)" />
			<span v-if="readOnly && media?.url && media.alt" :id="mediaId" hidden>
				{{ media.alt }}
			</span>
			<NcNoteCard v-if="hasInfo" :id="infoId" type="info">
				{{ infoMessage }}
			</NcNoteCard>
			<NcNoteCard v-if="hasError" :id="errorId" type="error">
				{{ errorMessage }}
			</NcNoteCard>
			<div v-if="!readOnly && jumps" class="question__header__warnings">
				<NcNoteCard
					v-for="warning in jumps.warnings"
					:key="warning"
					type="warning">
					{{ warning }}
				</NcNoteCard>
				<NcNoteCard v-if="jumps.hint" type="warning">
					{{ jumps.hint }}
				</NcNoteCard>
				<div class="hidden-visually" aria-live="polite">
					{{ hintAnnouncement }}
				</div>
			</div>
		</div>

		<!-- Question content -->
		<slot />
		<div v-if="jumps?.showNext" class="question__jump">
			<JumpTargetSelect
				:modelValue="jumps.next"
				:options="jumps.targetOptions"
				:inputLabel="jumps.nextLabel"
				:fallbackLabel="jumps.fallbackLabel"
				@update:modelValue="jumps.setNext" />
		</div>
		<!-- Insert question menu -->
		<slot name="insert" />
	</li>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { Jumps } from '../../composables/useJumps.ts'
import type { FormsMedia, MaxStringLengths } from '../../types/Entities.ts'

import { n, t } from '@nextcloud/l10n'
import {
	computed,
	defineComponent,
	inject,
	nextTick,
	onMounted,
	ref,
	watch,
} from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRichText from '@nextcloud/vue/components/NcRichText'
import IconOverlay from '../Icons/IconOverlay.vue'
import JumpTargetSelect from './JumpTargetSelect.vue'
import QuestionMedia from './QuestionMedia.vue'
import IconAddMedia from '../../../img/symbols/add_photo_alternate.svg?raw'
import IconAsterisk from '../../../img/symbols/asterisk.svg?raw'
import IconIdentifier from '../../../img/symbols/badge.svg?raw'
import IconContentCopy from '../../../img/symbols/content_copy.svg?raw'
import IconCopyAll from '../../../img/symbols/copy_all.svg?raw'
import IconDelete from '../../../img/symbols/delete.svg?raw'
import IconDragIndicator from '../../../img/symbols/drag_indicator.svg?raw'
import IconAlertCircleOutline from '../../../img/symbols/error.svg?raw'
import IconRemoveMedia from '../../../img/symbols/hide_image.svg?raw'
import IconArrowDown from '../../../img/symbols/keyboard_arrow_down.svg?raw'
import IconArrowUp from '../../../img/symbols/keyboard_arrow_up.svg?raw'
import IconLock from '../../../img/symbols/lock.svg?raw'
import IconDotsHorizontal from '../../../img/symbols/more_horiz.svg?raw'
import IconShuffle from '../../../img/symbols/shuffle.svg?raw'
import IconSwapVert from '../../../img/symbols/swap_vert.svg?raw'
import IconVisibilityOff from '../../../img/symbols/visibility_off.svg?raw'
import { FORM_QUESTIONS_KEY } from '../../composables/useJumps.ts'
import { useMarkdownPreview } from '../../composables/useMarkdownPreview.ts'
import { isPrefillable } from '../../utils/PrefilledLink.ts'
import {
	getIdPrefix,
	hasTitle,
	QUESTION_TYPE_SECTION,
	STUCK_SECTION_KEY,
} from '../../utils/Sections.ts'
import { SHUFFLED_SECTIONS_KEY } from '../../utils/Shuffle.ts'

let sectionBarCount = 0

export default defineComponent({
	// eslint-disable-next-line vue/multi-word-component-names
	name: 'Question',

	components: {
		NcIconSvgWrapper,
		IconOverlay,
		NcActions,
		NcActionButton,
		NcActionCheckbox,
		NcActionInput,
		NcButton,
		NcNoteCard,
		NcRichText,
		JumpTargetSelect,
		QuestionMedia,
	},

	props: {
		index: {
			type: Number,
			required: true,
		},

		headingLevel: {
			type: Number,
			default: 3,
		},

		text: {
			type: String,
			required: true,
		},

		titlePlaceholder: {
			type: String,
			required: true,
		},

		description: {
			type: String,
			required: true,
		},

		isRequired: {
			type: Boolean,
			required: true,
		},

		/**
		 * Whether the question only shows content and takes no answer, so it cannot be required and has no technical name
		 */
		displayOnly: {
			type: Boolean,
			default: false,
		},

		shiftDragHandle: {
			type: Boolean,
			default: false,
		},

		readOnly: {
			type: Boolean,
			default: false,
		},

		maxStringLengths: {
			type: Object as PropType<MaxStringLengths>,
			required: true,
		},

		name: {
			type: String,
			default: '',
		},

		/**
		 * Why the technical name cannot be used, empty if it can
		 */
		nameError: {
			type: String,
			default: '',
		},

		/**
		 * The technical name suggested from the question text, empty for none
		 */
		suggestedName: {
			type: String,
			default: '',
		},

		type: {
			type: String as PropType<string | null>,
			default: '',
		},

		contentValid: {
			type: Boolean,
			// eslint-disable-next-line vue/no-boolean-default
			default: true,
		},

		warningInvalid: {
			type: String,
			default: t('forms', 'This question needs a title!'),
		},

		canMoveDown: {
			type: Boolean,
			default: false,
		},

		canMoveUp: {
			type: Boolean,
			default: false,
		},

		errorMessage: {
			type: String as PropType<string | null>,
			default: null,
		},

		infoMessage: {
			type: String as PropType<string | null>,
			default: null,
		},

		/**
		 * The jumps of the question, see `useJumps()`
		 */
		jumps: {
			type: Object as PropType<Jumps | null>,
			default: null,
		},

		/**
		 * The image, video or audio item shown below the description, or null for none
		 */
		media: {
			type: Object as PropType<FormsMedia | null>,
			default: null,
		},

		/**
		 * Whether the form hides the question from respondents
		 */
		hidden: {
			type: Boolean,
			default: false,
		},

		/**
		 * Whether respondents see the answer but cannot change it
		 */
		fixedAnswer: {
			type: Boolean,
			default: false,
		},

		/**
		 * The number of links with a read-only answer for the question
		 */
		readOnlyLinks: {
			type: Number,
			default: 0,
		},
	},

	emits: [
		'update:text',
		'update:description',
		'update:name',
		'update:isRequired',
		'update:media',
		'update:hidden',
		'moveDown',
		'moveUp',
		'moveSection',
		'delete',
		'clone',
		'copyTo',
	],

	setup(props, { emit }) {
		const descriptionField = ref<HTMLTextAreaElement | null>(null)
		const buttonUp = ref<{ $el?: HTMLElement } | undefined>(undefined)
		const buttonDown = ref<{ $el?: HTMLElement } | undefined>(undefined)

		const isSection = computed(() => props.type === QUESTION_TYPE_SECTION)
		const formQuestions = inject(FORM_QUESTIONS_KEY, null)
		const hasSectionBar = computed(() => isSection.value && !props.readOnly)
		const sectionCount = computed(
			() =>
				formQuestions?.value.filter(
					(question) => question.type === QUESTION_TYPE_SECTION,
				).length ?? 0,
		)
		const titled = computed(() => !isSection.value || hasTitle(props))

		/**
		 * Extend text with asterisk if question is required
		 */
		const computedText = computed(() => {
			if (props.isRequired && !isSection.value) {
				return props.text + ' *'
			}
			return props.text
		})

		/**
		 * Question valid, if text not empty and content valid
		 *
		 * @return true if question valid
		 */
		const questionValid = computed(() => !!props.text && props.contentValid)
		const idPrefix = computed(() => getIdPrefix(props.type, props.index))
		const actionsId = computed(() => idPrefix.value + '_actions')
		const sectionBarMenuId = 'forms-section-bar-menu-' + ++sectionBarCount
		const stuckSection = inject(STUCK_SECTION_KEY, null)
		const shuffledSections = inject(SHUFFLED_SECTIONS_KEY, null)
		const isShuffled = computed(
			() => hasSectionBar.value && !!shuffledSections?.value.has(props.index),
		)
		const sectionMenuTarget = computed(() =>
			hasSectionBar.value && stuckSection?.value === props.index
				? '#section-sticky-menu'
				: '#' + sectionBarMenuId,
		)
		const titleId = computed(() => idPrefix.value + '_title')
		const descriptionId = computed(() => idPrefix.value + '_desc')
		const mediaId = computed(() => idPrefix.value + '_media')
		const hasDescription = computed(() => props.description.trim() !== '')
		const hasError = computed(() => !!props.errorMessage)
		const hasInfo = computed(() => !!props.infoMessage)
		const errorId = computed(() => `${idPrefix.value}_error`)
		const infoId = computed(() => `${idPrefix.value}_info`)

		const resizeDescription = (): void => {
			// next tick ensures that the textarea is attached to DOM
			nextTick(() => {
				const textarea = descriptionField.value
				if (textarea) {
					textarea.style.cssText = 'height: 0'
					textarea.style.cssText = `height: ${textarea.scrollHeight + 4}px`
				}
			})
		}

		const {
			isEditing: isEditingDescription,
			startEditing: startEditingDescription,
			stopEditing: stopEditingDescription,
		} = useMarkdownPreview(descriptionField, resizeDescription)

		// Ensure description is sized correctly on initial render
		onMounted(() => {
			nextTick(() => resizeDescription())
		})

		const onTitleChange = (event: Event): void => {
			const target = event.target as HTMLInputElement | null
			if (!target) {
				return
			}
			emit('update:text', target.value)
		}

		const onDescriptionChange = (event: Event): void => {
			const target = event.target as HTMLTextAreaElement | null
			if (!target) {
				return
			}
			resizeDescription()
			emit('update:description', target.value)
		}

		const onNameChange = (name: string): void => {
			emit('update:name', name)
		}

		const onNameSuggestionAccept = (): void => {
			if (!props.name && props.suggestedName) {
				onNameChange(props.suggestedName)
			}
		}

		const canBePrefilled = computed(
			() => !!props.type && isPrefillable({ type: props.type }),
		)

		/**
		 * What hiding the question means, empty if the form shows it
		 */
		const hiddenNote = computed(() => {
			if (!canBePrefilled.value || !props.hidden) {
				return ''
			}
			return (
				t(
					'forms',
					'Hidden: the form does not show this question and submits the answer from the pre-filled link.',
				)
				+ ' '
				+ (props.isRequired
					? t(
							'forms',
							'The form only opens with a link that has this answer.',
						)
					: t(
							'forms',
							'If the link has no answer, responses are saved without one.',
						))
			)
		})

		const onHiddenChange = (hidden: boolean): void => {
			emit('update:hidden', hidden)
		}

		const onRequiredChange = (isRequired: boolean): void => {
			emit('update:isRequired', isRequired)
		}

		const isActionsOpen = ref(false)

		const actions = ref<{ $el: HTMLElement } | null>(null)
		watch(sectionMenuTarget, async () => {
			const menu = actions.value?.$el
			if (!menu?.contains(document.activeElement)) {
				return
			}
			await nextTick()
			menu.querySelector('button')?.focus()
		})
		const mediaFields = ref<{ focus: () => void } | null>(null)
		const mediaAdded = ref(false)
		const focusMediaFields = ref(false)
		const focusActions = ref(false)
		watch(
			() => props.media?.url,
			(url) => {
				if (url) {
					mediaAdded.value = true
				}
			},
			{ immediate: true },
		)
		const showMedia = computed(() =>
			props.readOnly
				? !!props.media?.url
				: props.displayOnly || mediaAdded.value,
		)

		/**
		 * Show the fields of the image, video or audio item; its address gets the focus once the menu is closed
		 */
		const onAddMedia = (): void => {
			mediaAdded.value = true
			focusMediaFields.value = true
		}

		/**
		 * Remove the image, video or audio item and hide its fields; the actions button gets the focus once the menu is closed
		 */
		const onRemoveMedia = (): void => {
			mediaAdded.value = false
			focusActions.value = true
			if (props.media) {
				emit('update:media', null)
			}
		}

		/**
		 * Move the focus to the address of a newly added image, video or audio item, or back to the actions button after removing it
		 */
		const onActionsClosed = (): void => {
			if (focusMediaFields.value) {
				focusMediaFields.value = false
				mediaFields.value?.focus()
			} else if (focusActions.value) {
				focusActions.value = false
				actions.value?.$el.querySelector('button')?.focus()
			}
		}

		const hiddenAnnouncement = ref('')
		watch(hiddenNote, (note) => {
			hiddenAnnouncement.value = note
		})

		const hintAnnouncement = ref('')
		watch(
			() => props.jumps?.hint,
			(hint) => {
				hintAnnouncement.value = hint
					? t(
							'forms',
							'Question {number}: {title}',
							{ number: props.index, title: hint },
							{ escape: false, sanitize: false },
						)
					: ''
			},
		)

		/**
		 * Switch the jumps of the question on or off; switching off closes the menu first
		 *
		 * @param enabled whether jumps are switched on
		 */
		const onJumpsEnabledChange = (
			enabled: boolean,
		): Promise<void> | undefined => {
			if (!enabled) {
				isActionsOpen.value = false
			}
			return props.jumps?.setEnabled(enabled)
		}

		/**
		 * Reorder question but keep focus on the button, or on the other move button once the question is the last one
		 */
		const onMoveDown = (): void => {
			emit('moveDown')
			nextTick(() => {
				;(props.canMoveDown ? buttonDown : buttonUp).value?.$el?.focus()
			})
		}

		/**
		 * Reorder question but keep focus on the button, or on the other move button once the question is the first one
		 */
		const onMoveUp = (): void => {
			emit('moveUp')
			nextTick(() => {
				;(props.canMoveUp ? buttonUp : buttonDown).value?.$el?.focus()
			})
		}

		/**
		 * Delete this question
		 */
		const onDelete = (): void => {
			emit('delete')
		}

		/**
		 * Clone this question
		 */
		const onClone = (): void => {
			emit('clone')
		}

		return {
			isShuffled,
			buttonUp,
			buttonDown,
			descriptionField,
			IconAddMedia,
			IconAsterisk,
			IconAlertCircleOutline,
			IconArrowDown,
			IconArrowUp,
			IconContentCopy,
			IconCopyAll,
			IconShuffle,
			IconSwapVert,
			IconDelete,
			IconDotsHorizontal,
			IconDragIndicator,
			IconIdentifier,
			IconRemoveMedia,
			IconLock,
			IconVisibilityOff,
			n,
			t,
			computedText,
			questionValid,
			actions,
			actionsId,
			sectionBarMenuId,
			sectionMenuTarget,
			hasSectionBar,
			sectionCount,
			titleId,
			descriptionId,
			hasDescription,
			isSection,
			titled,
			hasError,
			hasInfo,
			errorId,
			infoId,
			resizeDescription,
			onTitleChange,
			onDescriptionChange,
			isEditingDescription,
			startEditingDescription,
			stopEditingDescription,
			onNameChange,
			onNameSuggestionAccept,
			onRequiredChange,
			canBePrefilled,
			hiddenNote,
			onHiddenChange,
			isActionsOpen,
			mediaFields,
			mediaId,
			onActionsClosed,
			onAddMedia,
			onRemoveMedia,
			showMedia,
			hiddenAnnouncement,
			hintAnnouncement,
			onJumpsEnabledChange,
			onMoveDown,
			onMoveUp,
			onDelete,
			onClone,
		}
	},
})
</script>

<style lang="scss" scoped>
@use '../../scssmixins/markdownOutput.scss' as *;

.question {
	position: relative;
	display: flex;
	align-items: stretch;
	flex-direction: column;
	justify-content: stretch;
	margin-block-end: 64px;
	padding-inline-start: var(--default-clickable-area);
	background-color: var(--color-main-background);

	&--editable {
		padding-inline-start: 56px; // add 12px for the title input box
	}

	&--editable &__header :deep(.notecard) {
		position: relative;
		inset-inline-start: -12px;
		width: calc(100% - var(--default-clickable-area));
		box-sizing: border-box;
	}

	&--fixed :deep(.checkbox-radio-switch--disabled .checkbox-content) {
		opacity: 1;
	}

	&--fixed :deep(.input-field__input:read-only) {
		background-color: var(--color-background-dark);
	}

	> * {
		cursor: pointer;
	}

	&__drag-handle {
		position: absolute;
		display: flex;
		inset-inline-start: var(--default-grid-baseline);
		flex-direction: column;
		justify-content: center;
		gap: 12px;
		width: var(--default-clickable-area);
		height: 100%;
		color: var(--color-text-maxcontrast);
		cursor: grab;
		user-select: none;

		&-button {
			position: absolute;
			inset-block-start: -9999px;
		}

		// Avoid moving drag-handle due to newAnswer-input on multiple-Questions
		&--shiftup {
			height: calc(100% - var(--default-clickable-area));
		}

		&:hover,
		&:focus,
		&:focus-within {
			color: var(--color-main-text);

			.question__drag-handle-button {
				position: initial;
				inset-block-start: initial;
			}
		}

		&:active {
			cursor: grabbing;
		}

		> * {
			cursor: grab;
		}
	}

	&__section-bar {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--default-grid-baseline);
		min-height: var(--default-clickable-area);
		margin-block: 2px calc(3 * var(--default-grid-baseline));
		margin-inline: calc(2px - 56px + var(--section-frame-inset-start, 0px))
			calc(
				2px +
					var(
						--section-frame-inset-end,
						calc(-2 * var(--default-grid-baseline))
					)
			);
		padding-inline: calc(56px - 2px - var(--section-frame-inset-start, 0px))
			var(--default-grid-baseline);
		border-start-start-radius: calc(var(--border-radius-large) - 2px);
		border-start-end-radius: calc(var(--border-radius-large) - 2px);
		background-color: var(--color-primary-element-light);
		color: var(--color-primary-element-light-text);

		&__shuffled {
			display: flex;
			margin-inline-end: auto;
		}
	}

	&__title,
	&__content {
		flex: 1 1 100%;
		max-width: 100%;
		padding: 0;
	}

	&__jump {
		display: flex;
		container-type: inline-size;
		margin-block-start: calc(2 * var(--default-grid-baseline));
		max-width: 440px;
		padding-inline-end: calc(var(--default-clickable-area) + 12px);
	}

	&__header {
		display: block;
		padding-block-end: 8px;
		align-items: center;
		flex: 1 1 100%;
		justify-content: space-between;
		width: auto;

		&__title {
			display: flex;
			min-height: 44px;

			&--menu-in-bar {
				padding-inline-end: calc(var(--default-clickable-area) + 12px);
			}

			&__text {
				flex: 1 1 100%;
				font-size: 16px !important;
				padding-block: 10px;
				padding-inline: 0px;
				font-weight: bold;
				margin: auto !important;

				&__input {
					padding-inline-start: 10px !important;
				}
			}

			&__lock {
				min-width: 0;
				margin-inline: -2px 2px;
				vertical-align: text-bottom;
			}

			&__warning {
				margin-block: auto;
				margin-inline: 8px;
				color: var(--color-element-error);
			}

			&__menu {
				margin-block: auto;
				margin-inline-end: 12px;
			}
		}

		&__description {
			display: flex;

			&__input {
				margin: 0px;
				min-height: 1.5em;
				border-width: 2px;
				position: relative;
				padding-block: 4px;
				padding-inline: 10px;
				resize: none;
			}

			&__input,
			&__output {
				color: var(--color-main-text) !important;
				line-height: 1.5em;
				z-index: inherit;
				overflow-wrap: break-word;
				// match with other inputs
				width: calc(100% - var(--default-clickable-area));
			}
			&__output {
				//compensate border
				padding-block: 6px;
				padding-inline: 0;
				// Styling for rendered Output
				@include markdown-output;
			}

			&__preview {
				position: relative;
				padding-block: 4px;
				padding-inline: 10px;
				border: 2px solid var(--color-border-maxcontrast);
				border-radius: var(--border-radius-large);
				cursor: text;

				&:hover {
					border-color: currentColor;
					box-shadow: 0 0 0 2px var(--color-main-background);
				}
			}
		}

		&__media {
			width: calc(100% - var(--default-clickable-area));
		}

		&__hidden {
			display: flex;
			align-items: center;
			gap: calc(2 * var(--default-grid-baseline));
			width: calc(100% - var(--default-clickable-area));
			padding-block-end: var(--default-grid-baseline);
			color: var(--color-text-maxcontrast);
		}
	}

	&--editable &__header__title {
		margin-inline-start: -12px;
	}

	&--editable &__header__description,
	&--editable &__header__media {
		position: relative;
		inset-inline-start: -12px;
	}

	&--editable &__header__media :deep(.notecard) {
		inset-inline-start: 0;
		width: 100%;
	}

	&--section {
		margin-block-end: 16px;

		h3 {
			font-size: 24px !important;
			border-block-end: 1px solid var(--color-border);
		}
	}
}

.technical-name :deep(.input-field__helper-text-message) {
	white-space: normal;
	contain: inline-size;
}
</style>
