<!--
  - SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcContent appName="forms">
		<NcAppNavigation
			v-if="canCreateForms || hasForms"
			:aria-label="t('forms', 'Forms navigation')">
			<template #search>
				<NcAppNavigationSearch
					v-model="filterText"
					:label="t('forms', 'Filter forms')">
					<template v-if="canCreateForms" #actions>
						<NcButton
							:aria-label="t('forms', 'New form')"
							:title="t('forms', 'New form')"
							variant="tertiary"
							@click="onNewForm">
							<template #icon>
								<NcIconSvgWrapper :svg="IconListAdd" />
							</template>
						</NcButton>
					</template>
				</NcAppNavigationSearch>
			</template>

			<AppNavigationSection
				v-for="(section, index) in sections"
				:key="
					section.label.type === 'custom'
						? section.label.id
						: section.label.type
				"
				:ref="(element) => setSectionRef(section.label.id, element)"
				:name="sectionName(section.label)"
				:open="isFiltering || !section.label.collapsed"
				:alwaysOpen="isFiltering"
				:keepList="section.forms.some(isOpenForm)"
				:formIds="section.forms.map((form) => form.id)"
				:actionsName="sectionActionsName(section.label)"
				@update:open="onSectionOpen(section.label, $event)"
				@update:actionsOpen="onLabelActionsOpen(section.label, $event)">
				<template v-if="section.label.id > 0" #actions>
					<NcActionInput
						v-if="section.label.type === 'custom'"
						:modelValue="
							labelNameDrafts[section.label.id] ?? section.label.name
						"
						:label="t('forms', 'Rename label')"
						showTrailingButton
						:trailingButtonLabel="t('forms', 'Save name')"
						@update:modelValue="
							labelNameDrafts[section.label.id] = $event
						"
						@submit="onRenameLabel(section.label)">
						<template #icon>
							<NcIconSvgWrapper :svg="IconPencil" />
						</template>
					</NcActionInput>
					<NcActionButton
						v-if="section.label.id > 0 && index > 0"
						closeAfterClick
						@click="
							onMoveLabel(section.label, sections[index - 1].label)
						">
						<template #icon>
							<NcIconSvgWrapper :svg="IconArrowUp" />
						</template>
						{{ t('forms', 'Move up') }}
					</NcActionButton>
					<NcActionButton
						v-if="section.label.id > 0 && index < sections.length - 1"
						closeAfterClick
						@click="
							onMoveLabel(section.label, sections[index + 1].label)
						">
						<template #icon>
							<NcIconSvgWrapper :svg="IconArrowDown" />
						</template>
						{{ t('forms', 'Move down') }}
					</NcActionButton>
					<NcActionButton
						v-if="section.label.type === 'custom'"
						closeAfterClick
						@click="onDeleteLabel(section.label)">
						<template #icon>
							<NcIconSvgWrapper :svg="IconDelete" />
						</template>
						{{ t('forms', 'Delete label') }}
					</NcActionButton>
				</template>
				<AppNavigationForm
					v-for="form in shownForms(section)"
					:key="form.id"
					:form="form"
					:readOnly="!ownFormIds.has(form.id)"
					@openSharing="openSharing"
					@mobileCloseNavigation="mobileCloseNavigation"
					@clone="onCloneForm"
					@delete="onDeleteForm" />
			</AppNavigationSection>

			<p role="status" class="forms-navigation__no-results">
				<template v-if="hasNoFilterResults">
					{{ t('forms', 'No forms match your filter') }}
				</template>
			</p>

			<template #footer>
				<div v-if="archivedForms.length > 0" class="forms-navigation-footer">
					<NcButton
						alignment="start"
						class="forms__archived-forms-toggle"
						variant="tertiary"
						wide
						@click="showArchivedForms = true">
						<template #icon>
							<NcIconSvgWrapper :svg="IconArchive" />
						</template>
						{{ t('forms', 'Archived forms') }}
					</NcButton>
				</div>
			</template>
		</NcAppNavigation>

		<!-- No forms & loading emptycontents -->
		<NcAppContent v-if="loading || !routeHash || !routeAllowed">
			<NcEmptyContent
				v-if="loading"
				class="forms-emptycontent"
				:name="t('forms', 'Loading forms …')">
				<template #icon>
					<NcLoadingIcon :size="64" />
				</template>
			</NcEmptyContent>

			<NcEmptyContent
				v-else-if="formLoadingError"
				class="forms-emptycontent"
				role="alert"
				:name="
					formLoadingError === 'rate-limit'
						? t('forms', 'Too many requests')
						: t('forms', 'An error occurred while loading the form')
				"
				:description="
					t('forms', 'Please reload the page or try again later.')
				">
				<template #icon>
					<NcIconSvgWrapper :svg="FormsIcon" :size="64" />
				</template>
			</NcEmptyContent>

			<NcEmptyContent
				v-else-if="!hasForms"
				class="forms-emptycontent"
				:name="t('forms', 'No forms created yet')">
				<template #icon>
					<NcIconSvgWrapper :svg="FormsIcon" :size="64" />
				</template>
				<template v-if="canCreateForms" #action>
					<NcButton variant="primary" @click="onNewForm">
						{{ t('forms', 'Create a form') }}
					</NcButton>
				</template>
			</NcEmptyContent>

			<NcEmptyContent
				v-else
				class="forms-emptycontent"
				:name="
					canCreateForms
						? t('forms', 'Select a form or create a new one')
						: t('forms', 'Please select a form')
				">
				<template #icon>
					<NcIconSvgWrapper :svg="FormsIcon" :size="64" />
				</template>
				<template v-if="canCreateForms" #action>
					<NcButton variant="primary" @click="onNewForm">
						{{ t('forms', 'Create new form') }}
					</NcButton>
				</template>
			</NcEmptyContent>
		</NcAppContent>

		<!-- No errors show router content -->
		<template v-else>
			<router-view
				:form="selectedForm"
				:formPreloaded="preloadedFormHash === routeHash"
				isLoggedIn
				:sidebarOpened="sidebarOpened"
				@update:form="updateSelectedForm"
				@update:sidebarOpened="sidebarOpened = $event"
				@formPreloadConsumed="preloadedFormHash = null"
				@openSharing="openSharing" />
			<Sidebar
				v-if="
					!selectedForm.partial
					&& (canEdit || (allowComments && selectedForm.allowComments))
				"
				:form="selectedForm as FormsForm"
				:sidebarOpened="sidebarOpened"
				:active="sidebarActive"
				@update:form="updateSelectedForm"
				@update:sidebarOpened="sidebarOpened = $event"
				@update:active="sidebarActive = $event" />
		</template>

		<!-- Archived forms modal -->
		<ArchivedFormsModal
			v-model:open="showArchivedForms"
			:forms="archivedForms"
			@clone="onCloneForm" />
	</NcContent>
