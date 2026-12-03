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
					:label="t('forms', 'Filter forms')" />
			</template>

			<AppNavigationSection
				v-if="favoriteForms.length > 0"
				ref="favoritesSection"
				:name="t('forms', 'Favorites')"
				:open="isSectionOpen('favorites')"
				:alwaysOpen="isFiltering"
				:keepList="isOpenFormIn(favoriteForms)"
				@update:open="setSectionOpen('favorites', $event)">
				<AppNavigationForm
					v-for="form in shownForms(favoriteForms, 'favorites')"
					:key="form.id"
					:form="form"
					:readOnly="!ownFormIds.has(form.id)"
					:sharedIndicator="!ownFormIds.has(form.id)"
					@openSharing="openSharing"
					@moved="focusMovedForm"
					@mobileCloseNavigation="mobileCloseNavigation"
					@clone="onCloneForm"
					@delete="onDeleteForm" />
			</AppNavigationSection>

			<AppNavigationSection
				v-if="canCreateForms || ownedForms.length > 0"
				ref="ownedSection"
				:name="t('forms', 'Your forms')"
				:open="isSectionOpen('owned')"
				:alwaysOpen="isFiltering || ownedForms.length === 0"
				:keepList="isOpenFormIn(ownedForms)"
				@update:open="setSectionOpen('owned', $event)">
				<template v-if="canCreateForms" #actions>
					<NcActionButton @click="onNewForm">
						<template #icon>
							<NcIconSvgWrapper :svg="IconPlus" />
						</template>
						{{ t('forms', 'New form') }}
					</NcActionButton>
				</template>
				<AppNavigationForm
					v-for="form in shownForms(ownedForms, 'owned')"
					:key="form.id"
					:form="form"
					@openSharing="openSharing"
					@moved="focusMovedForm"
					@mobileCloseNavigation="mobileCloseNavigation"
					@clone="onCloneForm"
					@delete="onDeleteForm" />
			</AppNavigationSection>

			<AppNavigationSection
				v-if="sharedForms.length > 0"
				ref="sharedSection"
				:name="t('forms', 'Shared with you')"
				:open="isSectionOpen('shared')"
				:alwaysOpen="isFiltering"
				:keepList="isOpenFormIn(sharedForms)"
				@update:open="setSectionOpen('shared', $event)">
				<AppNavigationForm
					v-for="form in shownForms(sharedForms, 'shared')"
					:key="form.id"
					:form="form"
					readOnly
					:unlisted="unlistedFormIds.has(form.id)"
					@openSharing="openSharing"
					@moved="focusMovedForm"
					@clone="onCloneForm"
					@mobileCloseNavigation="mobileCloseNavigation" />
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
import type { FormsForm } from './types/Entities.d.ts'

import IconPlus from '@material-symbols/svg-400/outlined/add.svg?raw'
import IconArchive from '@material-symbols/svg-400/outlined/archive.svg?raw'
import { getCurrentUser } from '@nextcloud/auth'
import axios, { isAxiosError } from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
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
	ref,
	useTemplateRef,
	watch,
} from 'vue'
import { useRoute, useRouter } from 'vue-router'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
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
import { FormState } from './models/Constants.ts'
import { PERMISSION_TYPES } from './models/Permissions.ts'
import logger from './utils/Logger.ts'
import OcsResponse2Data from './utils/OcsResponse2Data.ts'

const formsAppName = 'forms'

