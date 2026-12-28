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
					ref="filterField"
					v-model="filterText"
					:label="t('forms', 'Filter forms')">
					<template v-if="canCreateForms" #actions>
						<NcButton
							:aria-label="t('forms', 'Import form')"
							:disabled="Boolean(importing)"
							:title="t('forms', 'Import form')"
							variant="tertiary"
							@click="onImportForm">
							<template #icon>
								<NcIconSvgWrapper :svg="IconUpload" />
							</template>
						</NcButton>
						<NcActions
							v-if="teamForms"
							ref="newFormActions"
							:aria-busy="loadingTemplates"
							:aria-label="t('forms', 'New form')"
							:title="t('forms', 'New form')"
							variant="tertiary">
							<template #icon>
								<NcLoadingIcon v-if="loadingTemplates" />
								<NcIconSvgWrapper v-else :svg="FormsAddIcon" />
							</template>
							<NcActionButton closeAfterClick @click="onNewForm()">
								<template #icon>
									<NcIconSvgWrapper :svg="FormsIcon" />
								</template>
								{{ t('forms', 'New form') }}
							</NcActionButton>
							<NcActionButton
								closeAfterClick
								@click="teamDialog = { mode: 'create' }">
								<template #icon>
									<NcIconSvgWrapper :svg="IconTeam" />
								</template>
								{{ t('forms', 'New team form') }}
							</NcActionButton>
						</NcActions>
						<NcButton
							v-else
							:aria-busy="loadingTemplates"
							:aria-label="t('forms', 'New form')"
							:title="t('forms', 'New form')"
							variant="tertiary"
							@click="onNewForm()">
							<template #icon>
								<NcLoadingIcon v-if="loadingTemplates" />
								<NcIconSvgWrapper v-else :svg="FormsAddIcon" />
							</template>
						</NcButton>
					</template>
				</NcAppNavigationSearch>
			</template>

			<ul class="forms-navigation-overview">
				<NcAppNavigationItem
					:name="t('forms', 'Overview')"
					:to="{ name: 'root' }"
					@click="mobileCloseNavigation">
					<template #icon>
						<NcIconSvgWrapper :svg="IconHome" />
					</template>
				</NcAppNavigationItem>
			</ul>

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
				:actionsName="sectionActionsName(section.label)"
				@update:open="onSectionOpen(section.label, $event)"
				@update:actionsOpen="onLabelActionsOpen(section.label, $event)">
				<template
					v-if="
						section.label.id > 0 && renamingLabelId === section.label.id
					"
					#actions>
					<NcActionButton @click="renamingLabelId = null">
						<template #icon>
							<NcIconSvgWrapper :svg="IconArrowBack" />
						</template>
						{{ t('forms', 'Back') }}
					</NcActionButton>
					<NcActionInput
						:modelValue="
							labelNameDrafts[section.label.id] ?? section.label.name
						"
						:label="t('forms', 'Rename label')"
						:maxlength="labelNameMaxLength"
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
				</template>
				<template v-else-if="section.label.id > 0" #actions>
					<NcActionButton
						v-if="section.label.type === 'custom'"
						isMenu
						@click="renamingLabelId = section.label.id">
						<template #icon>
							<NcIconSvgWrapper :svg="IconPencil" />
						</template>
						{{ t('forms', 'Rename label') }}
					</NcActionButton>
					<NcActionButton
						v-if="index > 0"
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
						v-if="index < sections.length - 1"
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
						class="action--error"
						closeAfterClick
						@click="onDeleteSection(section.label)">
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
					:sharedIndicator="
						section.label.type !== 'shared' && !ownFormIds.has(form.id)
					"
					:unlisted="unlistedFormIds.has(form.id)"
					@openSharing="openSharing"
					@moved="focusMovedForm"
					@archiveToggled="focusNeighbourOf"
					@mobileCloseNavigation="mobileCloseNavigation"
					@clone="onCloneForm"
					@delete="onFormDeleted" />
				<li
					v-if="
						section.label.type === 'custom' && section.forms.length === 0
					"
					class="forms-navigation__empty-section">
					{{ t('forms', 'No forms with this label') }}
				</li>
			</AppNavigationSection>

			<p role="status" class="forms-navigation__no-results">
				<template v-if="hasNoFilterResults">
					{{ t('forms', 'No forms match your filter') }}
				</template>
			</p>

			<template #footer>
				<ul class="forms-navigation-footer">
					<NcAppNavigationItem
						:name="t('forms', 'Labels')"
						:to="{ name: 'labels' }"
						@click="mobileCloseNavigation">
						<template #icon>
							<NcIconSvgWrapper :svg="IconLabel" />
						</template>
					</NcAppNavigationItem>
					<NcAppNavigationItem
						v-if="archivedForms.length > 0"
						class="forms__archived-forms-toggle"
						:name="t('forms', 'Archived forms')"
						:to="{ name: 'archived' }"
						@click="mobileCloseNavigation">
						<template #icon>
							<NcIconSvgWrapper :svg="IconArchive" />
						</template>
					</NcAppNavigationItem>
					<NcAppNavigationItem
						v-if="showTrashEntry"
						:name="t('forms', 'Deleted forms')"
						:to="{ name: 'trash' }"
						@click="mobileCloseNavigation">
						<template #icon>
							<NcIconSvgWrapper :svg="IconDelete" />
						</template>
					</NcAppNavigationItem>
				</ul>
			</template>
		</NcAppNavigation>

		<NcAppContent v-if="importing" class="forms-importing">
			<NcEmptyContent class="forms-emptycontent" :name="importing">
				<template #icon>
					<NcLoadingIcon :size="64" />
				</template>
			</NcEmptyContent>
		</NcAppContent>

		<NcAppContent v-if="!loading && formsList" :pageHeading="formsListHeading">
			<LabelsList
				v-if="formsList === 'labels'"
				:forms="labelledForms"
				:loaded="labelsLoaded"
				@delete="onDeleteLabel" />
			<ArchivedFormsList
				v-else-if="formsList === 'archived'"
				:forms="archivedForms"
				:ownFormIds="ownFormIds"
				@archiveToggled="focusNeighbourOf"
				@clone="onCloneForm"
				@delete="onFormDeleted" />
			<TrashedFormsList
				v-else
				:forms="trashedForms"
				@restore="onRestoreForm"
				@delete="onDeleteFormPermanently" />
		</NcAppContent>

		<!-- Overview, no forms & loading emptycontents -->
		<NcAppContent
			v-else-if="loading || !routeHash || !routeAllowed"
			:pageHeading="
				loading || loadingError ? undefined : t('forms', 'Overview')
			">
			<NcEmptyContent
				v-if="loading"
				class="forms-emptycontent"
				:name="t('forms', 'Loading forms …')">
				<template #icon>
					<NcLoadingIcon :size="64" />
				</template>
			</NcEmptyContent>

			<NcEmptyContent
				v-else-if="loadingError"
				class="forms-emptycontent"
				role="alert"
				:name="
					{
						'rate-limit': t('forms', 'Too many requests'),
						generic: t(
							'forms',
							'An error occurred while loading the form',
						),
						list: t(
							'forms',
							'An error occurred while loading the forms list',
						),
					}[loadingError]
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
					<div class="form-buttons">
						<NcButton
							:aria-busy="loadingTemplates"
							variant="primary"
							@click="onNewForm()">
							<template v-if="loadingTemplates" #icon>
								<NcLoadingIcon />
							</template>
							{{ t('forms', 'Create a form') }}
						</NcButton>
						<NcButton variant="secondary" @click="onImportForm">
							{{ t('forms', 'Import a form') }}
						</NcButton>
					</div>
				</template>
			</NcEmptyContent>

			<FormsOverview
				v-else
				:canCreateForms="canCreateForms"
				:forms="recentForms"
				:loadingTemplates="loadingTemplates"
				:ownFormIds="ownFormIds"
				:templates="recentTemplates"
				:unlistedFormIds="unlistedFormIds"
				@archiveToggled="focusNeighbourOf"
				@newForm="onNewForm"
				@importForm="onImportForm"
				@openSharing="openSharing"
				@clone="onCloneForm"
				@delete="onFormDeleted" />
		</NcAppContent>

		<NcAppContent v-else-if="selectedForm.deletedAt">
			<NcEmptyContent
				class="forms-emptycontent"
				:name="t('forms', 'Form in the trash')"
				:description="trashedFormDescription">
				<template #icon>
					<NcIconSvgWrapper :svg="IconDelete" :size="64" />
				</template>
				<template v-if="canRestoreSelectedForm" #action>
					<NcButton
						variant="primary"
						@click="onRestoreForm(selectedForm.id)">
						<template #icon>
							<NcIconSvgWrapper :svg="IconRestore" />
						</template>
						{{ t('forms', 'Restore') }}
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

		<TeamDialog
			v-if="teamDialog"
			:mode="teamDialog.mode"
			:form="teamDialog.form"
			@close="onTeamDialogClose"
			@created="openNewForm" />
	</NcContent>
