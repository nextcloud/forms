<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div ref="root" class="form-picker">
		<h2 class="form-picker__heading" dir="auto">
			{{ chosen ? chosenTitle : t('forms', 'Choose a form') }}
		</h2>

		<template v-if="chosen">
			<fieldset class="form-picker__links">
				<legend>
					{{ t('forms', 'Link to insert') }}
				</legend>
				<NcCheckboxRadioSwitch
					v-for="link in links"
					:key="link.href"
					v-model="selectedLink"
					type="radio"
					name="form-picker-link"
					:value="link.href"
					:description="link.description">
					{{ link.label }}
				</NcCheckboxRadioSwitch>
			</fieldset>
			<div class="form-picker__actions">
				<NcButton variant="tertiary" @click="onBack">
					{{ t('forms', 'Back') }}
				</NcButton>
				<NcButton variant="primary" @click="insert(selectedLink)">
					{{ t('forms', 'Insert') }}
				</NcButton>
			</div>
		</template>

		<template v-else>
			<NcTextField
				v-model="search"
				type="search"
				:label="t('forms', 'Search forms')" />
			<NcNoteCard v-if="error" type="error" showAlert>
				{{ error }}
			</NcNoteCard>
			<NcLoadingIcon
				v-if="!forms && !error"
				class="form-picker__loading"
				:name="t('forms', 'Loading …')"
				:size="44" />
			<ul v-else-if="shownForms.length" class="form-picker__forms">
				<li v-for="form in shownForms" :key="form.id">
					<NcButton
						alignment="start"
						variant="tertiary"
						wide
						:data-form-id="form.id"
						:aria-busy="choosing === form.id"
						@click="onChoose(form)">
						<template v-if="choosing === form.id" #icon>
							<NcLoadingIcon :size="20" />
						</template>
						<span dir="auto">{{ getTitleWithStatus(form) }}</span>
					</NcButton>
				</li>
			</ul>
			<p
				class="form-picker__status"
				:class="{ 'hidden-visually': shownForms.length }"
				role="status">
				{{ status }}
			</p>
		</template>
	</div>
</template>

<script lang="ts">
import type { FormsForm, FormsShare } from '../types/Entities.d.ts'

