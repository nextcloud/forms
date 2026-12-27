<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcListItem
		ref="item"
		:active="isActive"
		:actions-aria-label="t('forms', 'Form actions')"
		:counterNumber="showDetails ? 0 : form.submissionCount"
		:data-form-id="form.id"
		compact
		forceMenu
		:forceDisplayActions="forceDisplayActions"
		:name="formTitle"
		:to="{
			name: routerTarget,
			params: { hash: form.hash },
		}"
		@click="mobileCloseNavigation"
		@update:menuOpen="onMenuOpen">
		<template #icon>
			<FormPreview
				v-if="grid || thumbnail"
				:class="{ 'app-navigation-form__thumbnail': !grid }"
				:form="form">
				<span
					v-if="loading || form.favorite"
					class="app-navigation-form__badge">
					<NcLoadingIcon v-if="loading" :size="grid ? 20 : 16" />
					<NcIconSvgWrapper
						v-else
						class="app-navigation-form__favorite"
						:svg="IconStarFilled"
						:size="grid ? 20 : 16" />
				</span>
			</FormPreview>
			<NcLoadingIcon v-else-if="loading" :size="16" />
			<NcIconSvgWrapper v-else-if="isExpired" :svg="IconCheck" :size="16" />
			<NcIconSvgWrapper
				v-else-if="form.favorite"
				:svg="IconStarFilled"
				:size="16" />
			<NcIconSvgWrapper v-else :svg="FormsIcon" :size="16" />
		</template>
		<template #name>
			<span :title="showDetails ? formTitle : undefined">{{ formTitle }}</span>
			<span v-if="form.favorite" class="hidden-visually">
				{{ t('forms', 'Favorite') }}
			</span>
			<span v-if="teamLabel" class="hidden-visually">
				{{ teamLabel }}
			</span>
			<span v-if="sharedIndicator" class="hidden-visually">
				{{ t('forms', 'Shared with you') }}
			</span>
		</template>
		<template v-if="teamLabel || sharedIndicator" #indicator>
			<span v-if="teamLabel" :title="teamLabel">
				<NcIconSvgWrapper :svg="IconTeam" :size="16" />
			</span>
			<NcIconSvgWrapper v-else :svg="IconPersonAdd" :size="16" />
		</template>
		<template v-if="grid && showDetails" #subname>
			<span v-if="responses" class="app-navigation-form__responses-line">
				{{ responses }}
			</span>
			<template v-if="hasSubtitle">
				{{ formSubtitle }}
			</template>
			<template v-else>
				<span class="hidden-visually">{{ t('forms', 'Modified') }}</span>
				<NcDateTime :timestamp="form.lastUpdated * 1000" ignoreSeconds />
			</template>
		</template>
		<template v-else-if="hasSubtitle" #subname>
			{{ formSubtitle }}
		</template>
		<template v-if="showDetails && !grid" #details>
			<FormSharing
				v-if="sharingColumn"
				class="app-navigation-form__sharing"
				:form="form" />
			<span class="app-navigation-form__responses">
				{{ responses }}
			</span>
			<span class="app-navigation-form__date">
				<span class="hidden-visually">{{ t('forms', 'Modified') }}</span>
				<NcDateTime :timestamp="form.lastUpdated * 1000" ignoreSeconds />
			</span>
		</template>
		<template v-if="!loading && showLabels" #actions>
			<NcActionButton @click="showLabels = false">
				<template #icon>
					<NcIconSvgWrapper :svg="IconArrowBack" />
				</template>
				{{ t('forms', 'Back') }}
			</NcActionButton>
			<NcActionCheckbox
				v-for="label in customLabels"
				:key="label.id"
				:modelValue="formLabelIds.includes(label.id)"
				@update:modelValue="onToggleLabel(label.id, $event)"
				@change="syncLabelCheckbox(label.id, $event)">
				{{ label.name }}
			</NcActionCheckbox>
			<NcActionInput
				v-model="newLabelName"
				:label="t('forms', 'New label')"
				:maxlength="nameMaxLength"
				showTrailingButton
				:trailingButtonLabel="t('forms', 'Create label')"
				@submit="onCreateLabel">
				<template #icon>
					<NcIconSvgWrapper :svg="IconNewLabel" />
				</template>
			</NcActionInput>
		</template>
		<template v-else-if="!loading" #actions>
			<NcActionButton
				v-if="!unlisted && (!isArchived || form.favorite)"
				closeAfterClick
				@click="onToggleFavorite">
				<template #icon>
					<NcIconSvgWrapper
						:svg="form.favorite ? IconStarFilled : IconStar" />
				</template>
				{{
					form.favorite
						? t('forms', 'Remove from favorites')
						: t('forms', 'Add to favorites')
				}}
			</NcActionButton>
			<NcActionRouter
				v-if="!isArchived && canEdit"
				closeAfterClick
				:disabled="isFormLocked"
				:to="{ name: 'edit', params: { hash: form.hash } }"
				@click="mobileCloseNavigation">
				<template #icon>
					<NcIconSvgWrapper :svg="IconPencil" />
				</template>
				{{ t('forms', 'Edit form') }}
			</NcActionRouter>
			<NcActionButton
				v-if="!isArchived && form.canShare"
				closeAfterClick
				@click="onShareForm">
				<template #icon>
					<NcIconSvgWrapper :svg="IconPersonAdd" />
				</template>
				{{ t('forms', 'Share form') }}
			</NcActionButton>
			<NcActionRouter
				v-if="canSeeResults"
				closeAfterClick
				:to="{ name: 'results', params: { hash: form.hash } }"
				@click="mobileCloseNavigation">
				<template #icon>
					<NcIconSvgWrapper :svg="IconInsertChart" />
				</template>
				{{ t('forms', 'Responses') }}
			</NcActionRouter>
			<NcActionButton v-if="canEdit" closeAfterClick @click="onCloneForm">
				<template #icon>
					<NcIconSvgWrapper :svg="IconContentCopy" />
				</template>
				{{ t('forms', 'Copy form') }}
			</NcActionButton>
			<NcActionButton
				v-if="!unlisted && !isArchived && form.labels !== undefined"
				isMenu
				@click="showLabels = true">
				<template #icon>
					<NcIconSvgWrapper :svg="IconLabel" />
				</template>
				{{ t('forms', 'Labels') }}
			</NcActionButton>
			<NcActionButton
				v-if="canEdit"
				closeAfterClick
				@click="exportForm(form.id)">
				<template #icon>
					<NcIconSvgWrapper :svg="IconDownload" />
				</template>
				{{ t('forms', 'Export form') }}
			</NcActionButton>
			<NcActionButton
				v-if="canEdit"
				closeAfterClick
				@click="saveAsTemplate(form.id)">
				<template #icon>
					<NcIconSvgWrapper :svg="IconLibraryAdd" />
				</template>
				{{ t('forms', 'Save as template') }}
			</NcActionButton>
			<NcActionSeparator
				v-if="form.isOwner || (trashEnabled && form.canTrash)" />
			<NcActionButton
				v-if="form.isOwner"
				closeAfterClick
				:disabled="isFormLocked"
				@click="onToggleArchive">
				<template #icon>
					<NcIconSvgWrapper
						v-if="isArchived"
						:svg="IconArchiveOff"
						:size="20" />
					<NcIconSvgWrapper v-else :svg="IconArchive" :size="20" />
				</template>
				{{
					isArchived
						? t('forms', 'Unarchive form')
						: t('forms', 'Archive form')
				}}
			</NcActionButton>
			<NcActionButton
				v-if="trashEnabled && form.canTrash"
				closeAfterClick
				:disabled="isFormLocked && !isMovingFiles(form)"
				@click="onMoveToTrash">
				<template #icon>
					<NcIconSvgWrapper :svg="IconDelete" />
				</template>
				{{ t('forms', 'Move to trash') }}
			</NcActionButton>
			<NcActionButton
				v-if="permanentDeleteEnabled && form.isOwner"
				class="action--error"
				closeAfterClick
				:disabled="isFormLocked"
				@click="onConfirmDeletePermanently">
				<template #icon>
					<NcIconSvgWrapper :svg="IconDeleteForever" />
				</template>
				{{ t('forms', 'Delete form') }}
			</NcActionButton>
		</template>
	</NcListItem>