</template>

<script lang="ts">
import type { FormsForm, FormsLabel } from './types/Entities.d.ts'

import IconArchive from '@material-symbols/svg-400/outlined/archive.svg?raw'
import IconArrowDown from '@material-symbols/svg-400/outlined/arrow_downward.svg?raw'
import IconArrowUp from '@material-symbols/svg-400/outlined/arrow_upward.svg?raw'
import IconDelete from '@material-symbols/svg-400/outlined/delete.svg?raw'
import IconPencil from '@material-symbols/svg-400/outlined/edit.svg?raw'
import IconListAdd from '@material-symbols/svg-400/outlined/format_list_bulleted_add.svg?raw'
import axios, { isAxiosError } from '@nextcloud/axios'
import { showConfirmation, showError } from '@nextcloud/dialogs'
import { emit, subscribe, unsubscribe } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import moment from '@nextcloud/moment'
import { generateOcsUrl } from '@nextcloud/router'
import { useIsMobile } from '@nextcloud/vue'
import { defineComponent } from 'vue'
import {
	computed,
	nextTick,
	onMounted,
	onUnmounted,
	reactive,
	ref,
	watch,
} from 'vue'
import { useRoute, useRouter } from 'vue-router'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationSearch from '@nextcloud/vue/components/NcAppNavigationSearch'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import AppNavigationForm from './components/AppNavigationForm.vue'
import AppNavigationSection from './components/AppNavigationSection.vue'
import ArchivedFormsModal from './components/ArchivedFormsModal.vue'
import Sidebar from './views/Sidebar.vue'
import FormsIcon from '../img/forms-dark.svg?raw'
import { useLabels } from './composables/useLabels.ts'
import { FormState } from './models/Constants.ts'
import { PERMISSION_TYPES } from './models/Permissions.ts'
import logger from './utils/Logger.ts'
import OcsResponse2Data from './utils/OcsResponse2Data.ts'