import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { n, t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, defineComponent, nextTick, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { useShareLink } from '../composables/useShareLink.ts'
import { useShareTypes } from '../composables/useShareTypes.ts'
import { FormState } from '../models/Constants.ts'
import { PERMISSION_TYPES } from '../models/Permissions.ts'
import { foldText } from '../utils/FoldText.ts'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'

interface FormLink {
	label: string
	description: string
	href: string
}

export default defineComponent({
	name: 'FormPicker',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcNoteCard,
		NcTextField,
	},

	setup() {
		const { SHARE_TYPES } = useShareTypes()
		const { getInternalShareLink, getPublicShareLink, isEmbeddingAllowed } =
			useShareLink({ SHARE_TYPES, PERMISSION_TYPES })
		const allowPublicLink = loadState('forms', 'pickerAllowPublicLink', false)
		const allowPermitAll = loadState('forms', 'pickerAllowPermitAll', false)

		const root = ref<HTMLElement | null>(null)
		const forms = ref<FormsForm[] | null>(null)
		const search = ref('')
		const error = ref('')
		const choosing = ref<number | null>(null)
		const chosen = ref<FormsForm | null>(null)
		const links = ref<FormLink[]>([])
		const selectedLink = ref('')

		const chosenTitle = computed(() =>
			chosen.value ? getTitleWithStatus(chosen.value) : '',
		)

		/** Favorites first, then the most recently changed forms */
		const shownForms = computed(() => {
			const term = foldText(search.value.trim())
			return (forms.value ?? [])
				.filter((form) => foldText(getTitle(form)).includes(term))
				.sort(
					(a, b) =>
						Number(b.favorite ?? false) - Number(a.favorite ?? false)
						|| b.lastUpdated - a.lastUpdated,
				)
		})

		const status = computed(() => {
			if (choosing.value !== null) {
				return t('forms', 'Loading …')
			}
			if (!forms.value) {
				return ''
			}
			if (!shownForms.value.length) {
				return t('forms', 'No forms found')
			}
			return n(
				'forms',
				'%n form found',
				'%n forms found',
				shownForms.value.length,
			)
		})

		onMounted(async () => {
			focus('input')
			try {
				const responses = await Promise.all(
					['owned', 'shared'].map((type) =>
						axios.get(generateOcsUrl('apps/forms/api/v3/forms'), {
							params: { type },
						}),
					),
				)
				forms.value = responses.flatMap((response) =>
					OcsResponse2Data<FormsForm[]>(response),
				)
			} catch (exception) {
				error.value = t('forms', 'Could not load your forms')
				logger.error('Could not load the forms to pick from', {
					error: exception,
				})
			}
		})

		/**
		 * @param form the form
		 * @return its title, or the placeholder of a form without one
		 */
		function getTitle(form: FormsForm): string {
			return form.title || t('forms', 'New form')
		}

		/**
		 * @param form the form
		 * @return its title, with a suffix if it does not take responses now
		 */
		function getTitleWithStatus(form: FormsForm): string {
			const title = getTitle(form)
			const now = Date.now() / 1000
			const options = { escape: false, sanitize: false }
			if (form.state === FormState.FormArchived) {
				return t('forms', '{title} (archived)', { title }, options)
			}
			if (
				form.state === FormState.FormClosed
				|| (form.expires > 0 && form.expires < now)
			) {
				return t('forms', '{title} (closed)', { title }, options)
			}
			if (form.opens > now) {
				return t('forms', '{title} (not open yet)', { title }, options)
			}
			return title
		}

		/**
		 * @param form a form the user can edit, with its shares
		 * @return whether the internal link only opens for the user
		 */
		function isOnlyForUser(form: FormsForm): boolean {
			return (
				!(allowPermitAll && form.access.permitAllUsers)
				&& form.shares.every(
					(share) => share.shareType === SHARE_TYPES.SHARE_TYPE_LINK,
				)
			)
		}

		/**
		 * @param share a public link of a form
		 * @return who can open it and which results it shows
		 */
		function getShareDescription(share: FormsShare): string {
			if (
				share.permissions?.includes(
					PERMISSION_TYPES.PERMISSION_RESULTS_RESPONSES,
				)
			) {
				return t(
					'forms',
					'Works for everyone, also without an account, and shows all responses',
				)
			}
			if (
				share.permissions?.includes(
					PERMISSION_TYPES.PERMISSION_RESULTS_SUMMARY,
				)
			) {
				return t(
					'forms',
					'Works for everyone, also without an account, and shows the summary of the results',
				)
			}
			return t('forms', 'Works for everyone, also without an account')
		}

		/**
		 * @param form the form with the permissions of the user and, if they can edit it, its shares
		 * @return the links the user can insert: the internal one first, the others only if they can edit the form
		 */
		function getLinks(form: FormsForm): FormLink[] {
			const internalLink = getInternalShareLink(form.hash)
			const canEdit = form.permissions.includes(
				PERMISSION_TYPES.PERMISSION_EDIT,
			)
			const onlyForUser =
				canEdit && isOnlyForUser(form)
					? t(
							'forms',
							'Only you can open it, as the form is not shared with other people yet',
						)
					: ''
			const formLinks = [
				{
					label: t('forms', 'Internal link'),
					description:
						onlyForUser
						|| t(
							'forms',
							'Only works for logged in accounts with access rights',
						),

					href: internalLink,
				},
			]
			const shares = allowPublicLink
				? form.shares
						.filter(
							(share) =>
								share.shareType === SHARE_TYPES.SHARE_TYPE_LINK
								&& !isEmbeddingAllowed(share),
						)
						.sort((a, b) => (a.id ?? 0) - (b.id ?? 0))
				: []
			shares.forEach((share, index) =>
				formLinks.push({
					label:
						shares.length === 1
							? t('forms', 'Share link')
							: t('forms', 'Share link ({number})', {
									number: index + 1,
								}),
					description: getShareDescription(share),
					href: getPublicShareLink(share),
				}),
			)
			if (
				canEdit
				&& form.permissions.includes(PERMISSION_TYPES.PERMISSION_RESULTS)
			) {
				formLinks.push({
					label: t('forms', 'Link to the results'),
					description:
						onlyForUser
						|| t(
							'forms',
							'Only works for logged in accounts that can see the results',
						),
					href: `${internalLink}/results`,
				})
			}
			return formLinks
		}

		/**
		 * Show the links of a form
		 *
		 * @param form the form of the list
		 */
		async function onChoose(form: FormsForm): Promise<void> {
			if (choosing.value !== null) {
				return
			}
			choosing.value = form.id
			error.value = ''
			try {
				const response = await axios.get(
					generateOcsUrl('apps/forms/api/v3/forms/{id}', { id: form.id }),
				)
				links.value = getLinks(OcsResponse2Data<FormsForm>(response))
			} catch (exception) {
				error.value = t('forms', 'Could not load the form')
				logger.error('Could not load the form to insert', {
					error: exception,
				})
				return
			} finally {
				choosing.value = null
			}
			selectedLink.value = links.value[0]!.href
			chosen.value = form
			await focus('input:checked')
		}

		/**
		 * Return to the list, to the form chosen before
		 */
		async function onBack(): Promise<void> {
			const id = chosen.value?.id
			chosen.value = null
			await focus(`[data-form-id="${id}"]`)
		}

		/**
		 * @param selector the element to focus once it is rendered
		 */
		async function focus(selector: string): Promise<void> {
			await nextTick()
			root.value?.querySelector<HTMLElement>(selector)?.focus()
		}

		/**
		 * Hand the link over to the Smart Picker, which listens on the root element
		 *
		 * @param link the link to insert
		 */
		function insert(link: string): void {
			root.value?.dispatchEvent(new CustomEvent('submit', { detail: link }))
		}

		return {
			chosen,
			choosing,
			chosenTitle,
			error,
			getTitleWithStatus,
			insert,
			links,
			forms,
			onBack,
			onChoose,
			root,
			search,
			selectedLink,
			shownForms,
			status,
			t,
		}
	},
})
</script>

<style lang="scss" scoped>
.form-picker {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
	box-sizing: border-box;
	width: 100%;
	min-height: 350px;
	padding: calc(var(--default-grid-baseline) * 4);

	&__heading {
		margin: 0;
		padding-inline: var(--default-clickable-area);
		text-align: center;
		overflow-wrap: anywhere;
	}

	&__loading {
		margin-block: auto;
	}

	&__forms {
		max-height: 50vh;
		margin: calc(var(--default-grid-baseline) * -1);
		padding: var(--default-grid-baseline);
		overflow-y: auto;

		:deep(.button-vue__text) {
			text-align: start;
			white-space: normal;
			overflow-wrap: anywhere;
		}
	}

	&__status {
		color: var(--color-text-maxcontrast);
		text-align: center;
	}

	&__links legend {
		margin-block-end: calc(var(--default-grid-baseline) * 2);
		font-weight: var(--font-weight-heading, bold);
	}

	&__actions {
		display: flex;
		justify-content: space-between;
		margin-block-start: auto;
	}
}
</style>
