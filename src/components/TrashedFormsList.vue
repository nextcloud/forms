<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<FormsList
		ref="list"
		:name="t('forms', 'Deleted forms')"
		:hint="
			n(
				'forms',
				'Deleted forms are removed permanently after {days} day.',
				'Deleted forms are removed permanently after {days} days.',
				trashRetentionDays,
				{ days: trashRetentionDays },
			)
		"
		:forms="forms"
		:columns="[{ key: 'deleted', name: t('forms', 'Deleted') }]"
		:emptyName="t('forms', 'No deleted forms')"
		:emptyIcon="IconDelete">
		<template #default="{ form }">
			<NcListItem
				:data-trashed-form-id="form.id"
				:actionsAriaLabel="t('forms', 'Form actions')"
				:name="form.title || t('forms', 'New form')"
				:to="{ name: 'formRoot', params: { hash: form.hash } }"
				forceDisplayActions
				forceMenu>
				<template #name>
					<span :title="form.title || t('forms', 'New form')">
						{{ form.title || t('forms', 'New form') }}
					</span>
				</template>
				<template #icon>
					<FormPreview v-if="gridView" :form="form" />
					<NcIconSvgWrapper v-else :svg="FormsIcon" :size="16" />
				</template>
				<template v-if="gridView && form.deletedAt" #subname>
					<span class="hidden-visually">
						{{ deletedLabel(form.deletedAt) }}
					</span>
					<span aria-hidden="true">{{
						relativeDate(form.deletedAt)
					}}</span>
				</template>
				<template v-else-if="!gridView" #subname>
					{{ deletionDetails(form) }}
				</template>
				<template v-if="!gridView && form.deletedAt" #details>
					<span class="hidden-visually">
						{{ deletedLabel(form.deletedAt) }}
					</span>
					<span aria-hidden="true">{{
						relativeDate(form.deletedAt)
					}}</span>
				</template>
				<template v-if="!gridView" #extra-actions>
					<NcButton
						:aria-label="
							t(
								'forms',
								'Restore {title}',
								{ title: form.title || t('forms', 'New form') },
								{ escape: false, sanitize: false },
							)
						"
						variant="tertiary"
						@click="$emit('restore', form.id)">
						<template #icon>
							<NcIconSvgWrapper :svg="IconRestore" />
						</template>
						<template v-if="!isMobile">
							{{ t('forms', 'Restore') }}
						</template>
					</NcButton>
				</template>
				<template #actions>
					<NcActionButton
						v-if="gridView"
						closeAfterClick
						@click="$emit('restore', form.id)">
						<template #icon>
							<NcIconSvgWrapper :svg="IconRestore" />
						</template>
						{{ t('forms', 'Restore') }}
					</NcActionButton>
					<NcActionButton
						class="action--error"
						closeAfterClick
						@click="onDeletePermanently(form)">
						<template #icon>
							<NcIconSvgWrapper :svg="IconDeleteForever" />
						</template>
						{{ t('forms', 'Delete form') }}
					</NcActionButton>
				</template>
			</NcListItem>
		</template>
	</FormsList>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm } from '../types/Entities.d.ts'

import { getDialogBuilder } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { useIsMobile } from '@nextcloud/vue'
import { defineComponent, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import FormPreview from './FormPreview.vue'
import FormsList from './FormsList.vue'
import FormsIcon from '../../img/forms-dark.svg?raw'
import IconDelete from '../../img/symbols/delete.svg?raw'
import IconDeleteForever from '../../img/symbols/delete_forever.svg?raw'
import IconRestore from '../../img/symbols/history.svg?raw'
import { gridView } from '../composables/useGridView.ts'
import {
	permanentDeletionDate,
	trashRetentionDays,
} from '../composables/useTrash.ts'
import { relativeDate } from '../utils/RelativeDate.ts'

export default defineComponent({
	name: 'TrashedFormsList',

	components: {
		FormPreview,
		FormsList,
		NcActionButton,
		NcButton,
		NcIconSvgWrapper,
		NcListItem,
	},

	props: {
		forms: {
			type: Array as PropType<FormsForm[]>,
			required: true,
		},
	},

	emits: ['restore', 'delete'],

	setup(props, { emit }) {
		const list = ref<InstanceType<typeof FormsList> | null>(null)
		const isMobile = useIsMobile()

		watch(
			() => props.forms,
			(forms, oldForms) => {
				if (document.activeElement !== document.body) {
					return
				}
				const index = oldForms.findIndex(
					(form) => !forms.some(({ id }) => id === form.id),
				)
				const next = forms[index] ?? forms[index - 1]
				const link = next
					? document.querySelector<HTMLElement>(
							`[data-trashed-form-id="${next.id}"] a`,
						)
					: null
				if (link) {
					link.focus()
				} else {
					list.value?.focusHeading()
				}
			},
			{ flush: 'post' },
		)

		const deletedLabel = (deletedAt: number): string =>
			t(
				'forms',
				'Deleted {relativeDate}',
				{ relativeDate: relativeDate(deletedAt) },
				{ escape: false, sanitize: false },
			)

		const deletionDetails = (form: FormsForm): string => {
			const date = permanentDeletionDate(form)
			if (date === null) {
				return ''
			}
			return t(
				'forms',
				'Deleted permanently {relativeDate}',
				{ relativeDate: relativeDate(date) },
				{ escape: false, sanitize: false },
			)
		}

		const onDeletePermanently = async (form: FormsForm): Promise<void> => {
			const title = form.title || t('forms', 'New form')
			let confirmed = false
			await getDialogBuilder(t('forms', 'Delete permanently'))
				.setText(
					t(
						'forms',
						'Delete {title} permanently? Its questions and responses cannot be restored.',
						{ title },
						{ escape: false, sanitize: false },
					),
				)
				.setButtons([
					{ label: t('forms', 'Cancel'), callback: () => {} },
					{
						label: t('forms', 'Delete permanently'),
						variant: 'error',
						callback: () => {
							confirmed = true
						},
					},
				])
				.build()
				.show()
				.catch(() => {})
			if (confirmed) {
				emit('delete', form.id)
			}
		}

		return {
			isMobile,
			list,
			deletedLabel,
			deletionDetails,
			gridView,
			relativeDate,
			onDeletePermanently,
			trashRetentionDays,
			FormsIcon,
			IconDelete,
			IconDeleteForever,
			IconRestore,
			n,
			t,
		}
	},
})
</script>
