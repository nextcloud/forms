<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div ref="root" class="team-page-form" tabindex="-1" @input="inputs++">
		<RouterView
			v-if="hasView"
			:key="viewKey"
			:form="form"
			:sidebarOpened="false"
			@update:form="onUpdateForm"
			@openSharing="openSharing" />
		<div aria-live="polite">
			<NcEmptyContent v-if="!hasView" :name="notice">
				<template #icon>
					<NcLoadingIcon v-if="loading" :size="64" />
					<NcIconSvgWrapper v-else :svg="FormsIcon" :size="64" />
				</template>
				<template v-if="failed" #action>
					<NcButton @click="retry">
						{{ t('forms', 'Try again') }}
					</NcButton>
				</template>
			</NcEmptyContent>
		</div>
	</div>
</template>

<script setup lang="ts">
import type { FormsForm } from './types/Entities.d.ts'

import axios, { isAxiosError } from '@nextcloud/axios'
import { subscribe, unsubscribe } from '@nextcloud/event-bus'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import {
	computed,
	nextTick,
	onBeforeUnmount,
	onMounted,
	provide,
	ref,
	useTemplateRef,
} from 'vue'
import { useRouter } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import FormsIcon from '../img/forms-dark.svg?raw'
import { useMoveCheck } from './composables/useMoveCheck.ts'
import { TEAM_PAGE_KEY } from './composables/useTeamPage.ts'
import { FormState } from './models/Constants.ts'
import { PERMISSION_TYPES } from './models/Permissions.ts'
import logger from './utils/Logger.ts'
import OcsResponse2Data from './utils/OcsResponse2Data.ts'

const props = defineProps<{
	id: number
}>()

const router = useRouter()
const form = ref<FormsForm | null>(null)
const loading = ref(false)
const failed = ref(false)
const hasView = ref(false)
const root = useTemplateRef('root')

let openedInForms = false
let loadedForm: FormsForm | null = null
const inputs = ref(0)
const viewKey = ref(0)

const notice = computed(() => {
	if (loading.value) {
		return t('forms', 'Loading …')
	}
	if (failed.value) {
		return t('forms', 'An error occurred while loading the form')
	}
	return form.value?.deletedAt
		? t('forms', 'Form in the trash')
		: t('forms', 'This form does not exist or you do not have access to it')
})

provide(TEAM_PAGE_KEY, {
	takeLoadedForm() {
		const taken = loadedForm
		loadedForm = null
		return taken
	},
})

/**
 * Whether the user can see the responses
 *
 * @param loaded The form.
 */
function canSeeResults(loaded: FormsForm): boolean {
	return loaded.permissions.includes(PERMISSION_TYPES.PERMISSION_RESULTS)
}

/**
 * Whether the responses are shown
 */
function isOnResults(): boolean {
	return router.currentRoute.value.path.includes('/results')
}

/**
 * The view to start with: the editor, or the responses of a form that cannot be edited
 *
 * @param loaded The form.
 * @return The name of the route, or undefined if the form is in the trash or the user can use neither.
 */
function getFirstView(loaded: FormsForm): 'edit' | 'results' | undefined {
	if (loaded.deletedAt) {
		return undefined
	}
	if (
		loaded.permissions.includes(PERMISSION_TYPES.PERMISSION_EDIT)
		&& loaded.state !== FormState.FormArchived
	) {
		return 'edit'
	}
	return canSeeResults(loaded) ? 'results' : undefined
}

/**
 * Fetch the form
 */
async function fetchForm(): Promise<FormsForm> {
	return OcsResponse2Data<FormsForm>(
		await axios.get(
			generateOcsUrl('apps/forms/api/v3/forms/{id}', { id: props.id }),
		),
	)
}

/**
 * Show a form in its first view, or keep the responses open
 *
 * @param loaded The form.
 */
async function show(loaded: FormsForm): Promise<void> {
	const view = getFirstView(loaded)
	if (view && !(isOnResults() && canSeeResults(loaded))) {
		await router.replace({ name: view, params: { hash: loaded.hash } })
	}
	form.value = loaded
	hasView.value = view !== undefined
}

/**
 * Handle a form that could not be fetched. One that is gone is not shown any longer.
 *
 * @param error The error of the request.
 * @return Whether the form is gone, or not accessible any longer.
 */
function onFetchError(error: unknown): boolean {
	logger.error(`Could not load form ${props.id}`, { error })
	const isGone =
		isAxiosError(error) && [403, 404].includes(error.response?.status ?? 0)
	if (isGone) {
		hasView.value = false
	}
	return isGone
}

/**
 * Load the form
 */
async function load(): Promise<void> {
	if (loading.value) {
		return
	}
	loading.value = true
	try {
		loadedForm = await fetchForm()
		await show(loadedForm)
		failed.value = false
	} catch (error) {
		failed.value = !onFetchError(error)
	} finally {
		loading.value = false
	}
}

/**
 * Update the form when the user returns from the Forms app, unless it is changed meanwhile. Open responses are loaded again if their number changed.
 */
async function refresh(): Promise<void> {
	const inputsBefore = inputs.value
	const formBefore = form.value
	try {
		const loaded = await fetchForm()
		if (inputs.value === inputsBefore && form.value === formBefore) {
			const hasOtherResponses =
				loaded.submissionCount !== formBefore?.submissionCount
			await show(loaded)
			if (hasView.value && isOnResults() && hasOtherResponses) {
				loadedForm = loaded
				viewKey.value++
			}
		}
	} catch (error) {
		onFetchError(error)
	}
}

/**
 * Load the form again and move the focus to it
 */
async function retry(): Promise<void> {
	await load()
	await nextTick()
	if (hasView.value) {
		root.value?.focus()
	}
}

/**
 * Show changes of the form, unless it is in the trash by now
 *
 * @param changed The form.
 */
function onUpdateForm(changed: FormsForm): void {
	form.value = changed
	if (changed.deletedAt) {
		hasView.value = false
	}
}

/**
 * Stop showing the form if it is not accessible any longer
 *
 * @param id The id of the form that is gone.
 */
function onFormGone(id: unknown): void {
	if (id === props.id) {
		form.value = null
		hasView.value = false
	}
}

/**
 * Refresh the form when the user returns after opening it in the Forms app
 */
function onVisibilityChange(): void {
	if (openedInForms && document.visibilityState === 'visible') {
		void refresh()
	}
}

/**
 * Open the form in the Forms app with its sidebar
 *
 * @param hash The hash of the form.
 */
function openSharing(hash: string): void {
	openedInForms = true
	window.open(
		generateUrl('/apps/forms/{hash}/edit', { hash }) + '#sharing',
		'_blank',
		'noopener',
	)
}

useMoveCheck(() => form.value, show)

onMounted(() => {
	document.addEventListener('visibilitychange', onVisibilityChange)
	subscribe('forms:gone', onFormGone)
	void load()
})
onBeforeUnmount(() => {
	document.removeEventListener('visibilitychange', onVisibilityChange)
	unsubscribe('forms:gone', onFormGone)
})
</script>

<style lang="scss" scoped>
.team-page-form {
	height: calc(100vh - var(--header-height) - 112px);
	min-height: 300px;
	overflow: auto;
	background-color: var(--color-main-background);
}
</style>