</template>

<script lang="ts">
import type { ComponentPublicInstance, Ref } from 'vue'
import type { FormsForm, FormsLabel, FormsTemplate } from './types/Entities.d.ts'

import axios, { isAxiosError } from '@nextcloud/axios'
import { showError, showSuccess, showUndo } from '@nextcloud/dialogs'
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
import NcActions from '@nextcloud/vue/components/NcActions'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationSearch from '@nextcloud/vue/components/NcAppNavigationSearch'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import AppNavigationForm from './components/AppNavigationForm.vue'
import AppNavigationSection from './components/AppNavigationSection.vue'
import ArchivedFormsList from './components/ArchivedFormsList.vue'
import FormsOverview from './components/FormsOverview.vue'
import LabelsList from './components/LabelsList.vue'
import TeamDialog from './components/TeamDialog.vue'
import TrashedFormsList from './components/TrashedFormsList.vue'
import Sidebar from './views/Sidebar.vue'
import FormsIcon from '../img/forms-dark.svg?raw'
import FormsAddIcon from '../img/forms_add.svg?raw'
import IconArchive from '../img/symbols/archive.svg?raw'
import IconArrowBack from '../img/symbols/arrow_back.svg?raw'
import IconArrowDown from '../img/symbols/arrow_downward.svg?raw'
import IconArrowUp from '../img/symbols/arrow_upward.svg?raw'
import IconDelete from '../img/symbols/delete.svg?raw'
import IconPencil from '../img/symbols/edit.svg?raw'
import IconTeam from '../img/symbols/group.svg?raw'
import IconRestore from '../img/symbols/history.svg?raw'
import IconHome from '../img/symbols/home.svg?raw'
import IconLabel from '../img/symbols/label.svg?raw'
import IconUpload from '../img/symbols/upload.svg?raw'
import { hideTemplates } from './composables/useHideTemplates.ts'
import {
	nameMaxLength as labelNameMaxLength,
	useLabels,
} from './composables/useLabels.ts'
import { useMoveCheck } from './composables/useMoveCheck.ts'
import {
	deleteFormPermanently,
	loadTrashedForms,
	permanentDeletionDate,
	restoreForm,
	trashEnabled,
} from './composables/useTrash.ts'
import { FormState } from './models/Constants.ts'
import { PERMISSION_TYPES } from './models/Permissions.ts'
import confirmDestructive from './utils/ConfirmDestructive.ts'
import { importForm } from './utils/FormFile.ts'
import {
	chooseTemplate,
	createFormFromTemplate,
	loadTemplates,
} from './utils/FormTemplates.ts'
import { getRefusal } from './utils/getRefusal.ts'
import logger from './utils/Logger.ts'
import OcsResponse2Data from './utils/OcsResponse2Data.ts'

