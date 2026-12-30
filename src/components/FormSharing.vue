<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<span class="form-sharing" :title="description || undefined">
		<template v-if="description">
			<span class="hidden-visually">{{ description }}</span>
			<span class="form-sharing__label" aria-hidden="true">
				{{ t('forms', 'Shared') }}
			</span>
			<span class="form-sharing__icon" aria-hidden="true">
				<NcIconSvgWrapper v-if="isOwn" :svg="ownSharing?.icon" :size="20" />
				<NcAvatar
					v-else
					:user="form.ownerId"
					:displayName="form.ownerDisplayName ?? form.ownerId"
					:size="24"
					disableMenu
					disableTooltip
					hideStatus />
			</span>
		</template>
	</span>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm } from '../types/Entities.d.ts'

import { getCurrentUser } from '@nextcloud/auth'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { computed, defineComponent } from 'vue'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import IconGroup from '../../img/symbols/group.svg?raw'
import IconLink from '../../img/symbols/link.svg?raw'
import IconPersonAdd from '../../img/symbols/person_add.svg?raw'
import { SHARE_TYPES } from '../composables/useShareTypes.ts'

const appConfig = loadState<{
	allowPermitAll?: boolean
	allowPublicLink?: boolean
}>('forms', 'appConfig', {})

/**
 * Whether and how a form is shared: the owner of a form of someone else, the kind of share of an own
 * form, nothing for an own form that is not shared or only in ways the administrator does not allow
 */
export default defineComponent({
	name: 'FormSharing',

	components: {
		NcAvatar,
		NcIconSvgWrapper,
	},

	props: {
		form: {
			type: Object as PropType<FormsForm>,
			required: true,
		},
	},

	setup(props) {
		const isOwn = computed(() => props.form.ownerId === getCurrentUser()?.uid)
		const shareTypes = computed(
			() =>
				new Set(
					(
						props.form.shares?.map(({ shareType }) => shareType)
						?? props.form.shareTypes
						?? []
					).filter(
						(shareType) =>
							appConfig.allowPublicLink
							|| shareType !== SHARE_TYPES.SHARE_TYPE_LINK,
					),
				),
		)
		const isOpenToAll = computed(() =>
			Boolean(appConfig.allowPermitAll && props.form.access?.permitAllUsers),
		)

		/** The icon and the description of how an own form is shared, null if it is not */
		const ownSharing = computed(() => {
			const kinds = shareTypes.value.size + Number(isOpenToAll.value)
			if (kinds === 0) {
				return null
			}
			if (kinds > 1) {
				return {
					icon: IconPersonAdd,
					description: t('forms', 'Shared in several ways'),
				}
			}
			if (isOpenToAll.value) {
				return {
					icon: IconGroup,
					description: t('forms', 'Shared with all accounts'),
				}
			}
			if (shareTypes.value.has(SHARE_TYPES.SHARE_TYPE_LINK)) {
				return {
					icon: IconLink,
					description: t('forms', 'Shared by link'),
				}
			}
			return shareTypes.value.has(SHARE_TYPES.SHARE_TYPE_USER)
				? {
						icon: IconPersonAdd,
						description: t('forms', 'Shared with accounts'),
					}
				: {
						icon: IconGroup,
						description: t('forms', 'Shared with groups or teams'),
					}
		})

		const description = computed(() => {
			if (!isOwn.value) {
				return props.form.ownerDisplayName
					? t(
							'forms',
							'Shared by {name}',
							{ name: props.form.ownerDisplayName },
							{ escape: false, sanitize: false },
						)
					: t('forms', 'Shared with you')
			}
			return ownSharing.value?.description ?? ''
		})

		return {
			description,
			isOwn,
			ownSharing,
			t,
		}
	},
})
</script>

<style scoped lang="scss">
.form-sharing {
	align-items: center;
	gap: var(--default-grid-baseline);
	height: calc(var(--default-grid-baseline) * 6);
	vertical-align: middle;
	color: var(--color-main-text);

	&__icon {
		display: flex;
		align-items: center;
		justify-content: center;
		width: calc(var(--default-grid-baseline) * 6);
		color: var(--color-primary-element);

		:deep(.icon-vue) {
			min-width: 0;
			min-height: 0;
		}
	}

	@media (max-width: 768px) {
		&__label {
			display: none;
		}
	}
}
</style>