</template>

<script lang="ts">
import type { ComponentPublicInstance, PropType } from 'vue'
import type { FormsForm } from '../types/Entities.d.ts'

import { getCurrentUser } from '@nextcloud/auth'
import axios, { isAxiosError } from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import moment from '@nextcloud/moment'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, defineComponent, nextTick, ref } from 'vue'
import { useRoute } from 'vue-router'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcActionRouter from '@nextcloud/vue/components/NcActionRouter'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import FormPreview from './FormPreview.vue'
import FormSharing from './FormSharing.vue'
import FormsIcon from '../../img/forms-dark.svg?raw'
import IconArchive from '../../img/symbols/archive.svg?raw'
import IconArrowBack from '../../img/symbols/arrow_back.svg?raw'
import IconCheck from '../../img/symbols/check.svg?raw'
import IconContentCopy from '../../img/symbols/content_copy.svg?raw'
import IconDelete from '../../img/symbols/delete.svg?raw'
import IconDeleteForever from '../../img/symbols/delete_forever.svg?raw'
import IconDownload from '../../img/symbols/download.svg?raw'
import IconPencil from '../../img/symbols/edit.svg?raw'
import IconTeam from '../../img/symbols/group.svg?raw'
import IconInsertChart from '../../img/symbols/insert_chart.svg?raw'
import IconLabel from '../../img/symbols/label.svg?raw'
import IconLibraryAdd from '../../img/symbols/library_add.svg?raw'
import IconNewLabel from '../../img/symbols/new_label.svg?raw'
import IconPersonAdd from '../../img/symbols/person_add.svg?raw'
import IconStarFilled from '../../img/symbols/star-fill.svg?raw'
import IconStar from '../../img/symbols/star.svg?raw'
import IconArchiveOff from '../../img/symbols/unarchive.svg?raw'
import {
	maxLabelsPerForm,
	nameMaxLength,
	useLabels,
} from '../composables/useLabels.ts'
import { permanentDeleteEnabled, trashEnabled } from '../composables/useTrash.ts'
import { FormState } from '../models/Constants.ts'
import { PERMISSION_TYPES } from '../models/Permissions.ts'
import confirmDestructive from '../utils/ConfirmDestructive.ts'
import { exportForm } from '../utils/FormFile.ts'
import { saveAsTemplate } from '../utils/FormTemplates.ts'
import { isMovingFiles } from '../utils/isMovingFiles.ts'
import logger from '../utils/Logger.ts'
import { relativeDate } from '../utils/RelativeDate.ts'

