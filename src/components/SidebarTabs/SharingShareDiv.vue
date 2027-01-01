<!--
  - SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<li class="share-div">
		<NcAvatar
			:user="share.shareWith"
			disableMenu
			:displayName="displayName"
			:isNoUser="isNoUser" />
		<div class="share-div__desc">
			<span class="share-div__name">
				{{ displayName }} {{ displayNameAppendix }}
			</span>
			<span v-if="formerCreator" class="share-div__creator">
				{{ formerCreator }}
			</span>
			<SharingAccessMenu
				:label="accessLabel"
				:shareName="displayName"
				:readonly="!canRemoveAccess || !share.canEdit">
				<NcActionCheckbox
					:modelValue="canEditForm"
					:disabled="!canGrant(PERMISSION_TYPES.PERMISSION_EDIT)"
					@update:modelValue="updatePermissionEdit">
					{{ t('forms', 'Edit form') }}
				</NcActionCheckbox>
				<NcActionCheckbox
					:modelValue="canAccessResults"
					:disabled="!canGrant(PERMISSION_TYPES.PERMISSION_RESULTS)"
					@update:modelValue="updatePermissionResults">
					{{ t('forms', 'View responses') }}
				</NcActionCheckbox>
				<NcActionCheckbox
					:modelValue="canDeleteResults"
					:disabled="
						!canAccessResults
						|| !canGrant(PERMISSION_TYPES.PERMISSION_RESULTS_DELETE)
					"
					@update:modelValue="updatePermissionDeleteResults">
					{{ t('forms', 'Delete responses') }}
				</NcActionCheckbox>
			</SharingAccessMenu>
		</div>
		<NcActions v-if="share.canEdit" forceMenu :disabled="!canRemoveAccess">
			<NcActionButton class="action--error" @click="removeShare">
				<template #icon>
					<NcIconSvgWrapper :svg="IconClose" />
				</template>
				{{ t('forms', 'Delete') }}
			</NcActionButton>
		</NcActions>
	</li>
</template>

<script lang="ts">
import type { PropType } from 'vue'

import { t } from '@nextcloud/l10n'
import { computed, defineComponent } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import SharingAccessMenu from './SharingAccessMenu.vue'
import IconClose from '../../../img/symbols/close.svg?raw'
import { useShareTypes } from '../../composables/useShareTypes.ts'
import { PERMISSION_TYPES } from '../../models/Permissions.ts'
import { getFormerCreatorText } from '../../utils/getFormerCreatorText.ts'

interface ShareLike {
	id: number
	shareType: number
	shareWith: string
	displayName?: string
	permissions: string[]
}

