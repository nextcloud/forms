<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcListItem
		:active="isActive"
		:actions-aria-label="t('forms', 'Form actions')"
		:counterNumber="form.submissionCount"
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
			<NcLoadingIcon v-if="loading" :size="16" />
			<NcIconSvgWrapper v-else-if="isExpired" :svg="IconCheck" :size="16" />
			<NcIconSvgWrapper
				v-else-if="form.favorite"
				:svg="IconStarFilled"
				:name="t('forms', 'Favorite')"
				:size="16" />
			<NcIconSvgWrapper v-else :svg="FormsIcon" :size="16" />
		</template>
		<template v-if="readOnly" #indicator>
			<NcIconSvgWrapper
				:svg="IconPersonAdd"
				:name="t('forms', 'Shared with you')"
				:size="16" />
		</template>
		<template v-if="hasSubtitle" #subname>
			{{ formSubtitle }}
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
				@update:modelValue="onToggleLabel(label.id, $event)">
				{{ label.name }}
			</NcActionCheckbox>
			<NcActionInput
				v-model="newLabelName"
				:label="t('forms', 'New label')"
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
				v-if="!isArchived"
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
			<NcActionButton v-if="!isArchived" isMenu @click="showLabels = true">
				<template #icon>
					<NcIconSvgWrapper :svg="IconLabel" />
				</template>
				{{ t('forms', 'Labels') }}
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
				v-if="!isArchived && !readOnly"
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
			<NcActionSeparator v-if="canEdit && !readOnly" />
			<NcActionButton
				v-if="canEdit && !readOnly"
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
				v-if="canEdit && !readOnly"
				closeAfterClick
				:disabled="isFormLocked"
				@click="onConfirmDelete">
				<template #icon>
					<NcIconSvgWrapper :svg="IconDelete" />
				</template>
				{{ t('forms', 'Delete form') }}
			</NcActionButton>
		</template>
	</NcListItem>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm } from '../types/Entities.d.ts'

import IconArchive from '@material-symbols/svg-400/outlined/archive.svg?raw'
import IconArrowBack from '@material-symbols/svg-400/outlined/arrow_back.svg?raw'
import IconCheck from '@material-symbols/svg-400/outlined/check.svg?raw'
import IconContentCopy from '@material-symbols/svg-400/outlined/content_copy.svg?raw'
import IconDelete from '@material-symbols/svg-400/outlined/delete.svg?raw'
import IconPencil from '@material-symbols/svg-400/outlined/edit.svg?raw'
import IconInsertChart from '@material-symbols/svg-400/outlined/insert_chart.svg?raw'
import IconLabel from '@material-symbols/svg-400/outlined/label.svg?raw'
import IconNewLabel from '@material-symbols/svg-400/outlined/new_label.svg?raw'
import IconPersonAdd from '@material-symbols/svg-400/outlined/person_add.svg?raw'
import IconStarFilled from '@material-symbols/svg-400/outlined/star-fill.svg?raw'
import IconStar from '@material-symbols/svg-400/outlined/star.svg?raw'
import IconArchiveOff from '@material-symbols/svg-400/outlined/unarchive.svg?raw'
import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { showConfirmation, showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import moment from '@nextcloud/moment'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, defineComponent, nextTick, onBeforeUnmount, ref } from 'vue'
import { useRoute } from 'vue-router'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcActionRouter from '@nextcloud/vue/components/NcActionRouter'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import FormsIcon from '../../img/forms-dark.svg?raw'
import { useLabels } from '../composables/useLabels.ts'
import { FormState } from '../models/Constants.ts'
import { PERMISSION_TYPES } from '../models/Permissions.ts'
import logger from '../utils/Logger.ts'

type NavigationTarget = 'submit' | 'formRoot'

/**
 * Focus the link of a form in the navigation, or the toggle of the collapsed section listing it.
 *
 * @param formId The id of the form.
 */
function focusNavigationForm(formId: number): void {
	const target =
		document.querySelector<HTMLElement>(`[data-form-id="${formId}"] a`)
		?? document.querySelector<HTMLElement>(
			`[data-form-ids~="${formId}"] .forms-navigation-section__toggle`,
		)
	target?.focus()
}