type NavigationTarget = 'submit' | 'formRoot'

export default defineComponent({
	name: 'AppNavigationForm',

	components: {
		FormPreview,
		FormSharing,
		NcActionButton,
		NcActionCheckbox,
		NcActionInput,
		NcActionRouter,
		NcActionSeparator,
		NcDateTime,
		NcIconSvgWrapper,
		NcListItem,
		NcLoadingIcon,
	},

	props: {
		form: {
			type: Object as PropType<FormsForm>,
			required: true,
		},

		forceDisplayActions: {
			type: Boolean,
			default: false,
			required: false,
		},

		/** Show when the form was modified and its responses beside the title */
		showDetails: {
			type: Boolean,
			default: false,
		},

		/** Show the form as a card with a preview, see {@link FormPreview} */
		grid: {
			type: Boolean,
			default: false,
		},

		/** Show a small square preview instead of the icon in the list, see {@link FormPreview} */
		thumbnail: {
			type: Boolean,
			default: false,
		},

		/** Show how the form is shared beside the title in the list, see {@link FormSharing} */
		sharingColumn: {
			type: Boolean,
			default: false,
		},

		readOnly: {
			type: Boolean,
			default: false,
		},

		sharedIndicator: {
			type: Boolean,
			default: false,
		},

		/**
		 * The form is shown because it was opened by its link, not listed in the navigation
		 */
		unlisted: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		'archiveToggled',
		'mobileCloseNavigation',
		'openSharing',
		'clone',
		'delete',
		'moved',
	],

	setup(props, { emit }) {
		const route = useRoute()
		const item = ref<ComponentPublicInstance | null>(null)
		const loading = ref(false)
		const { customLabels, createLabel, setFormLabels } = useLabels()
		const showLabels = ref(false)
		const newLabelName = ref('')
		const formLabelIds = computed(() => props.form.labels ?? [])

		const canEdit = computed(() => {
			return props.form.permissions.includes(PERMISSION_TYPES.PERMISSION_EDIT)
		})
		const canSeeResults = computed(
			() =>
				props.form.permissions.includes(PERMISSION_TYPES.PERMISSION_RESULTS)
				|| (props.form.submissionCount ?? 0) > 0,
		)

		/**
		 * Check if form is current form and set active
		 */
		const isActive = computed(
			() => props.form.hash === String(route.params.hash),
		)

		/**
		 * Check if the form is archived
		 */
		const isArchived = computed(
			() => props.form.state === FormState.FormArchived,
		)

		/**
		 * Check if form is expired
		 */
		const isExpired = computed(() =>
			Boolean(props.form.expires && moment().unix() > props.form.expires),
		)

		/**
		 * Check if form is locked
		 */
		const isFormLocked = computed(() => {
			const currentUserUid = getCurrentUser()?.uid ?? ''
			const lockedUntil = props.form.lockedUntil ?? -1
			return (
				lockedUntil === 0
				|| (lockedUntil > moment().unix()
					&& props.form.lockedBy !== currentUserUid)
			)
		})

		/**
		 * Return form title, or placeholder if not set
		 *
		 * @return
		 */
		const formTitle = computed(() => {
			if (props.form.title) {
				return props.form.title
			}
			return t('forms', 'New form')
		})

		/**
		 * Name the team that owns the form
		 *
		 * @return the text, empty for a personal form
		 */
		const teamLabel = computed(() =>
			props.form.teamId && (props.grid || !props.sharingColumn)
				? t(
						'forms',
						'Owned by {team}',
						{ team: props.form.teamName ?? t('forms', 'a team') },
						{ escape: false, sanitize: false },
					)
				: '',
		)

		/**
		 * Return expiration details for subtitle
		 */
		const formSubtitle = computed(() => {
			if (props.form.state === FormState.FormClosed) {
				return t('forms', 'Form closed')
			}
			if (props.form.opens > moment().unix()) {
				return t(
					'forms',
					'Opens {relativeDate}',
					{ relativeDate: relativeDate(props.form.opens) },
					{ escape: false, sanitize: false },
				)
			}
			if (props.form.expires) {
				if (isExpired.value) {
					return t(
						'forms',
						'Expired {relativeDate}',
						{ relativeDate: relativeDate(props.form.expires) },
						{ escape: false, sanitize: false },
					)
				}
				return t(
					'forms',
					'Expires {relativeDate}',
					{ relativeDate: relativeDate(props.form.expires) },
					{ escape: false, sanitize: false },
				)
			}
			return ''
		})

		/**
		 * Return, if form has Subtitle
		 */
		const hasSubtitle = computed(() => formSubtitle.value !== '')

		const responses = computed(() =>
			props.form.submissionCount === undefined
				? ''
				: n(
						'forms',
						'{count} response',
						'{count} responses',
						props.form.submissionCount,
						{ count: props.form.submissionCount },
					),
		)

		/**
		 * Route to use, depending on readOnly
		 *
		 * @return Route to 'submit' or 'formRoot'
		 */
		const routerTarget = computed<NavigationTarget>(() => {
			if (props.readOnly) {
				return 'submit'
			}

			return 'formRoot'
		})

		/**
		 * Closes the App-Navigation on mobile-devices
		 */
		const mobileCloseNavigation = (): void => {
			emit('mobileCloseNavigation')
		}

		const onShareForm = (): void => {
			emit('openSharing', props.form.hash)
			mobileCloseNavigation()
		}

		const onCloneForm = (): void => {
			emit('clone', props.form.id)
		}

		/**
		 * Move the focus from the menu of the form to its link, unless it is elsewhere already
		 */
		const leaveMenu = (): void => {
			const focused = document.activeElement
			if (focused === document.body || focused?.closest('[role="menu"]')) {
				item.value?.$el.querySelector('a')?.focus()
			}
		}

		/**
		 * Move the form to the trash, or delete it permanently
		 *
		 * @param permanent Delete the form permanently instead of moving it to the trash
		 * @return false if the trash has been turned off since the page was loaded, so nothing was deleted
		 */
		const onDeleteForm = async (permanent: boolean): Promise<boolean> => {
			loading.value = true
			try {
				await axios.delete(
					generateOcsUrl('apps/forms/api/v3/forms/{id}', {
						id: props.form.id,
					}),
					{
						params: permanent ? { permanent: true } : { trash: true },
					},
				)
				emit('delete', props.form.id, permanent, item.value?.$el)
			} catch (error) {
				if (isAxiosError(error) && error.response?.status === 412) {
					trashEnabled.value = false
					return false
				}
				const response = (error as { response?: unknown }).response
				logger.error(`Error while deleting ${formTitle.value}`, {
					error: response,
				})
				showError(
					t('forms', 'Error while deleting {title}', {
						title: formTitle.value,
					}),
				)
			} finally {
				loading.value = false
				await nextTick()
				leaveMenu()
			}
			return true
		}

		const onConfirmDeletePermanently = async (): Promise<void> => {
			const shouldDelete = await confirmDestructive({
				name: t('forms', 'Delete permanently'),
				text: t(
					'forms',
					'Delete {title} permanently? Its questions and responses cannot be restored.',
					{ title: formTitle.value },
					{ escape: false, sanitize: false },
				),
				labelConfirm: t('forms', 'Delete permanently'),
				labelReject: t('forms', 'Cancel'),
			})
			item.value?.$el.querySelector('a')?.focus()

			if (shouldDelete) {
				await onDeleteForm(true)
			}
		}

		/**
		 * Move the form to the trash, or ask to delete it permanently if the trash has been turned off since the page was loaded
		 */
		const onMoveToTrash = async (): Promise<void> => {
			if (!(await onDeleteForm(false))) {
				await onConfirmDeletePermanently()
			}
		}

		const onToggleArchive = async (): Promise<void> => {
			try {
				// TODO: add loading status feedback ?
				await axios.patch(
					generateOcsUrl('apps/forms/api/v3/forms/{id}', {
						id: props.form.id,
					}),
					{
						keyValuePairs: {
							state: isArchived.value
								? FormState.FormClosed
								: FormState.FormArchived,
						},
					},
				)

				;(props.form as FormsForm).state = isArchived.value
					? FormState.FormClosed
					: FormState.FormArchived
				emit('archiveToggled', item.value?.$el)
			} catch (error) {
				logger.error('Error changing archived state of form', {
					error,
				})
				showError(t('forms', 'Error changing archived state of form'))
				leaveMenu()
			}
		}

		const onToggleFavorite = async (): Promise<void> => {
			const favorite = !props.form.favorite
			const url = generateOcsUrl('apps/forms/api/v3/forms/{id}/favorite', {
				id: props.form.id,
			})
			try {
				if (favorite) {
					await axios.post(url)
				} else {
					await axios.delete(url)
				}
				;(props.form as FormsForm).favorite = favorite
				emit('moved', props.form.id)
			} catch (error) {
				logger.error('Error changing favorite state of form', { error })
				showError(
					favorite
						? t('forms', 'Could not add the form to favorites')
						: t('forms', 'Could not remove the form from favorites'),
				)
			}
		}

		/**
		 * Give the form other labels, which can move it to other navigation sections.
		 *
		 * @param labelIds The ids of the labels the form gets.
		 */
		const applyLabels = (labelIds: number[]): void => {
			void setFormLabels(props.form, labelIds)
			emit('moved', props.form.id)
		}

		/**
		 * Show the main actions again when the menu closes.
		 *
		 * @param open Whether the menu is open.
		 */
		const onMenuOpen = (open: boolean): void => {
			if (open) {
				return
			}
			showLabels.value = false
			newLabelName.value = ''
		}

		const showLabelLimitError = (): void => {
			showError(
				t('forms', 'A form can have at most {count} labels', {
					count: maxLabelsPerForm,
				}),
			)
		}

		const onToggleLabel = (labelId: number, checked: boolean): void => {
			if (checked && formLabelIds.value.length >= maxLabelsPerForm) {
				showLabelLimitError()
				return
			}
			applyLabels(
				checked
					? [...formLabelIds.value, labelId]
					: formLabelIds.value.filter((id) => id !== labelId),
			)
		}

		/**
		 * Tick or untick a label checkbox as the form's labels say, after a change the
		 * form did not take.
		 *
		 * @param labelId The id of the label.
		 * @param event The change event of the checkbox.
		 */
		const syncLabelCheckbox = (labelId: number, event: Event): void => {
			;(event.target as HTMLInputElement).checked =
				formLabelIds.value.includes(labelId)
		}

		const onCreateLabel = async (): Promise<void> => {
			const label = await createLabel(newLabelName.value)
			if (!label) {
				return
			}
			newLabelName.value = ''
			if (formLabelIds.value.length >= maxLabelsPerForm) {
				showLabelLimitError()
				return
			}
			applyLabels([...formLabelIds.value, label.id])
		}

		return {
			t,
			item,
			FormsIcon,
			IconArchive,
			IconArrowBack,
			IconLabel,
			IconNewLabel,
			customLabels,
			showLabels,
			newLabelName,
			formLabelIds,
			maxLabelsPerForm,
			nameMaxLength,
			onMenuOpen,
			onToggleLabel,
			syncLabelCheckbox,
			onCreateLabel,
			IconArchiveOff,
			IconCheck,
			IconContentCopy,
			IconDelete,
			IconDeleteForever,
			IconDownload,
			IconPencil,
			IconLibraryAdd,
			IconInsertChart,
			IconPersonAdd,
			IconTeam,
			teamLabel,
			IconStar,
			IconStarFilled,
			loading,
			canEdit,
			canSeeResults,
			isActive,
			isArchived,
			isExpired,
			isFormLocked,
			isMovingFiles,
			formTitle,
			formSubtitle,
			hasSubtitle,
			responses,
			routerTarget,
			mobileCloseNavigation,
			exportForm,
			saveAsTemplate,
			onShareForm,
			onCloneForm,
			onConfirmDeletePermanently,
			onMoveToTrash,
			trashEnabled,
			permanentDeleteEnabled,
			onToggleArchive,
			onToggleFavorite,
			onDeleteForm,
		}
	},
})
</script>