export default defineComponent({
	components: {
		NcIconSvgWrapper,
		NcActions,
		NcActionButton,
		NcActionCheckbox,
		NcAvatar,
		SharingAccessMenu,
	},

	props: {
		share: {
			type: Object,
			required: true,
		},

		locked: {
			type: Boolean,
			required: true,
		},

		/** Whether shares can be deleted and permissions removed */
		canRemoveAccess: {
			type: Boolean,
			required: true,
		},

		/** Permissions of the current user, who cannot grant others */
		grantable: {
			type: Array as PropType<string[]>,
			required: true,
		},

		/** The share gives access to the team that owns the form */
		isOwningTeam: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['removeShare', 'update:share'],

	setup(props, { emit }) {
		const { SHARE_TYPES } = useShareTypes()
		const canAccessResults = computed(() =>
			props.share.permissions.includes(PERMISSION_TYPES.PERMISSION_RESULTS),
		)
		const canDeleteResults = computed(() =>
			props.share.permissions.includes(
				PERMISSION_TYPES.PERMISSION_RESULTS_DELETE,
			),
		)
		const canEditForm = computed(() =>
			props.share.permissions.includes(PERMISSION_TYPES.PERMISSION_EDIT),
		)
		const accessLabel = computed(() => {
			if (canEditForm.value) {
				if (canDeleteResults.value) {
					return t('forms', 'Can edit the form, view and delete responses')
				}
				return canAccessResults.value
					? t('forms', 'Can edit the form and view responses')
					: t('forms', 'Can edit the form')
			}
			if (canDeleteResults.value) {
				return t('forms', 'Can view and delete responses')
			}
			return canAccessResults.value
				? t('forms', 'Can view responses')
				: t('forms', 'Can respond')
		})
		const isNoUser = computed(
			() => props.share.shareType !== SHARE_TYPES.SHARE_TYPE_USER,
		)
		const displayName = computed(() =>
			props.share.displayName
				? props.share.displayName
				: props.share.shareWith,
		)
		const displayNameAppendix = computed(() => {
			switch (props.share.shareType) {
				case SHARE_TYPES.SHARE_TYPE_GROUP:
					return `(${t('forms', 'Group')})`
				case SHARE_TYPES.SHARE_TYPE_CIRCLE:
					return props.isOwningTeam
						? `(${t('forms', 'Owns this form')})`
						: `(${t('forms', 'Team')})`
				default:
					return ''
			}
		})

		/**
		 * Whether the current user can grant a permission, or remove it if the share has it
		 *
		 * @param permission The permission
		 */
		const canGrant = (permission: string): boolean =>
			props.share.permissions.includes(permission)
				? props.canRemoveAccess
				: !props.locked && props.grantable.includes(permission)

		const formerCreator = computed(() => getFormerCreatorText(props.share))

		const removeShare = (): void => {
			emit('removeShare', props.share)
		}

		/**
		 * Grant or remove permission from share
		 *
		 * @param permission The permission to grant or remove
		 * @param hasPermission True if granted, False if removed
		 */
		const updatePermission = (
			permission: string,
			hasPermission: boolean,
		): void => {
			const share = { ...(props.share as ShareLike) }
			if (hasPermission) {
				share.permissions = [...new Set([...share.permissions, permission])]
			} else {
				share.permissions = share.permissions.filter(
					(perm: string) => perm !== permission,
				)
			}
			emit('update:share', share)
		}

		/**
		 * Grant or remove the results permission, removing it also removes the results_delete permission
		 *
		 * @param hasPermission If the results permission should be granted
		 */
		const updatePermissionResults = (hasPermission: boolean): void => {
			if (hasPermission) {
				updatePermission(PERMISSION_TYPES.PERMISSION_RESULTS, true)
				return
			}
			emit('update:share', {
				...(props.share as ShareLike),
				permissions: (props.share as ShareLike).permissions.filter(
					(permission) =>
						permission !== PERMISSION_TYPES.PERMISSION_RESULTS
						&& permission !== PERMISSION_TYPES.PERMISSION_RESULTS_DELETE,
				),
			})
		}

		/**
		 * @param hasPermission If the results_delete permission should be granted
		 */
		const updatePermissionDeleteResults = (hasPermission: boolean): void => {
			updatePermission(
				PERMISSION_TYPES.PERMISSION_RESULTS_DELETE,
				hasPermission,
			)
		}

		/**
		 * @param hasPermission If the results_delete permission should be granted
		 */
		const updatePermissionEdit = (hasPermission: boolean): void => {
			updatePermission(PERMISSION_TYPES.PERMISSION_EDIT, hasPermission)
		}

		return {
			t,
			IconClose,
			PERMISSION_TYPES,
			accessLabel,
			SHARE_TYPES,
			canGrant,
			canAccessResults,
			canDeleteResults,
			canEditForm,
			isNoUser,
			displayName,
			displayNameAppendix,
			formerCreator,
			removeShare,
			updatePermissionResults,
			updatePermissionDeleteResults,
			updatePermissionEdit,
		}
	},
})
</script>

<style lang="scss" scoped>
.share-div {
	display: flex;
	min-height: calc(
		var(--default-clickable-area) + 4 * var(--default-grid-baseline)
	);
	align-items: center;

	&__desc {
		display: flex;
		flex: 1 1 0;
		flex-direction: column;
		align-items: flex-start;
		min-width: 0;
		padding-inline: calc(2 * var(--default-grid-baseline));
	}

	&__name,
	&__creator {
		max-width: 100%;
		overflow-wrap: anywhere;
	}

	&__creator {
		color: var(--color-text-maxcontrast);
	}
}
</style>