const formsAppName = 'forms'

/** Number of forms and of templates the overview shows */
const recentFormsCount = 10
const recentTemplatesCount = 4

type SectionHandle = InstanceType<typeof AppNavigationSection>

export default defineComponent({
	// eslint-disable-next-line vue/multi-word-component-names
	name: 'Forms',

	components: {
		AppNavigationForm,
		AppNavigationSection,
		ArchivedFormsList,
		FormsOverview,
		LabelsList,
		TeamDialog,
		TrashedFormsList,
		NcIconSvgWrapper,
		NcActionButton,
		NcActionInput,
		NcActions,
		NcAppContent,
		NcAppNavigation,
		NcAppNavigationItem,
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
		/** What is shown while a form is created from a form file, empty otherwise */
		const importing = ref('')
		const loadingTemplates = ref(false)
		const creatingForm = ref(false)
		/** The most recently changed templates */
		const recentTemplates = ref<FormsTemplate[] | null>(null)
		const formsLoaded = ref(false)
		/** Whether the own or the shared forms could not be loaded */
		const listFailed = ref(false)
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
		const trashedForms = ref<FormsForm[]>([])
		/** The list of labels, archived or deleted forms shown instead of a form */
		const formsList = computed(
			() =>
				(['labels', 'archived', 'trash'] as const).find(
					(name) => name === route.name,
				) ?? null,
		)
		const formsListHeading = computed(() => {
			switch (formsList.value) {
				case 'labels':
					return t('forms', 'Labels')
				case 'archived':
					return t('forms', 'Archived forms')
				default:
					return t('forms', 'Deleted forms')
			}
		})
		const showTrashEntry = computed(
			() => trashEnabled.value || trashedForms.value.length > 0,
		)
		const filterText = ref('')
		const appConfig = loadState(formsAppName, 'appConfig') as {
			canCreateForms?: boolean
			allowComments?: boolean
		}
		const canCreateForms = ref(Boolean(appConfig?.canCreateForms))
		const allowComments = ref(Boolean(appConfig?.allowComments))
		/** Whether the user can put forms into a team */
		const teamForms = loadState<boolean>(formsAppName, 'teamForms', false)
		const teamDialog = ref<{
			mode: 'create' | 'copy'
			form?: FormsForm
		} | null>(null)
		const deletedFormHash = ref<string | null>(null)

		const routeHash = computed<string | undefined>(() => {
			const hash = route.params.hash
			if (Array.isArray(hash)) {
				return hash[0]
			}
			return hash as string | undefined
		})

		/**
		 * Find a form of the navigation or of the trash by its hash
		 *
		 * @param hash The hash of the form.
		 */
		const findKnownForm = (hash: string | undefined): FormsForm | undefined =>
			[...forms.value, ...allSharedForms.value, ...trashedForms.value].find(
				(form) => form.hash === hash,
			)

		const newFormActions = ref<{ $el: HTMLElement } | null>(null)

		/**
		 * Find a form of the navigation by its id
		 *
		 * @param id The id of the form.
		 */
		const findListedForm = (id: number): FormsForm | undefined =>
			[...forms.value, ...allSharedForms.value].find((form) => form.id === id)

		const routeAllowed = computed<boolean>(() => {
			if (!routeHash.value) {
				return false
			}

			// Don't try to fetch if this form was just deleted
			if (deletedFormHash.value === routeHash.value) {
				return false
			}

			const form = findKnownForm(routeHash.value)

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

			if (route.name === 'prefill') {
				return form?.permissions.includes(PERMISSION_TYPES.PERMISSION_EDIT)
			}

			return form?.permissions.includes(String(route.name ?? ''))
		})

		const selectedForm = computed<FormsForm | Record<string, never>>(() => {
			if (routeAllowed.value) {
				return findKnownForm(routeHash.value) || {}
			}
			return {}
		})

		/** The own and shared forms of the user that are not in the trash */
		const listedForms = computed(() =>
			[...forms.value, ...allSharedForms.value].filter(
				(form) => !form.deletedAt,
			),
		)

		/** The forms that can have labels of the user, also those in the trash */
		const labelledForms = computed(() => [
			...listedForms.value,
			...trashedForms.value,
		])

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
					ownerDisplayName:
						allSharedForms.value[sharedIndex].ownerDisplayName,

					favorite: allSharedForms.value[sharedIndex].favorite,
					labels: allSharedForms.value[sharedIndex].labels,
				}
			}
		}

		useMoveCheck(() => selectedForm.value, updateSelectedForm)

		const canEdit = computed(() => {
			return selectedForm.value.permissions?.includes(
				PERMISSION_TYPES.PERMISSION_EDIT,
			)
		})

		const hasForms = computed(() => {
			return (
				allSharedForms.value.length > 0
				|| forms.value.length > 0
				|| trashedForms.value.length > 0
			)
		})

		/** Why the app shows an error instead of a form or the overview, null if it does not */
		const loadingError = computed(
			() =>
				formLoadingError.value
				?? (listFailed.value && !hasForms.value ? 'list' : null),
		)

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

		const labelIds = computed(
			() => new Set(customLabels.value.map((label) => label.id)),
		)

		const foldedLabelNames = computed(
			() =>
				new Map(
					customLabels.value.map((label) => [
						label.id,
						foldText(label.name),
					]),
				),
		)

		/** The own and shared forms that are not archived or in the trash, most recently updated first */
		const activeForms = computed(() =>
			listedForms.value
				.filter((form) => form.state !== FormState.FormArchived)
				.sort((a, b) => b.lastUpdated - a.lastUpdated),
		)

		const recentForms = computed(() =>
			activeForms.value.slice(0, recentFormsCount),
		)

		const foldedTitles = computed(
			() =>
				new Map(
					activeForms.value.map((form) => [
						form.id,
						foldText(form.title || t('forms', 'New form')),
					]),
				),
		)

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

		const labelsLoaded = ref(false)

		/**
		 * The navigation sections in the user's order with the forms each lists. Labels and
		 * built-in sections come from the server; none show until they are loaded, and the
		 * built-in sections show in their default order if they could not be loaded. A
		 * section without forms is hidden. While the filter is used, a label whose name
		 * matches shows even without forms and lists all its forms, those whose title
		 * matches first, every other section only the forms whose title matches.
		 */
		const sections = computed(() => {
			if (!labelsLoaded.value) {
				return []
			}
			const query = isFiltering.value ? filterQuery.value : null
			const matchingLabelIds = new Set(
				query === null
					? []
					: [...foldedLabelNames.value]
							.filter(([, name]) => name.includes(query))
							.map(([id]) => id),
			)
			const builtIn: Record<
				Exclude<FormsLabel['type'], 'custom'>,
				FormsForm[]
			> = { favorites: [], owned: [], shared: [] }
			const byLabel = new Map<number, FormsForm[]>()
			const byLabelName = new Map<number, FormsForm[]>()
			for (const form of activeForms.value) {
				const titleMatches =
					query === null
					|| foldedTitles.value.get(form.id)!.includes(query)
				let grouped = Boolean(form.favorite)
				if (form.favorite && titleMatches) {
					builtIn.favorites.push(form)
				}
				for (const id of form.labels ?? []) {
					if (!labelIds.value.has(id)) {
						continue
					}
					grouped = true
					if (titleMatches || matchingLabelIds.has(id)) {
						const target = titleMatches ? byLabel : byLabelName
						const list = target.get(id)
						if (list) {
							list.push(form)
						} else {
							target.set(id, [form])
						}
					}
				}
				if (!grouped && titleMatches) {
					builtIn[ownFormIds.value.has(form.id) ? 'owned' : 'shared'].push(
						form,
					)
				}
			}
			return (labels.value.length > 0 ? labels.value : defaultSections)
				.map((label) => ({
					label,
					forms:
						label.type === 'custom'
							? [
									...(byLabel.get(label.id) ?? []),
									...(byLabelName.get(label.id) ?? []),
								]
							: builtIn[label.type],
				}))
				.filter(
					({ label, forms: sectionForms }) =>
						sectionForms.length > 0 || matchingLabelIds.has(label.id),
				)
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
				&& labelsLoaded.value
				&& sections.value.length === 0,
		)

		const archivedForms = computed(() =>
			listedForms.value.filter(
				(form) => form.state === FormState.FormArchived,
			),
		)

		const mobileCloseNavigation = () => {
			if (isMobile.value) {
				emit('toggle-navigation', { open: false })
			}
		}

		const openSharing = async (hash: string): Promise<void> => {
			if (hash !== routeHash.value) {
				await router.push({ name: 'edit', params: { hash } })
				await nextTick()
				if (hash !== routeHash.value) {
					return
				}
			}

			sidebarActive.value = 'forms-sharing'
			sidebarOpened.value = true
		}

		/**
		 * @param type Which forms to load.
		 * @param list Gets the forms, unchanged if they cannot be loaded.
		 */
		const loadFormsList = async (
			type: 'owned' | 'shared',
			list: Ref<FormsForm[]>,
		): Promise<void> => {
			try {
				const response = await axios.get(
					generateOcsUrl('apps/forms/api/v3/forms'),
					{ params: { type } },
				)
				list.value = OcsResponse2Data(response)
			} catch (error) {
				listFailed.value = true
				logger.error(`Error while loading ${type} forms list`, { error })
				showError(
					t('forms', 'An error occurred while loading the forms list'),
				)
			}
		}

		const loadForms = async () => {
			loading.value = true
			await Promise.all([
				loadFormsList('owned', forms),
				loadFormsList('shared', allSharedForms),
				loadTrashedForms()
					.then((trashed) => {
						trashedForms.value = trashed
					})
					.catch((error) => {
						logger.error('Error while loading deleted forms list', {
							error,
						})
					}),
			])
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
					|| findKnownForm(hash) !== undefined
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

		/**
		 * Create a form from a form file, list it in the navigation and open it.
		 *
		 * @param loadingText What to show while it is created.
		 * @param create Creates the form and calls its parameter when it starts, returns null if none was created.
		 * @param focused What gets the focus back if none was created.
		 */
		const openImportedForm = async (
			loadingText: string,
			create: (onStart: () => void) => Promise<FormsForm | null>,
			focused = document.activeElement,
		): Promise<void> => {
			let newForm: FormsForm | null = null
			try {
				newForm = await create(() => {
					importing.value = loadingText
					mobileCloseNavigation()
				})
				if (!newForm) {
					return
				}
				if (newForm.labels?.length) {
					await loadLabels()
				}
				forms.value.unshift(newForm)
				filterText.value = ''
				await router.push({
					name: 'edit',
					params: { hash: newForm.hash },
				})
				await nextTick()
			} finally {
				importing.value = ''
				await nextTick()
				if (
					!newForm
					&& document.activeElement === document.body
					&& focused instanceof HTMLElement
				) {
					focused.focus()
				}
			}
		}

		/**
		 * List a form of the user first, with their own forms or with the shared ones
		 *
		 * @param form The form.
		 */
		const listForm = (form: FormsForm): void => {
			const list = form.isOwner ? forms : allSharedForms
			list.value = [form, ...list.value.filter(({ id }) => id !== form.id)]
		}

		/**
		 * List a form that was just created and open it
		 *
		 * @param form The form.
		 */
		const openNewForm = async (form: FormsForm): Promise<void> => {
			listForm({ ...form, labels: [] })
			filterText.value = ''
			await router.push({ name: 'edit', params: { hash: form.hash } })
			mobileCloseNavigation()
		}

		const createBlankForm = async (): Promise<void> => {
			let newForm: FormsForm
			try {
				const response = await axios.post(
					generateOcsUrl('apps/forms/api/v3/forms'),
				)
				newForm = OcsResponse2Data<FormsForm>(response)
			} catch (error) {
				logger.error('Unable to create new form', { error })
				showError(t('forms', 'Unable to create a new form'))
				return
			}
			await openNewForm(newForm)
		}

		/**
		 * Create a form and open it.
		 *
		 * @param choice The template or 'blank' for a form without one, by default the user chooses.
		 */
		const onNewForm = async (
			choice?: FormsTemplate | 'blank',
		): Promise<void> => {
			if (creatingForm.value) {
				return
			}
			creatingForm.value = true
			const focused = document.activeElement
			try {
				let template: FormsTemplate | 'blank' | null | undefined = choice
				if (!template) {
					loadingTemplates.value = true
					template = await chooseTemplate(() => {
						loadingTemplates.value = false
					})
				}
				if (template === 'blank') {
					await createBlankForm()
				} else if (template) {
					const chosen = template
					await openImportedForm(
						t('forms', 'Creating form …'),
						(onStart) => createFormFromTemplate(chosen, onStart),
						focused,
					)
				}
			} finally {
				creatingForm.value = false
			}
		}

		const labelNameDrafts = reactive<Record<number, string>>({})
		const renamingLabelId = ref<number | null>(null)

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

		const filterField = ref<ComponentPublicInstance | null>(null)

		/**
		 * Move the focus to the navigation filter.
		 */
		const focusFilter = (): void => {
			filterField.value?.$el.querySelector('input')?.focus()
		}

		/**
		 * Move the focus to the link of a form that moved to another navigation section, to the
		 * toggle of the collapsed section listing it, or to the navigation filter if no section
		 * lists it, unless the focus is elsewhere already.
		 *
		 * @param formId The id of the form.
		 */
		const focusMovedForm = async (formId: number): Promise<void> => {
			await nextTick()
			if (document.activeElement !== document.body) {
				return
			}
			const link = document.querySelector<HTMLElement>(
				`#app-navigation-vue [data-form-id="${formId}"] a`,
			)
			if (link) {
				link.focus()
				return
			}
			const section = sections.value.find(({ forms: sectionForms }) =>
				sectionForms.some((form) => form.id === formId),
			)
			if (section) {
				sectionRefs.get(section.label.id)?.focus()
			} else {
				focusFilter()
			}
		}

		/**
		 * Close the dialog and return the focus to where it was opened from
		 */
		const onTeamDialogClose = async (): Promise<void> => {
			const formId = teamDialog.value?.form?.id
			teamDialog.value = null
			if (formId !== undefined) {
				void focusMovedForm(formId)
				return
			}
			await nextTick()
			if (document.activeElement === document.body) {
				newFormActions.value?.$el.querySelector('button')?.focus()
			}
		}

		/**
		 * Move the focus to the link of the form next to a form that is removed from its list, or
		 * to the heading of the list or the navigation filter if it was the last one, once the
		 * focus got lost with it.
		 *
		 * @param item The entry of the removed form.
		 */
		const focusNeighbourOf = async (item?: Element): Promise<void> => {
			const neighbours = [
				item?.nextElementSibling,
				item?.previousElementSibling,
			]
			const heading = item
				?.closest('.forms-list')
				?.querySelector<HTMLElement>('.forms-list__heading')
			await nextTick()
			if (document.activeElement !== document.body) {
				return
			}
			const link = neighbours
				.find((neighbour) => neighbour?.isConnected)
				?.querySelector<HTMLElement>('a')
			if (link) {
				link.focus()
			} else if (heading?.isConnected) {
				heading.focus()
			} else {
				focusFilter()
			}
		}

		/**
		 * Leave the rename submenu and drop the name typed into it when a label's menu closes.
		 *
		 * @param label The label.
		 * @param open Whether the menu is open.
		 */
		const onLabelActionsOpen = (label: FormsLabel, open: boolean): void => {
			if (!open) {
				renamingLabelId.value = null
				delete labelNameDrafts[label.id]
			}
		}

		const onRenameLabel = async (label: FormsLabel): Promise<void> => {
			const name = labelNameDrafts[label.id]
			if (name !== undefined && (await renameLabel(label, name))) {
				delete labelNameDrafts[label.id]
				await nextTick()
				if (
					!sections.value.some((section) => section.label.id === label.id)
				) {
					renamingLabelId.value = null
					if (document.activeElement === document.body) {
						focusFilter()
					}
				}
			}
		}

		const onMoveLabel = async (
			label: FormsLabel,
			target: FormsLabel,
		): Promise<void> => {
			const saved = moveLabel(label, target)
			await nextTick()
			sectionRefs.get(label.id)?.focusActions()
			await saved
		}

		/**
		 * Delete a label once the user confirmed it, and take it off the forms.
		 *
		 * @param label The label.
		 * @return True if the label was deleted.
		 */
		const onDeleteLabel = async (label: FormsLabel): Promise<boolean> => {
			const confirmed = await confirmDestructive({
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
			if (!confirmed || !(await deleteLabel(label))) {
				return false
			}
			for (const form of [...forms.value, ...allSharedForms.value]) {
				if (form.labels?.includes(label.id)) {
					form.labels = form.labels.filter((id) => id !== label.id)
				}
			}
			return true
		}

		/**
		 * Delete the label of a navigation section and move the focus to the section next to it.
		 *
		 * @param label The label.
		 */
		const onDeleteSection = async (label: FormsLabel): Promise<void> => {
			const index = sections.value.findIndex(
				(section) => section.label.id === label.id,
			)
			if (!(await onDeleteLabel(label))) {
				return
			}
			await nextTick()
			const next =
				sections.value[index]?.label ?? sections.value[index - 1]?.label
			if (next) {
				sectionRefs.get(next.id)?.focus()
			} else {
				focusFilter()
			}
		}

		const onCloneForm = async (id: number): Promise<void> => {
			const form = findListedForm(id)
			if (teamForms && form?.teamId) {
				teamDialog.value = { mode: 'copy', form }
				return
			}
			try {
				const response = await axios.post(
					generateOcsUrl('apps/forms/api/v3/forms?fromId={id}', {
						id,
					}),
				)
				await openNewForm(OcsResponse2Data<FormsForm>(response))
			} catch (error) {
				logger.error(`Unable to copy form ${id}`, { error })
				showError(t('forms', 'Unable to copy form'))
			}
		}

		const onImportForm = async (): Promise<void> => {
			await openImportedForm(t('forms', 'Importing form …'), importForm)
		}

		const onDeleteForm = async (id: number): Promise<void> => {
			const deletedHash = findListedForm(id)?.hash
			if (deletedHash === undefined) {
				return
			}

			forms.value = forms.value.filter((form) => form.id !== id)
			allSharedForms.value = allSharedForms.value.filter(
				(form) => form.id !== id,
			)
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

		/**
		 * Take a form out of the trash and list it in the navigation again
		 *
		 * @param id The id of the form.
		 */
		const onRestoreForm = async (id: number): Promise<void> => {
			try {
				const restored = await restoreForm(id)
				trashedForms.value = trashedForms.value.filter(
					(form) => form.id !== id,
				)
				allSharedForms.value = allSharedForms.value.filter(
					(form) => form.id !== id,
				)
				unlistedFormIds.value.delete(id)
				if (deletedFormHash.value === restored.hash) {
					deletedFormHash.value = null
				}
				if (preloadedFormHash.value === restored.hash) {
					preloadedFormHash.value = null
				}
				listForm(restored)
				void focusMovedForm(id)
			} catch (error) {
				logger.error(`Unable to restore form ${id}`, { error })
				showError(
					getRefusal(error) ?? t('forms', 'Unable to restore the form'),
				)
			}
		}

		/**
		 * Remove a form the user deleted from the navigation, and offer to undo it if it went to the trash
		 *
		 * @param id The id of the form.
		 * @param permanent Whether the form was deleted permanently instead of moved to the trash.
		 * @param item The entry the form was deleted with.
		 */
		const onFormDeleted = (
			id: number,
			permanent = false,
			item?: Element,
		): void => {
			const form = findListedForm(id)
			void onDeleteForm(id)
			void focusNeighbourOf(item)
			if (!form || permanent) {
				return
			}

			trashedForms.value.unshift({ ...form, deletedAt: moment().unix() })
			deletedFormHash.value = null
			showUndo(
				t(
					'forms',
					'{title} was moved to the trash',
					{ title: form.title || t('forms', 'New form') },
					{ escape: false, sanitize: false },
				),
				() => {
					void onRestoreForm(id)
				},
			)
		}

		/**
		 * Delete a form in the trash permanently
		 *
		 * @param id The id of the form.
		 */
		const onDeleteFormPermanently = async (id: number): Promise<void> => {
			try {
				await deleteFormPermanently(id)
				trashedForms.value = trashedForms.value.filter(
					(form) => form.id !== id,
				)
			} catch (error) {
				logger.error(`Unable to delete form ${id} permanently`, { error })
				showError(
					getRefusal(error)
						?? t('forms', 'Unable to delete the form permanently'),
				)
			}
		}

		const canRestoreSelectedForm = computed(() =>
			Boolean(selectedForm.value.canTrash),
		)

		const trashedFormDescription = computed(() => {
			const date = permanentDeletionDate(selectedForm.value as FormsForm)
			const deletion = date
				? t(
						'forms',
						'It will be deleted permanently on {date}.',
						{ date: moment(date).format('LL') },
						{ escape: false, sanitize: false },
					)
				: ''
			const description = canRestoreSelectedForm.value
				? t(
						'forms',
						'This form is in the trash and does not take responses.',
					)
				: selectedForm.value.teamId
					? t(
							'forms',
							'This form is in the trash and does not take responses. Only the owner and admins of its team and the member who added it can restore it.',
						)
					: t(
							'forms',
							'This form is in the trash and does not take responses. Only its owner can restore it.',
						)
			return `${description} ${deletion}`.trim()
		})

		// Reset deletedFormHash when navigating away from the deleted form
		watch(
			() => route.name,
			(newRouteName: string | symbol | null | undefined) => {
				if (newRouteName === 'root') {
					deletedFormHash.value = null
				}
			},
		)

		/** The number of the latest request, whose templates are shown */
		let templatesRequest = 0

		/**
		 * Load the templates of the overview. It shows none if that fails.
		 * The focus moves to the first card if what had it is gone.
		 */
		const loadRecentTemplates = async (): Promise<void> => {
			const request = ++templatesRequest
			let templates: FormsTemplate[] = []
			try {
				templates = await loadTemplates(recentTemplatesCount)
			} catch (error) {
				logger.error('Unable to load the form templates', { error })
			}
			if (request !== templatesRequest) {
				return
			}
			const focused = document.activeElement
			recentTemplates.value = templates
			await nextTick()
			if (!focused?.isConnected) {
				document
					.querySelector<HTMLElement>('.template-cards--row button')
					?.focus()
			}
		}

		const showsTemplates = computed(
			() =>
				canCreateForms.value
				&& !hideTemplates.value
				&& !loadingError.value
				&& (route.name === 'root'
					|| (Boolean(routeHash.value)
						&& !loading.value
						&& !routeAllowed.value)),
		)

		const refreshRecentTemplates = (): void => {
			if (showsTemplates.value) {
				void loadRecentTemplates()
			}
		}

		watch(showsTemplates, refreshRecentTemplates, { immediate: true })

		// Close sidebar when a different form is selected, unless its address asks for the sidebar
		watch(routeHash, () => {
			sidebarOpened.value = route.hash === '#sharing'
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

		const onFormGoneEvent = (event: unknown): void => {
			const id = Number(event)
			if (Number.isFinite(id)) {
				void onDeleteForm(id)
			}
		}

		/**
		 * Load the forms again after one was moved to or from a team
		 *
		 * @param event The id of the form and the name of the team or list it was moved to.
		 */
		const onFormMovedEvent = async (event: unknown): Promise<void> => {
			const { id, target } = event as { id: number; target: string }
			sidebarOpened.value = false
			await loadForms()
			const form = findListedForm(id)
			showSuccess(
				form?.lockedUntil === 0
					? t(
							'forms',
							'The form was moved to {target}. It is locked until its files are moved as well.',
							{ target },
							{ escape: false, sanitize: false },
						)
					: t(
							'forms',
							'The form was moved to {target}.',
							{ target },
							{ escape: false, sanitize: false },
						),
			)
			void focusMovedForm(id)
		}

		onMounted(async () => {
			await Promise.all([
				loadForms(),
				loadLabels().then(() => {
					labelsLoaded.value = true
				}),
			])
			cleanupStaleLocalStorageEntries()
			subscribe('forms:last-updated:set', onLastUpdatedByEventBusEvent)
			subscribe('forms:ownership-transfered', onFormGoneEvent)
			subscribe('forms:gone', onFormGoneEvent)
			subscribe('forms:templates:changed', refreshRecentTemplates)
			subscribe('forms:moved', onFormMovedEvent)
		})

		onUnmounted(() => {
			unsubscribe('forms:last-updated:set', onLastUpdatedByEventBusEvent)
			unsubscribe('forms:ownership-transfered', onFormGoneEvent)
			unsubscribe('forms:gone', onFormGoneEvent)
			unsubscribe('forms:templates:changed', refreshRecentTemplates)
			unsubscribe('forms:moved', onFormMovedEvent)
		})

		return {
			t,
			importing,
			loadingTemplates,
			recentTemplates,
			recentForms,
			loading,
			loadingError,
			preloadedFormHash,
			unlistedFormIds,
			sidebarOpened,
			sidebarActive,
			forms,
			ownFormIds,
			allSharedForms,
			filterText,
			hasNoFilterResults,
			filterField,
			isFiltering,
			canCreateForms,
			allowComments,
			isMobile,
			selectedForm,
			updateSelectedForm,
			canEdit,
			hasForms,
			labelNameDrafts,
			renamingLabelId,
			sections,
			sectionName,
			sectionActionsName,
			onSectionOpen,
			isOpenForm,
			shownForms,
			setSectionRef,
			focusMovedForm,
			focusNeighbourOf,
			labelNameMaxLength,
			onLabelActionsOpen,
			onMoveLabel,
			onRenameLabel,
			onDeleteLabel,
			onDeleteSection,
			labelsLoaded,
			labelledForms,
			archivedForms,
			routeHash,
			routeAllowed,
			mobileCloseNavigation,
			openSharing,
			loadForms,
			onNewForm,
			onCloneForm,
			onDeleteForm,
			onFormDeleted,
			onRestoreForm,
			onDeleteFormPermanently,
			trashedForms,
			showTrashEntry,
			formsList,
			formsListHeading,
			canRestoreSelectedForm,
			trashedFormDescription,
			onImportForm,
			onLastUpdatedByEventBus,
			IconArrowBack,
			IconArrowDown,
			IconArrowUp,
			IconDelete,
			IconLabel,
			IconPencil,
			IconArchive,
			IconHome,
			IconRestore,
			IconTeam,
			teamForms,
			teamDialog,
			newFormActions,
			onTeamDialogClose,
			openNewForm,
			FormsAddIcon,
			IconUpload,
			FormsIcon,
		}
	},
})
</script>

<style scoped lang="scss">
.form-buttons {
	display: flex;
	flex-wrap: wrap;
	justify-content: center;
	gap: var(--default-grid-baseline);
}

.forms-navigation-overview {
	padding-inline: var(--app-navigation-padding);
}

.forms-navigation-footer {
	display: flex;
	flex-direction: column;
	padding: var(--app-navigation-padding);
}

.forms-navigation__empty-section {
	padding-inline: calc(var(--default-grid-baseline) * 4);
	color: var(--color-text-maxcontrast);
}

.forms-navigation__no-results {
	padding-inline: calc(var(--default-grid-baseline) * 4);
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.forms-emptycontent {
	height: 100%;
}

/* Hides the open form, which stays mounted during an import */
.forms-importing ~ :deep(*) {
	display: none !important;
}
</style>