const formsAppName = 'forms'

type SectionHandle = InstanceType<typeof AppNavigationSection>

export default defineComponent({
	// eslint-disable-next-line vue/multi-word-component-names
	name: 'Forms',

	components: {
		AppNavigationForm,
		AppNavigationSection,
		ArchivedFormsModal,
		NcIconSvgWrapper,
		NcActionButton,
		NcActionInput,
		NcAppContent,
		NcAppNavigation,
		NcAppNavigationSearch,
		NcButton,
		NcContent,
		NcEmptyContent,
		NcLoadingIcon,
		Sidebar,
	},

	setup() {
		const route = useRoute()
		const router = useRouter()
		const isMobile = useIsMobile()

		const loading = ref(true)
		const formsLoaded = ref(false)
		const formLoadingError = ref<'rate-limit' | 'generic' | null>(null)
		const preloadedFormHash = ref<string | null>(null)
		const initialHash = router.resolve(router.options.history.location).params
			.hash
		const initialFormId = loadState<number | 'invalid'>(
			formsAppName,
			'formId',
			'invalid',
		)
		const {
			labels,
			customLabels,
			loadLabels,
			renameLabel,
			deleteLabel,
			moveLabel,
			setLabelCollapsed,
		} = useLabels()

		const sidebarOpened = ref(false)
		const sidebarActive = ref('forms-sharing')
		const forms = ref<FormsForm[]>([])
		const allSharedForms = ref<FormsForm[]>([])
		const showArchivedForms = ref(false)
		const filterText = ref('')
		const appConfig = loadState(formsAppName, 'appConfig') as {
			canCreateForms?: boolean
			allowComments?: boolean
		}
		const canCreateForms = ref(Boolean(appConfig?.canCreateForms))
		const allowComments = ref(Boolean(appConfig?.allowComments))
		const deletedFormHash = ref<string | null>(null)

		const routeHash = computed<string | undefined>(() => {
			const hash = route.params.hash
			if (Array.isArray(hash)) {
				return hash[0]
			}
			return hash as string | undefined
		})

		const routeAllowed = computed<boolean>(() => {
			if (!routeHash.value) {
				return false
			}

			// Don't try to fetch if this form was just deleted
			if (deletedFormHash.value === routeHash.value) {
				return false
			}

			const form = [...forms.value, ...allSharedForms.value].find(
				(form) => form.hash === routeHash.value,
			)

			if (form === undefined) {
				return false
			}

			const resultRoutes = ['results', 'results.summary', 'results.responses']
			if (resultRoutes.includes(String(route.name ?? ''))) {
				return (
					form.permissions.includes('results')
					|| (form.submissionCount ?? 0) > 0
				)
			}

			return form?.permissions.includes(String(route.name ?? ''))
		})

		const selectedForm = computed<FormsForm | Record<string, never>>(() => {
			if (routeAllowed.value) {
				return (
					[...forms.value, ...allSharedForms.value].find(
						(form) => form.hash === routeHash.value,
					) || {}
				)
			}
			return {}
		})

		const updateSelectedForm = (form: FormsForm): void => {
			const index = forms.value.findIndex((f) => f.hash === form.hash)
			if (index > -1) {
				forms.value[index] = {
					...form,
					favorite: forms.value[index].favorite,
					labels: forms.value[index].labels,
				}
				return
			}

			const sharedIndex = allSharedForms.value.findIndex(
				(f) => f.hash === form.hash,
			)
			if (sharedIndex > -1) {
				allSharedForms.value[sharedIndex] = {
					...form,
					favorite: allSharedForms.value[sharedIndex].favorite,
					labels: allSharedForms.value[sharedIndex].labels,
				}
			}
		}

		const canEdit = computed(() => {
			return selectedForm.value.permissions?.includes(
				PERMISSION_TYPES.PERMISSION_EDIT,
			)
		})

		const hasForms = computed(() => {
			return allSharedForms.value.length > 0 || forms.value.length > 0
		})

		/**
		 * Fold a text to lower case without diacritics for comparison.
		 *
		 * @param text The text to fold.
		 * @return The folded text.
		 */
		const foldText = (text: string): string =>
			text
				.normalize('NFD')
				.replace(/\p{Diacritic}/gu, '')
				.toLowerCase()

		const filterQuery = computed(() => foldText(filterText.value.trim()))

		const isFiltering = computed(() => filterQuery.value !== '')

		const labelNames = computed(
			() =>
				new Map(
					customLabels.value.map((label) => [
						label.id,
						foldText(label.name),
					]),
				),
		)

		/**
		 * Filter the forms that are not archived and whose title or one of whose label names
		 * contains the navigation filter text.
		 *
		 * @param list The forms to filter.
		 * @return The matching forms, most recently updated first.
		 */
		const filterActiveForms = (list: FormsForm[]): FormsForm[] =>
			list
				.filter(
					(form) =>
						form.state !== FormState.FormArchived
						&& (foldText(form.title || t('forms', 'New form')).includes(
							filterQuery.value,
						)
							|| (form.labels ?? []).some((id) =>
								labelNames.value
									.get(id)
									?.includes(filterQuery.value),
							)),
				)
				.sort((a, b) => b.lastUpdated - a.lastUpdated)

		/**
		 * Whether a form is listed under Favorites or a label instead of its own group.
		 *
		 * @param form The form.
		 * @return True if the form is a favorite or has one of the loaded labels.
		 */
		const isGrouped = (form: FormsForm): boolean =>
			Boolean(form.favorite)
			|| (form.labels ?? []).some((id) => labelNames.value.has(id))

		const defaultSections = reactive<FormsLabel[]>(
			(['favorites', 'owned', 'shared'] as const).map((type, index) => ({
				id: -1 - index,
				name: '',
				type,
				collapsed: false,
			})),
		)

		const ownFormIds = computed(
			() => new Set(forms.value.map((form) => form.id)),
		)

		/**
		 * The navigation sections in the user's order with the forms each lists. Labels and
		 * built-in sections come from the server; while they are not loaded, the built-in
		 * sections show in their default order.
		 */
		const sections = computed(() => {
			const activeForms = filterActiveForms([
				...forms.value,
				...allSharedForms.value,
			])
			const formsOf = (label: FormsLabel): FormsForm[] => {
				switch (label.type) {
					case 'favorites':
						return activeForms.filter((form) => form.favorite)
					case 'owned':
						return activeForms.filter(
							(form) =>
								ownFormIds.value.has(form.id) && !isGrouped(form),
						)
					case 'shared':
						return activeForms.filter(
							(form) =>
								!ownFormIds.value.has(form.id) && !isGrouped(form),
						)
					default:
						return activeForms.filter((form) =>
							form.labels?.includes(label.id),
						)
				}
			}
			return (labels.value.length > 0 ? labels.value : defaultSections)
				.map((label) => ({ label, forms: formsOf(label) }))
				.filter(({ label, forms: sectionForms }) => {
					switch (label.type) {
						case 'owned':
							return (
								sectionForms.length > 0
								|| (canCreateForms.value && !isFiltering.value)
							)
						case 'custom':
							return sectionForms.length > 0 || !isFiltering.value
						default:
							return sectionForms.length > 0
					}
				})
		})

		/**
		 * The heading of a navigation section.
		 *
		 * @param label The label or built-in section.
		 * @return The name of the label, or of the built-in section.
		 */
		const sectionName = (label: FormsLabel): string => {
			switch (label.type) {
				case 'favorites':
					return t('forms', 'Favorites')
				case 'owned':
					return t('forms', 'Your forms')
				case 'shared':
					return t('forms', 'Shared with you')
				default:
					return label.name
			}
		}

		/**
		 * The accessible name of the actions of a navigation section.
		 *
		 * @param label The label or built-in section.
		 * @return The name of the actions menu.
		 */
		const sectionActionsName = (label: FormsLabel): string =>
			label.type === 'custom'
				? t(
						'forms',
						'Actions for label {name}',
						{ name: label.name },
						{ escape: false, sanitize: false },
					)
				: t(
						'forms',
						'Actions for section {name}',
						{ name: sectionName(label) },
						{ escape: false, sanitize: false },
					)

		/**
		 * Whether a form is the one open in the app.
		 *
		 * @param form The form.
		 * @return True if the form is open.
		 */
		const isOpenForm = (form: FormsForm): boolean =>
			form.hash === routeHash.value

		/**
		 * The forms a section shows: all while it is open, otherwise only the form open in the app.
		 *
		 * @param section The section with its forms.
		 * @param section.label The label or built-in section.
		 * @param section.forms The forms of the section.
		 * @return The forms to show.
		 */
		const shownForms = (section: {
			label: FormsLabel
			forms: FormsForm[]
		}): FormsForm[] =>
			isFiltering.value || !section.label.collapsed
				? section.forms
				: section.forms.filter(isOpenForm)

		/**
		 * Expand or collapse a navigation section and store it for the user.
		 *
		 * @param label The label or built-in section.
		 * @param open True to show the forms of the section.
		 */
		const onSectionOpen = (label: FormsLabel, open: boolean): void => {
			if (label.id > 0) {
				setLabelCollapsed(label, !open)
			} else {
				label.collapsed = !open
			}
		}

		const hasNoFilterResults = computed(
			() =>
				isFiltering.value
				&& sections.value.every((section) => section.forms.length === 0),
		)

		const archivedForms = computed(() => {
			return [...forms.value, ...allSharedForms.value].filter(
				(form) => form.state === FormState.FormArchived,
			)
		})

		const mobileCloseNavigation = () => {
			if (isMobile.value) {
				emit('toggle-navigation', { open: false })
			}
		}

		const openSharing = (hash: string): void => {
			if (hash !== routeHash.value) {
				router.push({ name: 'edit', params: { hash } })
			}

			sidebarActive.value = 'forms-sharing'
			sidebarOpened.value = true
		}

		const loadForms = async () => {
			loading.value = true

			try {
				const response = await axios.get(
					generateOcsUrl('apps/forms/api/v3/forms'),
				)
				forms.value = OcsResponse2Data(response)
			} catch (error) {
				logger.error('Error while loading owned forms list', { error })
				showError(
					t('forms', 'An error occurred while loading the forms list'),
				)
			}

			// Load shared forms
			try {
				const response = await axios.get(
					generateOcsUrl('apps/forms/api/v3/forms?type=shared'),
				)
				allSharedForms.value = OcsResponse2Data(response)
			} catch (error) {
				logger.error('Error while loading shared forms list', {
					error,
				})
				showError(
					t('forms', 'An error occurred while loading the forms list'),
				)
			}

			loading.value = false
			formsLoaded.value = true
		}

		/**
		 * Clean up stale localStorage entries for forms that are no longer available.
		 * Removes localStorage keys matching the pattern `nextcloud_forms_*_activeResponseView`
		 * where the form hash no longer exists in the current forms list.
		 */
		const cleanupStaleLocalStorageEntries = (): void => {
			try {
				// Get all current form hashes
				const currentFormHashes = new Set(
					[...forms.value, ...allSharedForms.value].map(
						(form) => form.hash,
					),
				)

				// Iterate through all localStorage keys
				const keysToRemove = []
				for (let i = 0; i < localStorage.length; i++) {
					const key = localStorage.key(i)
					if (
						key
						&& key.startsWith('nextcloud_forms_')
						&& key.endsWith('_activeResponseView')
					) {
						// Extract hash from key: nextcloud_forms_<hash>_activeResponseView
						const hash = key.substring(
							'nextcloud_forms_'.length,
							key.length - '_activeResponseView'.length,
						)
						// If form hash is not in current forms, mark for removal
						if (!currentFormHashes.has(hash)) {
							keysToRemove.push(key)
						}
					}
				}

				// Remove stale entries
				keysToRemove.forEach((key) => {
					localStorage.removeItem(key)
					logger.debug(`Removed stale localStorage entry: ${key}`)
				})
			} catch (err) {
				logger.debug('Error cleaning up stale localStorage entries', {
					error: err,
				})
			}
		}

		watch(
			[routeHash, formsLoaded],
			async ([hash, loaded], _previous, onCleanup) => {
				if (!loaded) {
					return
				}

				loading.value = false
				formLoadingError.value = null
				preloadedFormHash.value = null
				if (
					!hash
					|| deletedFormHash.value === hash
					|| [...forms.value, ...allSharedForms.value].some(
						(form) => form.hash === hash,
					)
				) {
					return
				}

				const formNotFound = () => {
					showError(t('forms', 'Form not found'))
					void router.replace({ name: 'root' })
				}

				if (hash !== initialHash || initialFormId === 'invalid') {
					formNotFound()
					return
				}

				let active = true
				onCleanup(() => {
					active = false
				})
				loading.value = true
				try {
					const response = await axios.get(
						generateOcsUrl('apps/forms/api/v3/forms/{id}', {
							id: initialFormId,
						}),
					)
					const form = OcsResponse2Data<FormsForm>(response)

					if (!active) {
						return
					}

					if (
						form.hash !== hash
						|| !form.permissions.includes(
							PERMISSION_TYPES.PERMISSION_SUBMIT,
						)
					) {
						logger.error(
							`Form ${hash} does not match the requested route or permissions`,
						)
						formNotFound()
						return
					}
					preloadedFormHash.value = hash
					allSharedForms.value.push(form)
				} catch (error: unknown) {
					if (!active) {
						return
					}
					logger.error(`Error while loading form ${hash}`, { error })
					if (isAxiosError(error) && error.response?.status === 429) {
						formLoadingError.value = 'rate-limit'
					} else if (
						isAxiosError(error)
						&& [403, 404].includes(error.response?.status ?? 0)
					) {
						formNotFound()
					} else {
						formLoadingError.value = 'generic'
					}
				} finally {
					if (active) {
						loading.value = false
					}
				}
			},
			{ flush: 'sync' },
		)

		const onNewForm = async () => {
			try {
				const response = await axios.post(
					generateOcsUrl('apps/forms/api/v3/forms'),
				)
				const newForm = OcsResponse2Data<FormsForm>(response)
				forms.value.unshift(newForm)
				filterText.value = ''
				router.push({
					name: 'edit',
					params: { hash: newForm.hash },
				})
				mobileCloseNavigation()
			} catch (error) {
				logger.error('Unable to create new form', { error })
				showError(t('forms', 'Unable to create a new form'))
			}
		}

		const labelNameDrafts = reactive<Record<number, string>>({})

		const sectionRefs = new Map<number, SectionHandle>()

		/**
		 * Keep track of the rendered sections to move the focus to them.
		 *
		 * @param labelId The id of the section's label or built-in section.
		 * @param section The section component, null once it is removed.
		 */
		const setSectionRef = (labelId: number, section: unknown): void => {
			if (section) {
				sectionRefs.set(labelId, section as SectionHandle)
			} else {
				sectionRefs.delete(labelId)
			}
		}

		/**
		 * Drop the name typed into a label's rename field when its menu closes.
		 *
		 * @param label The label.
		 * @param open Whether the menu is open.
		 */
		const onLabelActionsOpen = (label: FormsLabel, open: boolean): void => {
			if (!open) {
				delete labelNameDrafts[label.id]
			}
		}

		const onRenameLabel = async (label: FormsLabel): Promise<void> => {
			const name = labelNameDrafts[label.id]
			delete labelNameDrafts[label.id]
			if (name !== undefined) {
				await renameLabel(label, name)
			}
		}

		const onMoveLabel = async (
			label: FormsLabel,
			target: FormsLabel,
		): Promise<void> => {
			await moveLabel(label, target)
			await nextTick()
			sectionRefs.get(label.id)?.focusActions()
		}

		const onDeleteLabel = async (label: FormsLabel): Promise<void> => {
			const confirmed = await showConfirmation({
				name: t('forms', 'Delete label'),
				text: t(
					'forms',
					'Delete the label "{name}"? Its forms move back to "Your forms" or "Shared with you" unless they have other labels.',
					{ name: label.name },
					{ escape: false, sanitize: false },
				),
				labelConfirm: t('forms', 'Delete label'),
				labelReject: t('forms', 'Cancel'),
			})
			const index = sections.value.findIndex(
				(section) => section.label.id === label.id,
			)
			if (!confirmed || !(await deleteLabel(label))) {
				return
			}
			for (const form of [...forms.value, ...allSharedForms.value]) {
				if (form.labels?.includes(label.id)) {
					form.labels = form.labels.filter((id) => id !== label.id)
				}
			}
			await nextTick()
			const next =
				sections.value[index]?.label ?? sections.value[index - 1]?.label
			if (next) {
				sectionRefs.get(next.id)?.focus()
			}
		}

		const onCloneForm = async (id: number): Promise<void> => {
			try {
				const response = await axios.post(
					generateOcsUrl('apps/forms/api/v3/forms?fromId={id}', {
						id,
					}),
				)
				const newForm = OcsResponse2Data<FormsForm>(response)
				forms.value.unshift(newForm)
				filterText.value = ''
				router.push({
					name: 'edit',
					params: { hash: newForm.hash },
				})
				mobileCloseNavigation()
			} catch (error) {
				logger.error(`Unable to copy form ${id}`, { error })
				showError(t('forms', 'Unable to copy form'))
			}
		}

		const onDeleteForm = async (id: number): Promise<void> => {
			const formIndex = forms.value.findIndex((form) => form.id === id)
			if (formIndex < 0) {
				return
			}
			const deletedHash = forms.value[formIndex].hash

			forms.value.splice(formIndex, 1)
			deletedFormHash.value = deletedHash

			// Remove localStorage entry for this form's active response view
			try {
				localStorage.removeItem(
					`nextcloud_forms_${deletedHash}_activeResponseView`,
				)
			} catch (err) {
				logger.debug('Error removing localStorage entry for deleted form', {
					error: err,
				})
			}

			if (deletedHash === routeHash.value && route.name !== 'root') {
				// Navigate to root without triggering route guards
				router.replace({ name: 'root' })
			}
		}

		// Reset deletedFormHash when navigating away from the deleted form
		watch(
			() => route.name,
			(newRouteName: string | symbol | null | undefined) => {
				if (newRouteName === 'root') {
					deletedFormHash.value = null
				}
			},
		)

		// Close sidebar when a different form is selected
		watch(routeHash, () => {
			sidebarOpened.value = false
		})

		const onLastUpdatedByEventBus = (id: number): void => {
			const formIndex = forms.value.findIndex((form) => form.id === id)
			if (formIndex !== -1) {
				forms.value[formIndex].lastUpdated = moment().unix()
				forms.value.sort((b, a) => a.lastUpdated - b.lastUpdated)
			} else {
				const sharedFormIndex = allSharedForms.value.findIndex(
					(form) => form.id === id,
				)
				allSharedForms.value[sharedFormIndex].lastUpdated = moment().unix()
				allSharedForms.value.sort((b, a) => a.lastUpdated - b.lastUpdated)
			}
		}

		const onLastUpdatedByEventBusEvent = (event: unknown): void => {
			const id = Number(event)
			if (Number.isFinite(id)) {
				onLastUpdatedByEventBus(id)
			}
		}

		const onOwnershipTransferredEvent = (event: unknown): void => {
			const id = Number(event)
			if (Number.isFinite(id)) {
				void onDeleteForm(id)
			}
		}

		onMounted(async () => {
			await Promise.all([loadForms(), loadLabels()])
			cleanupStaleLocalStorageEntries()
			subscribe('forms:last-updated:set', onLastUpdatedByEventBusEvent)
			subscribe('forms:ownership-transfered', onOwnershipTransferredEvent)
		})

		onUnmounted(() => {
			unsubscribe('forms:last-updated:set', onLastUpdatedByEventBusEvent)
			unsubscribe('forms:ownership-transfered', onOwnershipTransferredEvent)
		})

		return {
			t,
			loading,
			formLoadingError,
			preloadedFormHash,
			sidebarOpened,
			sidebarActive,
			forms,
			ownFormIds,
			allSharedForms,
			showArchivedForms,
			filterText,
			hasNoFilterResults,
			isFiltering,
			canCreateForms,
			allowComments,
			isMobile,
			selectedForm,
			updateSelectedForm,
			canEdit,
			hasForms,
			labelNameDrafts,
			sections,
			sectionName,
			sectionActionsName,
			onSectionOpen,
			isOpenForm,
			shownForms,
			setSectionRef,
			onLabelActionsOpen,
			onMoveLabel,
			onRenameLabel,
			onDeleteLabel,
			archivedForms,
			routeHash,
			routeAllowed,
			mobileCloseNavigation,
			openSharing,
			loadForms,
			onNewForm,
			onCloneForm,
			onDeleteForm,
			onLastUpdatedByEventBus,
			IconListAdd,
			IconArrowDown,
			IconArrowUp,
			IconDelete,
			IconPencil,
			IconArchive,
			FormsIcon,
		}
	},
})
</script>

<style scoped lang="scss">
.forms-navigation-footer {
	display: flex;
	flex-direction: column;
	padding: var(--app-navigation-padding);
}

.forms-navigation__no-results {
	padding-inline: calc(var(--default-grid-baseline) * 4);
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.forms-emptycontent {
	height: 100%;
}
</style>