export default defineComponent({
	name: 'AppNavigationForm',

	components: {
		NcActionButton,
		NcActionCheckbox,
		NcActionInput,
		NcActionRouter,
		NcActionSeparator,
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

		readOnly: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['mobileCloseNavigation', 'openSharing', 'clone', 'delete'],

	setup(props, { emit }) {
		const route = useRoute()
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
		 * Return expiration details for subtitle
		 */
		const formSubtitle = computed(() => {
			if (props.form.state === FormState.FormClosed) {
				return t('forms', 'Form closed')
			}
			if (props.form.opens > moment().unix()) {
				const relativeDate = moment(props.form.opens, 'X')
					.locale(window.OC?.getLanguage())
					.fromNow()
				return t(
					'forms',
					'Opens {relativeDate}',
					{ relativeDate },
					{ escape: false, sanitize: false },
				)
			}
			if (props.form.expires) {
				const relativeDate = moment(props.form.expires, 'X')
					.locale(window.OC?.getLanguage())
					.fromNow()
				if (isExpired.value) {
					return t(
						'forms',
						'Expired {relativeDate}',
						{ relativeDate },
						{ escape: false, sanitize: false },
					)
				}
				return t(
					'forms',
					'Expires {relativeDate}',
					{ relativeDate },
					{ escape: false, sanitize: false },
				)
			}
			return ''
		})

		/**
		 * Return, if form has Subtitle
		 */
		const hasSubtitle = computed(() => formSubtitle.value !== '')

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
		}

		const onCloneForm = (): void => {
			emit('clone', props.form.id)
		}

		const onDeleteForm = async (): Promise<void> => {
			loading.value = true
			try {
				await axios.delete(
					generateOcsUrl('apps/forms/api/v3/forms/{id}', {
						id: props.form.id,
					}),
				)
				emit('delete', props.form.id)
			} catch (error) {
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
			}
		}

		const onConfirmDelete = async (): Promise<void> => {
			const shouldDelete = await showConfirmation({
				name: t('forms', 'Delete form'),
				text: t('forms', 'Are you sure you want to delete {title}?', {
					title: formTitle.value,
				}),
				labelConfirm: t('forms', 'Delete form'),
				labelReject: t('forms', 'Cancel'),
			})

			if (shouldDelete) {
				await onDeleteForm()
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
			} catch (error) {
				logger.error('Error changing archived state of form', {
					error,
				})
				showError(t('forms', 'Error changing archived state of form'))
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
				await nextTick()
				if (document.activeElement === document.body) {
					focusNavigationForm(props.form.id)
				}
			} catch (error) {
				logger.error('Error changing favorite state of form', { error })
				showError(
					favorite
						? t('forms', 'Could not add the form to favorites')
						: t('forms', 'Could not remove the form from favorites'),
				)
			}
		}

		const menuOpen = ref(false)

		/**
		 * Show the main actions again when the menu closes. A form whose menu is open when it
		 * moves to another navigation section, for example after a label change, hands the
		 * focus to its link there.
		 *
		 * @param open Whether the menu is open.
		 */
		const onMenuOpen = (open: boolean): void => {
			menuOpen.value = open
			if (!open) {
				showLabels.value = false
				newLabelName.value = ''
			}
		}

		onBeforeUnmount(() => {
			if (!menuOpen.value) {
				return
			}
			const formId = props.form.id
			void nextTick(() => focusNavigationForm(formId))
		})

		const onToggleLabel = async (
			labelId: number,
			checked: boolean,
		): Promise<void> => {
			await setFormLabels(
				props.form,
				checked
					? [...formLabelIds.value, labelId]
					: formLabelIds.value.filter((id) => id !== labelId),
			)
		}

		const onCreateLabel = async (): Promise<void> => {
			const label = await createLabel(newLabelName.value)
			if (label) {
				newLabelName.value = ''
				await setFormLabels(props.form, [...formLabelIds.value, label.id])
			}
		}

		return {
			t,
			FormsIcon,
			IconArchive,
			IconArrowBack,
			IconLabel,
			IconNewLabel,
			customLabels,
			showLabels,
			newLabelName,
			formLabelIds,
			onMenuOpen,
			onToggleLabel,
			onCreateLabel,
			IconArchiveOff,
			IconCheck,
			IconContentCopy,
			IconDelete,
			IconPencil,
			IconInsertChart,
			IconPersonAdd,
			IconStar,
			IconStarFilled,
			loading,
			canEdit,
			canSeeResults,
			isActive,
			isArchived,
			isExpired,
			isFormLocked,
			formTitle,
			formSubtitle,
			hasSubtitle,
			routerTarget,
			mobileCloseNavigation,
			onShareForm,
			onCloneForm,
			onConfirmDelete,
			onToggleArchive,
			onToggleFavorite,
			onDeleteForm,
		}
	},
})
</script>
