<!--
  - SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="sidebar-tabs__content">
		<NcNoteCard
			v-if="locked"
			type="info"
			:heading="t('forms', 'Form is locked')"
			:text="
				isMovingFiles(form)
					? t(
							'forms',
							'The files of this form are being moved. This can take a few minutes. Until then, you can only remove access.',
						)
					: t('forms', 'Lock by {lockedBy}, expires: {lockedUntil}', {
							lockedBy: form.lockedBy ? form.lockedBy : form.ownerId,
							lockedUntil:
								lockedUntil === ''
									? t('forms', 'never')
									: lockedUntil,
						})
			" />

		<NcFormGroup
			class="sharing-section"
			:label="t('forms', 'Internal shares')"
			noGap>
			<SharingSearchDiv
				:currentShares="form.shares"
				:showLoading="isLoading"
				:locked="locked"
				:canShare="Boolean(form.canShare)"
				@addShare="addShare" />

			<!-- Single shares -->
			<TransitionGroup tag="ul">
				<SharingShareDiv
					v-for="share in sortedShares"
					:key="'share-' + share.id"
					:share="share"
					:locked="locked"
					:canRemoveAccess="canRemoveAccess"
					:grantable="form.permissions"
					:isOwningTeam="
						Boolean(form.teamId)
						&& share.shareType === SHARE_TYPES.SHARE_TYPE_CIRCLE
						&& share.shareWith === form.teamId
					"
					@removeShare="removeShare"
					@update:share="updateShare" />
			</TransitionGroup>

			<!-- Internal link -->
			<div class="share-div">
				<div class="share-div__avatar">
					<NcIconSvgWrapper :svg="IconOpenInNew" />
				</div>
				<div class="share-div__desc share-div__desc--twoline">
					<span>{{ t('forms', 'Internal link') }}</span>
					<span>{{ t('forms', 'Only for people with access') }}</span>
				</div>
				<NcActions :inline="1">
					<NcActionLink
						:href="getInternalShareLink(form.hash)"
						@click.prevent="
							copyLink($event, getInternalShareLink(form.hash))
						">
						<template #icon>
							<NcIconSvgWrapper :svg="IconCopyAll" />
						</template>
						{{ t('forms', 'Copy to clipboard') }}
					</NcActionLink>
					<NcActionButton closeAfterClick @click="openPrefillMode()">
						<template #icon>
							<NcIconSvgWrapper :svg="IconEdit" />
						</template>
						{{ t('forms', 'Get pre-filled link') }}
					</NcActionButton>
				</NcActions>
			</div>

			<!-- All users on Instance -->
			<div v-if="appConfig.allowPermitAll">
				<div class="share-div">
					<div class="share-div__avatar">
						<NcIconSvgWrapper :svg="IconAccountMultiple" />
					</div>
					<label for="share-switch__permit-all" class="share-div__desc">
						{{ t('forms', 'All logged in accounts') }}
					</label>
					<NcCheckboxRadioSwitch
						id="share-switch__permit-all"
						:modelValue="form.access.permitAllUsers"
						:disabled="locked || !form.isOwner"
						type="switch"
						@update:modelValue="onPermitAllUsersChange" />
				</div>
				<div
					v-if="appConfig.allowShowToAll && form.access.permitAllUsers"
					class="share-div share-div--indent">
					<div class="share-div__avatar">
						<NcIconSvgWrapper :svg="FormsIcon" :size="16" />
					</div>
					<label for="share-switch__show-to-all" class="share-div__desc">
						{{ t('forms', 'Show to all accounts on sidebar') }}
					</label>
					<NcCheckboxRadioSwitch
						id="share-switch__show-to-all"
						:modelValue="form.access.showToAllUsers"
						:disabled="locked || !form.isOwner"
						type="switch"
						@update:modelValue="onShowToAllUsersChange" />
				</div>
			</div>
		</NcFormGroup>

		<NcFormGroup
			v-if="hasPublicLink || (appConfig.allowPublicLink && form.canShare)"
			class="sharing-section"
			:label="t('forms', 'Public links')"
			noGap>
			<TransitionGroup v-if="appConfig.allowPublicLink" tag="ul">
				<li
					v-for="share in publicLinkShares"
					:key="'share-' + share.id"
					class="share-div share-div--link"
					:class="{ 'share-div--embeddable': isEmbeddingAllowed(share) }">
					<div class="share-div__avatar">
						<NcIconSvgWrapper
							v-if="isEmbeddingAllowed(share)"
							:svg="IconLinkBoxVariantOutline" />
						<NcIconSvgWrapper v-else :svg="IconLink" />
					</div>
					<div class="share-div__desc">
						<span>{{ getLinkName(share) }}</span>
						<span
							v-if="share.createdByFormerMember"
							class="share-div__creator">
							{{ getFormerCreatorText(share) }}
						</span>
						<SharingAccessMenu
							:label="getLinkAccessLabel(share)"
							:shareName="getLinkName(share)"
							:readonly="!canRemoveAccess || !share.canEdit">
							<NcActionCheckbox
								:modelValue="isSummaryShown(share)"
								:disabled="locked && !isSummaryShown(share)"
								@update:modelValue="setSummaryShown(share, $event)">
								<!-- TRANSLATORS: Anyone with this public link can see the summary of all responses -->
								{{ t('forms', 'Show summary') }}
							</NcActionCheckbox>
							<NcActionCheckbox
								:modelValue="areResponsesShown(share)"
								:disabled="
									!isSummaryShown(share)
									|| (locked && !areResponsesShown(share))
								"
								@update:modelValue="
									setResponsesShown(share, $event)
								">
								<!-- TRANSLATORS: Anyone with this public link can see every single response -->
								{{ t('forms', 'Show responses') }}
							</NcActionCheckbox>
						</SharingAccessMenu>
						<p
							v-if="countReadOnlyAnswers(share) > 0"
							class="share-div__read-only"
							:class="{
								'share-div__read-only--invalid':
									getClosingQuestions(share).length > 0,
							}">
							<NcIconSvgWrapper
								inline
								:svg="
									getClosingQuestions(share).length > 0
										? IconWarning
										: IconLock
								" />
							<span class="share-div__read-only-text">
								{{ getReadOnlyText(share) }}
							</span>
						</p>
					</div>
					<NcActions :inline="1">
						<NcActionLink
							:href="getPublicShareLink(share)"
							@click.prevent="
								copyLink($event, getPublicShareLink(share))
							">
							<template #icon>
								<NcIconSvgWrapper :svg="IconCopyAll" />
							</template>
							{{ t('forms', 'Copy to clipboard') }}
						</NcActionLink>
						<NcActionButton @click="openQrDialog(share)">
							<template #icon>
								<NcIconSvgWrapper :svg="IconQr" />
							</template>
							{{ t('forms', 'Show QR code') }}
						</NcActionButton>
						<NcActionButton
							closeAfterClick
							@click="openPrefillMode(share)">
							<template #icon>
								<NcIconSvgWrapper :svg="IconEdit" />
							</template>
							{{ t('forms', 'Get pre-filled link') }}
						</NcActionButton>
						<NcActionButton
							v-if="isEmbeddingAllowed(share)"
							@click="copyEmbeddingCode($event, share)">
							<template #icon>
								<NcIconSvgWrapper :svg="IconCodeBrackets" />
							</template>
							{{ t('forms', 'Copy embedding code') }}
						</NcActionButton>
						<NcActionButton
							v-else
							:disabled="locked || !share.canEdit"
							@click="makeEmbeddable(share)">
							<template #icon>
								<NcIconSvgWrapper :svg="IconLinkBoxVariantOutline" />
							</template>
							<!-- TRANSLATORS: This means the link can be embedded into external websites -->
							{{ t('forms', 'Convert to embeddable link') }}
						</NcActionButton>
						<NcActionButton
							v-if="isEmbeddingAllowed(share) && isSummaryShown(share)"
							@click="copyEmbeddingCode($event, share, '/summary')">
							<template #icon>
								<NcIconSvgWrapper :svg="IconCodeBrackets" />
							</template>
							{{ t('forms', 'Copy results embedding code') }}
						</NcActionButton>
						<NcActionButton
							class="action--error"
							:disabled="!canRemoveAccess || !share.canEdit"
							@click="removeShare(share)">
							<template #icon>
								<NcIconSvgWrapper :svg="IconDelete" />
							</template>
							{{ t('forms', 'Remove link') }}
						</NcActionButton>
					</NcActions>
					<NcInputField
						v-if="appConfig.allowCustomPublicShareTokens"
						class="share-div__token"
						:modelValue="getShareTokenInput(share)"
						:disabled="locked || !share.canEdit"
						autocomplete="off"
						:label="getTokenLabel(share)"
						:helperText="
							t(
								'forms',
								'Set the public share link token to something easy to remember or generate a new token.',
							)
						"
						showTrailingButton
						:trailingButtonLabel="
							isShareTokenLoading(share)
								? t('forms', 'Generating…')
								: t('forms', 'Generate new token')
						"
						@trailingButtonClick="generateNewToken(share)"
						@update:modelValue="setShareTokenInput(share, $event)">
						<template #trailing-button-icon>
							<NcLoadingIcon v-if="isShareTokenLoading(share)" />
							<NcIconSvgWrapper v-else :svg="IconRefresh" />
						</template>
					</NcInputField>
				</li>
			</TransitionGroup>
			<NcNoteCard
				v-else
				type="warning"
				:text="
					t(
						'forms',
						'Sharing by link is disabled by the administrator. The links of this form do not open until it is enabled again.',
					)
				" />
			<div v-if="appConfig.allowPublicLink && form.canShare" class="share-div">
				<div class="share-div__avatar">
					<NcIconSvgWrapper :svg="IconLink" />
				</div>
				<span class="share-div__desc">
					{{ t('forms', 'Create public link') }}
				</span>
				<NcButton
					:aria-label="t('forms', 'Create public link')"
					:disabled="locked"
					variant="tertiary"
					@click="addPublicLink">
					<template #icon>
						<NcLoadingIcon v-if="isCreatingLink" />
						<NcIconSvgWrapper v-else :svg="IconPlus" />
					</template>
				</NcButton>
			</div>
		</NcFormGroup>

		<QRDialog
			:title="
				t(
					'forms',
					'Share {formTitle}',
					{ formTitle: form.title },
					{ escape: false, sanitize: false },
				)
			"
			:text="qrDialogText"
			@closed="qrDialogText = ''" />
	</div>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm, FormsQuestion, FormsShare } from '../../types/Entities.d.ts'

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { emit as emitEvent } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { n, t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import debounce from 'debounce'
import { computed, defineComponent, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcFormGroup from '@nextcloud/vue/components/NcFormGroup'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcInputField from '@nextcloud/vue/components/NcInputField'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import QRDialog from '../QRDialog.vue'
import SharingAccessMenu from './SharingAccessMenu.vue'
import SharingSearchDiv from './SharingSearchDiv.vue'
import SharingShareDiv from './SharingShareDiv.vue'
import FormsIcon from '../../../img/forms-dark.svg?raw'
import IconPlus from '../../../img/symbols/add.svg?raw'
import IconCheck from '../../../img/symbols/check.svg?raw'
import IconCodeBrackets from '../../../img/symbols/code.svg?raw'
import IconCopyAll from '../../../img/symbols/copy_all.svg?raw'
import IconDelete from '../../../img/symbols/delete.svg?raw'
import IconEdit from '../../../img/symbols/edit.svg?raw'
import IconWarning from '../../../img/symbols/error.svg?raw'
import IconAccountMultiple from '../../../img/symbols/group.svg?raw'
import IconLinkBoxVariantOutline from '../../../img/symbols/iframe.svg?raw'
import IconLink from '../../../img/symbols/link.svg?raw'
import IconLock from '../../../img/symbols/lock.svg?raw'
import IconOpenInNew from '../../../img/symbols/open_in_new.svg?raw'
import IconQr from '../../../img/symbols/qr_code.svg?raw'
import IconRefresh from '../../../img/symbols/refresh.svg?raw'
import { useShareLink } from '../../composables/useShareLink.ts'
import { useShareTypes } from '../../composables/useShareTypes.ts'
import { INPUT_DEBOUNCE_MS } from '../../models/Constants.ts'
import { PERMISSION_TYPES } from '../../models/Permissions.ts'
import { getFormerCreatorText } from '../../utils/getFormerCreatorText.ts'
import { isMovingFiles } from '../../utils/isMovingFiles.ts'
import logger from '../../utils/Logger.ts'
import OcsResponse2Data from '../../utils/OcsResponse2Data.ts'

const formsAppName = 'forms'

interface ShareLike {
	id: number
	shareType: number
	shareWith: string
	displayName: string
	permissions: string[]
	canEdit?: boolean
	createdByFormerMember?: boolean
	creatorDisplayName?: string | null
	readOnlyAnswers?: FormsShare['readOnlyAnswers']
	invalidReadOnlyAnswers?: number[]
}

interface SharingSidebarAppConfig {
	allowPublicLink: boolean
	allowCustomPublicShareTokens: boolean
	allowPermitAll: boolean
	allowShowToAll: boolean
	[key: string]: unknown
}

export default defineComponent({
	components: {
		NcIconSvgWrapper,
		NcActions,
		NcActionButton,
		NcActionCheckbox,
		NcActionLink,
		NcButton,
		NcCheckboxRadioSwitch,
		NcFormGroup,
		NcInputField,
		NcLoadingIcon,
		NcNoteCard,
		QRDialog,
		SharingAccessMenu,
		SharingSearchDiv,
		SharingShareDiv,
	},

	props: {
		form: {
			type: Object as PropType<FormsForm>,
			required: true,
		},

		locked: {
			type: Boolean,
			required: true,
		},

		lockedUntil: {
			type: String,
			default: '',
		},
	},

	emits: ['addShare', 'updateShare', 'removeShare', 'update:formProp'],

	setup(props, { emit }) {
		const router = useRouter()
		const { SHARE_TYPES } = useShareTypes()
		const {
			copyEmbeddingCode,
			copyLink,
			getInternalShareLink,
			getPublicShareLink,
			isEmbeddingAllowed,
		} = useShareLink({
			PERMISSION_TYPES,
			SHARE_TYPES,
		})
		const isLoading = ref(false)
		const isCreatingLink = ref(false)
		const appConfig = loadState(
			formsAppName,
			'appConfig',
		) as SharingSidebarAppConfig
		const shareTokens = ref<Record<number, string>>({})
		const savingShareTokens = ref<Record<number, boolean>>({})
		const loadingShareTokenId = ref<number | null>(null)
		const qrDialogText = ref('')

		/**
		 * Sort by shareType and DisplayName
		 *
		 * @param a first share for comparison
		 * @param b second share for comparison
		 */
		const sortByTypeAndDisplayname = (a: ShareLike, b: ShareLike): number => {
			const aDisplayName = (a.displayName ?? '').toLowerCase()
			const bDisplayName = (b.displayName ?? '').toLowerCase()
			if (a.shareType < b.shareType) {
				return -1
			}
			if (a.shareType > b.shareType) {
				return 1
			}
			if (aDisplayName < bDisplayName) {
				return -1
			}
			if (aDisplayName > bDisplayName) {
				return 1
			}
			return 0
		}

		const canRemoveAccess = computed(
			() => !props.locked || isMovingFiles(props.form),
		)

		const sortedShares = computed<ShareLike[]>(() =>
			(props.form.shares as ShareLike[])
				.filter((share) => share.shareType !== SHARE_TYPES.SHARE_TYPE_LINK)
				.sort(sortByTypeAndDisplayname),
		)
		const publicLinkShares = computed<ShareLike[]>(() => {
			const shares = (props.form.shares as ShareLike[]).filter(
				(share) => share.shareType === SHARE_TYPES.SHARE_TYPE_LINK,
			)
			shares.sort(
				(a: ShareLike, b: ShareLike) =>
					Number(isEmbeddingAllowed(a)) - Number(isEmbeddingAllowed(b))
					|| a.id - b.id,
			)
			return shares
		})
		const hasPublicLink = computed(() => publicLinkShares.value.length !== 0)

		watch(
			publicLinkShares,
			(shares: ShareLike[]) => {
				const nextShareTokens: Record<number, string> = {}
				for (const share of shares) {
					nextShareTokens[share.id] =
						shareTokens.value[share.id] ?? share.shareWith
				}
				shareTokens.value = nextShareTokens
			},
			{ immediate: true },
		)

		/**
		 * Add share
		 *
		 * @param newShare the share object
		 * @param newShare.shareType type of the share
		 * @param newShare.shareWith with whom it should be shared
		 */
		const addShare = async (newShare: {
			shareType: number
			shareWith: string
		}): Promise<void> => {
			isLoading.value = true

			try {
				const response = await axios.post(
					generateOcsUrl('apps/forms/api/v3/forms/{id}/shares', {
						id: props.form.id,
					}),
					{
						shareType: newShare.shareType,
						shareWith: newShare.shareWith,
					},
				)
				const share = OcsResponse2Data(response)

				// Add new share
				emit('addShare', share)
			} catch (error) {
				logger.error('Error while adding new share', {
					error,
					share: newShare,
				})
				showError(t('forms', 'There was an error while adding the share'))
			} finally {
				isLoading.value = false
			}
		}

		const addPublicLink = async (): Promise<void> => {
			if (isCreatingLink.value) {
				return
			}
			isCreatingLink.value = true

			try {
				const response = await axios.post(
					generateOcsUrl('apps/forms/api/v3/forms/{id}/shares', {
						id: props.form.id,
					}),
					{
						shareType: SHARE_TYPES.SHARE_TYPE_LINK,
					},
				)
				const share = OcsResponse2Data(response)

				// Add new share
				emit('addShare', share)
			} catch (error) {
				logger.error('Error adding public link', { error })
				showError(t('forms', 'There was an error while adding the link'))
			} finally {
				isCreatingLink.value = false
			}
		}

		const wantedPermissions = new Map<number, string[]>()
		const permissionRequests = new Map<number, Promise<void>>()

		/**
		 * Let the browser ask before the page is left
		 *
		 * @param event The beforeunload event
		 */
		function warnBeforeUnload(event: BeforeUnloadEvent): void {
			event.preventDefault()
		}

		/**
		 * Save the wanted permissions of a share until they no longer change.
		 * If the last request fails, the last saved permissions are shown again.
		 *
		 * @param id The id of the share
		 */
		async function savePermissions(id: number): Promise<void> {
			const formId = props.form.id
			let saved = (props.form.shares as ShareLike[]).find(
				(share) => share.id === id,
			)?.permissions
			let sent: string[] | undefined
			let failed = false
			isLoading.value = true
			window.addEventListener('beforeunload', warnBeforeUnload)

			while (sent !== wantedPermissions.get(id)) {
				sent = wantedPermissions.get(id)
				try {
					await axios.patch(
						generateOcsUrl(
							'apps/forms/api/v3/forms/{id}/shares/{shareId}',
							{ id: formId, shareId: id },
						),
						{ keyValuePairs: { permissions: sent } },
					)
					saved = sent
					failed = false
					emitEvent('forms:last-updated:set', formId)
				} catch (error) {
					failed = true
					logger.error('Error while updating share', {
						error,
						shareId: id,
						permissions: sent,
					})
				}
			}

			wantedPermissions.delete(id)
			permissionRequests.delete(id)
			if (permissionRequests.size === 0) {
				isLoading.value = false
				window.removeEventListener('beforeunload', warnBeforeUnload)
			}
			if (failed) {
				emit('updateShare', { id, permissions: saved })
				showError(t('forms', 'There was an error while updating the share'))
			}
		}

		/**
		 * Update the permissions for a share through the API.
		 * The change is shown at once and undone if saving it fails.
		 * While a request for the share is running, only its newest permissions wait to be saved.
		 *
		 * @param updatedShare The share payload with the new permission set.
		 */
		function updateShare(updatedShare: ShareLike): void {
			const { id, permissions } = updatedShare
			wantedPermissions.set(id, permissions)
			if (!permissionRequests.has(id)) {
				permissionRequests.set(id, savePermissions(id))
			}
			emit('updateShare', { id, permissions })
		}

		/**
		 * Update the permissions for a share through the API.
		 *
		 * @param share The share being updated.
		 */
		function makeEmbeddable(share: ShareLike): void {
			updateShare({
				...share,
				permissions: [
					...share.permissions,
					PERMISSION_TYPES.PERMISSION_EMBED,
				],
			})
		}

		/**
		 * The number of read-only answers of a public link share to questions that still exist
		 *
		 * @param share The public link share
		 */
		function countReadOnlyAnswers(share: ShareLike): number {
			return props.form.questions.filter(
				(question) => question.id in (share.readOnlyAnswers ?? {}),
			).length
		}

		/**
		 * The questions whose read-only answers are not valid anymore and close a public link share
		 *
		 * @param share The public link share
		 */
		function getClosingQuestions(share: ShareLike): FormsQuestion[] {
			return props.form.questions.filter((question) =>
				share.invalidReadOnlyAnswers?.includes(question.id),
			)
		}

		/**
		 * What the read-only answers of a public link share mean for it: their number, or the questions whose answers are not valid anymore
		 *
		 * @param share The public link share
		 */
		function getReadOnlyText(share: ShareLike): string {
			const questions = getClosingQuestions(share).map(
				(question) => question.text || t('forms', 'Untitled question'),
			)
			if (questions.length > 0) {
				return share.canEdit
					? t(
							'forms',
							'Link closed. Update read-only answers: {questions}',
							{ questions: questions.join(', ') },
							{ escape: false, sanitize: false },
						)
					: t(
							'forms',
							'Link closed. Someone who can edit the link has to update read-only answers: {questions}',
							{ questions: questions.join(', ') },
							{ escape: false, sanitize: false },
						)
			}
			const count = countReadOnlyAnswers(share)
			return n('forms', '%n read-only answer', '%n read-only answers', count)
		}

		/**
		 * Whether a public link share shows the summary of the responses
		 *
		 * @param share The public link share
		 */
		function isSummaryShown(share: ShareLike): boolean {
			return share.permissions.includes(
				PERMISSION_TYPES.PERMISSION_RESULTS_SUMMARY,
			)
		}

		/**
		 * Show or hide the summary of the responses on a public link share
		 *
		 * @param share The public link share
		 * @param shown Whether the share shows the summary
		 */
		function setSummaryShown(share: ShareLike, shown: boolean): void {
			const permissions = share.permissions.filter(
				(permission) =>
					permission !== PERMISSION_TYPES.PERMISSION_RESULTS_SUMMARY
					&& permission !== PERMISSION_TYPES.PERMISSION_RESULTS_RESPONSES,
			)
			updateShare({
				...share,
				permissions: shown
					? [...permissions, PERMISSION_TYPES.PERMISSION_RESULTS_SUMMARY]
					: permissions,
			})
		}

		/**
		 * Whether a public link share shows the individual responses
		 *
		 * @param share The public link share
		 */
		function areResponsesShown(share: ShareLike): boolean {
			return share.permissions.includes(
				PERMISSION_TYPES.PERMISSION_RESULTS_RESPONSES,
			)
		}

		/**
		 * Show or hide the individual responses on a public link share that shows the summary
		 *
		 * @param share The public link share
		 * @param shown Whether the share shows the responses
		 */
		function setResponsesShown(share: ShareLike, shown: boolean): void {
			const permissions = share.permissions.filter(
				(permission) =>
					permission !== PERMISSION_TYPES.PERMISSION_RESULTS_RESPONSES,
			)
			updateShare({
				...share,
				permissions: shown
					? [...permissions, PERMISSION_TYPES.PERMISSION_RESULTS_RESPONSES]
					: permissions,
			})
		}

		/**
		 * Name of a public link share, numbered when the form has several of its kind
		 *
		 * @param share The public link share
		 */
		function getLinkName(share: ShareLike): string {
			const embeddable = isEmbeddingAllowed(share)
			const sameKind = publicLinkShares.value.filter(
				(link) => isEmbeddingAllowed(link) === embeddable,
			)
			if (sameKind.length === 1) {
				return embeddable
					? t('forms', 'Embeddable link')
					: t('forms', 'Share link')
			}
			const number = sameKind.findIndex((link) => link.id === share.id) + 1
			return embeddable
				? t('forms', 'Embeddable link ({number})', { number })
				: t('forms', 'Share link ({number})', { number })
		}

		/**
		 * Label of the token field of a public link share
		 *
		 * @param share The public link share
		 */
		function getTokenLabel(share: ShareLike): string {
			// TRANSLATORS: {linkName} is the name of a link, e.g. "Share link (1)"
			return t(
				'forms',
				'Token for {linkName}',
				{ linkName: getLinkName(share) },
				{ escape: false, sanitize: false },
			)
		}

		/**
		 * What anyone with a public link share can do
		 *
		 * @param share The public link share
		 */
		function getLinkAccessLabel(share: ShareLike): string {
			if (areResponsesShown(share)) {
				return t('forms', 'Can respond and view all responses')
			}
			return isSummaryShown(share)
				? t('forms', 'Can respond and view the summary')
				: t('forms', 'Can respond')
		}

		/**
		 * Remove share, after its permission changes are saved
		 *
		 * @param share the share to delete
		 */
		const removeShare = async (share: ShareLike): Promise<void> => {
			const formId = props.form.id
			await permissionRequests.get(share.id)
			isLoading.value = true

			try {
				await axios.delete(
					generateOcsUrl('apps/forms/api/v3/forms/{id}/shares/{shareId}', {
						id: formId,
						shareId: share.id,
					}),
				)
				emit('removeShare', share)
			} catch (error) {
				logger.error('Error while removing share', { error, share })
				showError(t('forms', 'There was an error while removing the share'))
			} finally {
				isLoading.value = false
			}
		}

		/**
		 * Update the permit-all-users access flag.
		 *
		 * @param newVal The next checkbox value.
		 */
		const onPermitAllUsersChange = (newVal: boolean): void => {
			const newAccess = { ...props.form.access }
			newAccess.permitAllUsers = newVal
			emit('update:formProp', 'access', newAccess)
		}

		/**
		 * Update the show-to-all-users access flag.
		 *
		 * @param newVal The next checkbox value.
		 */
		const onShowToAllUsersChange = (newVal: boolean): void => {
			const newAccess = { ...props.form.access }
			newAccess.showToAllUsers = newVal
			emit('update:formProp', 'access', newAccess)
		}

		const getShareTokenInput = (share: ShareLike): string =>
			shareTokens.value[share.id] ?? share.shareWith

		const isShareTokenSaving = (share: ShareLike): boolean =>
			!!savingShareTokens.value[share.id]

		const isShareTokenLoading = (share: ShareLike): boolean =>
			loadingShareTokenId.value === share.id

		const updateShareToken = debounce(async (share: ShareLike) => {
			const token = shareTokens.value[share.id] ?? share.shareWith
			loadingShareTokenId.value = share.id
			savingShareTokens.value = {
				...savingShareTokens.value,
				[share.id]: true,
			}

			try {
				await axios.patch(
					generateOcsUrl('apps/forms/api/v3/forms/{id}/shares/{shareId}', {
						id: props.form.id,
						shareId: share.id,
					}),
					{
						keyValuePairs: {
							token,
						},
					},
				)

				emit('updateShare', { id: share.id, shareWith: token })
				emitEvent('forms:last-updated:set', props.form.id)
			} catch (error) {
				logger.error('Error while updating share token', {
					error,
					share,
					token,
				})
				showError(
					t('forms', 'There was an error while updating the link token'),
				)
			} finally {
				savingShareTokens.value = {
					...savingShareTokens.value,
					[share.id]: false,
				}
				loadingShareTokenId.value = null
			}
		}, INPUT_DEBOUNCE_MS)

		const setShareTokenInput = (
			share: ShareLike,
			token: string | number,
		): void => {
			shareTokens.value = {
				...shareTokens.value,
				[share.id]: String(token),
			}
			void updateShareToken(share)
		}

		const generateNewToken = async (share: ShareLike): Promise<void> => {
			loadingShareTokenId.value = share.id

			try {
				const { data } = await axios.get(
					generateOcsUrl('apps/forms/api/v3/token'),
				)
				setShareTokenInput(share, data.ocs.data.token)
			} catch (error) {
				logger.error('Error while generating share token', {
					error,
					share,
				})
				showError(
					t('forms', 'There was an error while generating the link token'),
				)
			} finally {
				loadingShareTokenId.value = null
			}
		}

		/**
		 * Open the form to build a link with pre-filled answers
		 *
		 * @param share the public link share the link uses, without one the internal link
		 */
		const openPrefillMode = (share?: ShareLike): void => {
			void router.push({
				name: 'prefill',
				params: { hash: props.form.hash },
				query: share ? { share: share.id } : {},
			})
		}

		const openQrDialog = (share: ShareLike): void => {
			qrDialogText.value = getPublicShareLink(share)
		}

		return {
			appConfig,
			canRemoveAccess,
			getFormerCreatorText,
			isMovingFiles,
			copyEmbeddingCode,
			copyLink,
			getInternalShareLink,
			getPublicShareLink,
			isCreatingLink,
			isLoading,
			loadingShareTokenId,
			publicLinkShares,
			hasPublicLink,
			sortedShares,
			shareTokens,
			savingShareTokens,
			qrDialogText,
			SHARE_TYPES,
			FormsIcon,
			IconCheck,
			IconCopyAll,
			IconPlus,
			IconCodeBrackets,
			IconDelete,
			IconEdit,
			IconLink,
			IconLinkBoxVariantOutline,
			IconAccountMultiple,
			IconLock,
			IconOpenInNew,
			IconQr,
			IconRefresh,
			IconWarning,
			isEmbeddingAllowed,
			getLinkName,
			getLinkAccessLabel,
			getTokenLabel,
			t,
			addShare,
			addPublicLink,
			makeEmbeddable,
			isSummaryShown,
			setSummaryShown,
			areResponsesShown,
			setResponsesShown,
			updateShare,
			removeShare,
			sortByTypeAndDisplayname,
			onPermitAllUsersChange,
			onShowToAllUsersChange,
			getShareTokenInput,
			isShareTokenSaving,
			isShareTokenLoading,
			setShareTokenInput,
			generateNewToken,
			countReadOnlyAnswers,
			getClosingQuestions,
			getReadOnlyText,
			openPrefillMode,
			openQrDialog,
		}
	},
})
</script>

<style lang="scss" scoped>
.sidebar-tabs__content {
	display: flex;
	flex-direction: column;
	gap: calc(6 * var(--default-grid-baseline));
}

.sharing-section {
	--form-element-label-offset: 0;
	min-width: 0;
}

.share-div {
	display: flex;
	min-height: calc(
		var(--default-clickable-area) + 4 * var(--default-grid-baseline)
	);
	align-items: center;

	&--link {
		flex-wrap: wrap;

		.share-div__avatar {
			background-color: var(--color-primary-element);
			color: var(--color-primary-element-text);
		}
	}

	&--embeddable {
		.share-div__avatar {
			background-color: var(--color-primary-element-light);
			color: var(--color-primary-element-light-text);
		}
	}

	&--indent {
		margin-block-start: calc(-2 * var(--default-grid-baseline));
		margin-inline-start: 40px;
	}

	&__avatar {
		height: 32px;
		width: 32px;
		display: flex;
		align-items: center;
		flex-shrink: 0;
		border-radius: 50%;
		background-color: var(--color-background-dark);

		.material-design-icon {
			margin: auto;
		}
	}

	&__read-only {
		display: flex;
		align-items: center;
		gap: var(--default-grid-baseline);
		color: var(--color-text-maxcontrast);

		&--invalid {
			align-items: start;
			color: var(--color-text-error);
		}
	}

	&__read-only-text {
		overflow-wrap: anywhere;
	}

	&__desc {
		display: flex;
		flex: 1 1 0;
		flex-direction: column;
		align-items: flex-start;
		min-width: 0;
		padding-inline: calc(2 * var(--default-grid-baseline));

		&--twoline > :last-child {
			color: var(--color-text-maxcontrast);
		}
	}

	&__creator {
		color: var(--color-text-maxcontrast);
	}

	&__token {
		flex-basis: 100%;
		padding-inline-start: calc(32px + 2 * var(--default-grid-baseline));
	}
}
</style>