export default defineComponent({
	// eslint-disable-next-line vue/multi-word-component-names
	name: 'Forms',

	components: {
		AppNavigationForm,
		AppNavigationSection,
		ArchivedFormsModal,
		NcIconSvgWrapper,
		NcActionButton,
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
		/** Ids of the forms opened by their link that the navigation does not list */
		const unlistedFormIds = ref(new Set<number>())
		const initialHash = router.resolve(router.options.history.location).params
			.hash
		const initialFormId = loadState<number | 'invalid'>(
			formsAppName,
			'formId',
			'invalid',
		)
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

		/**
		 * Filter the forms that are not archived and whose title contains the navigation filter text.
		 *
		 * @param list The forms to filter.
		 * @return The matching forms, most recently updated first.
		 */
		const filterActiveForms = (list: FormsForm[]): FormsForm[] =>
			list
				.filter(
					(form) =>
						form.state !== FormState.FormArchived
						&& foldText(form.title || t('forms', 'New form')).includes(
							filterQuery.value,
						),
				)
				.sort((a, b) => b.lastUpdated - a.lastUpdated)

		const ownFormIds = computed(
			() => new Set(forms.value.map((form) => form.id)),
		)

		const favoriteForms = computed(() =>
			filterActiveForms([...forms.value, ...allSharedForms.value]).filter(
				(form) => form.favorite,
			),
		)

		const ownedForms = computed(() =>
			filterActiveForms(forms.value).filter((form) => !form.favorite),
		)

		const sharedForms = computed(() =>
			filterActiveForms(allSharedForms.value).filter((form) => !form.favorite),
		)

		const collapsedSectionsKey = `nextcloud_forms_${getCurrentUser()?.uid}_collapsedNavigationSections`
		/**
		 * The navigation sections collapsed in this browser.
		 *
		 * @return The section ids, none if the stored value is unreadable.
		 */
		const readCollapsedSections = (): string[] => {
			try {
				const sections = JSON.parse(
					localStorage.getItem(collapsedSectionsKey) ?? '[]',
				)
				return Array.isArray(sections) ? sections : []
			} catch {
				return []
			}
		}
		const collapsedSections = ref(readCollapsedSections())

		const isFiltering = computed(() => filterQuery.value !== '')

		/**
		 * Whether a navigation section shows its forms; all do while the filter is used.
		 *
		 * @param section The section id.
		 * @return True if the section is open.
		 */
		const isSectionOpen = (section: string): boolean =>
			isFiltering.value || !collapsedSections.value.includes(section)

		/**
		 * Whether the form open in the app is in a list.
		 *
		 * @param list The forms of a section.
		 * @return True if the open form is one of them.
		 */
		const isOpenFormIn = (list: FormsForm[]): boolean =>
			list.some((form) => form.hash === routeHash.value)

		/**
		 * The forms a section shows: all while it is open, otherwise only the form open in the app.
		 *
		 * @param list The forms of the section.
		 * @param section The section id.
		 * @return The forms to show.
		 */
		const shownForms = (list: FormsForm[], section: string): FormsForm[] =>
			isSectionOpen(section)
				? list
				: list.filter((form) => form.hash === routeHash.value)

		/**
		 * Open or collapse a navigation section and remember it in this browser.
		 *
		 * @param section The section id.
		 * @param open True to show the forms of the section.
		 */
		const setSectionOpen = (section: string, open: boolean): void => {
			collapsedSections.value = open
				? collapsedSections.value.filter((id) => id !== section)
				: [...new Set([...collapsedSections.value, section])]
			try {
				localStorage.setItem(
					collapsedSectionsKey,
					JSON.stringify(collapsedSections.value),
				)
			} catch (error) {
				logger.debug('Could not store the collapsed navigation sections', {
					error,
				})
			}
		}

		const favoritesSection = useTemplateRef<{ focus(): void }>(
			'favoritesSection',
		)
		const ownedSection = useTemplateRef<{ focus(): void }>('ownedSection')
		const sharedSection = useTemplateRef<{ focus(): void }>('sharedSection')

		/**
		 * Move the focus to the link of a form that moved to another navigation section, or to
		 * the toggle of the collapsed section listing it, unless the focus is elsewhere already.
		 *
		 * @param formId The id of the form.
		 */
		const focusMovedForm = async (formId: number): Promise<void> => {
			await nextTick()
			if (document.activeElement !== document.body) {
				return
			}
			const link = document.querySelector<HTMLElement>(
				`[data-form-id="${formId}"] a`,
			)
			if (link) {
				link.focus()
				return
			}
			const lists = [
				[favoriteForms, favoritesSection],
				[ownedForms, ownedSection],
				[sharedForms, sharedSection],
			] as const
			lists
				.find(([list]) => list.value.some((form) => form.id === formId))?.[1]
				.value?.focus()
		}

		const hasNoFilterResults = computed(
			() =>
				filterQuery.value !== ''
				&& favoriteForms.value.length === 0
				&& ownedForms.value.length === 0
				&& sharedForms.value.length === 0,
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
					unlistedFormIds.value.add(form.id)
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
			await loadForms()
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
			unlistedFormIds,
			sidebarOpened,
			sidebarActive,
			forms,
			ownFormIds,
			allSharedForms,
			showArchivedForms,
			filterText,
			hasNoFilterResults,
			isFiltering,
			isSectionOpen,
			isOpenFormIn,
			shownForms,
			setSectionOpen,
			focusMovedForm,
			canCreateForms,
			allowComments,
			isMobile,
			selectedForm,
			updateSelectedForm,
			canEdit,
			hasForms,
			favoriteForms,
			ownedForms,
			sharedForms,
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
			IconPlus,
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