<style scoped lang="scss">
.app-navigation-form__badge {
	position: absolute;
	inset-block-start: 0;
	inset-inline-end: 0;
	display: flex;
	align-items: center;
	justify-content: center;
	width: var(--default-clickable-area);
	height: var(--default-clickable-area);
	color: var(--color-main-text);

	:deep(.icon-vue) {
		min-width: 0;
		min-height: 0;
	}

	:deep(svg path) {
		stroke: var(--color-main-background);
		stroke-width: 4px;
		stroke-linejoin: round;
		paint-order: stroke;
		vector-effect: non-scaling-stroke;
	}
}

.app-navigation-form__thumbnail {
	--thumbnail-size: calc(var(--default-grid-baseline) * 6);
	overflow: visible;
	width: var(--thumbnail-size);
	height: var(--thumbnail-size);
	margin: calc((var(--default-clickable-area) - var(--thumbnail-size)) / 2);
	border-radius: var(--border-radius);

	> :deep(.icon-vue) {
		min-width: 0;
		min-height: 0;

		svg {
			max-width: calc(var(--thumbnail-size) * 6 / 11);
			max-height: calc(var(--thumbnail-size) * 6 / 11);
		}
	}

	.app-navigation-form__badge {
		inset-block-start: calc(var(--default-grid-baseline) * -2);
		inset-inline-end: calc(var(--default-grid-baseline) * -2);
		width: calc(var(--default-grid-baseline) * 4);
		height: calc(var(--default-grid-baseline) * 4);
	}
}

.app-navigation-form__responses-line {
	display: block;
	color: var(--color-main-text);
}

.app-navigation-form__favorite {
	color: var(--color-favorite);
}
</style>
