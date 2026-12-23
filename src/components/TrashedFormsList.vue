<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section class="forms-list">
		<h2 ref="heading" class="forms-list__heading" tabindex="-1">
			{{ t('forms', 'Deleted forms') }}
		</h2>
		<p class="forms-list__hint">
			{{
				n(
					'forms',
					'Deleted forms are removed permanently after {days} day.',
					'Deleted forms are removed permanently after {days} days.',
					trashRetentionDays,
					{ days: trashRetentionDays },
				)
			}}
		</p>
		<div v-if="forms.length > 0" class="forms-list__header" aria-hidden="true">
			{{ t('forms', 'Name') }}
		</div>
		<ul v-if="forms.length > 0" :aria-label="t('forms', 'Deleted forms')">
			<NcListItem
				v-for="form in forms"
				:key="form.id"
				:data-trashed-form-id="form.id"
				:actionsAriaLabel="t('forms', 'Form actions')"
				:name="form.title || t('forms', 'New form')"
				:to="{ name: 'formRoot', params: { hash: form.hash } }"
				forceDisplayActions
				forceMenu>
				<template #icon>
					<NcIconSvgWrapper :svg="FormsIcon" :size="16" />
				</template>
				<template #subname>
					{{ deletionDetails(form) }}
				</template>
				<template #extra-actions>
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
						{{ t('forms', 'Restore') }}
					</NcButton>
				</template>
				<template #actions>
					<NcActionButton
						closeAfterClick
						@click="onDeletePermanently(form)">
						<template #icon>
							<NcIconSvgWrapper :svg="IconDelete" />
						</template>
						{{ t('forms', 'Delete permanently') }}
					</NcActionButton>
				</template>
			</NcListItem>
		</ul>
		<NcEmptyContent v-else :name="t('forms', 'No deleted forms')">
			<template #icon>
				<NcIconSvgWrapper :svg="IconDelete" :size="64" />
			</template>
		</NcEmptyContent>
	</section>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm } from '../types/Entities.d.ts'

import { getDialogBuilder } from '@nextcloud/dialogs'
import { getLanguage, n, t } from '@nextcloud/l10n'
import moment from '@nextcloud/moment'
import { defineComponent, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import FormsIcon from '../../img/forms-dark.svg?raw'
import IconDelete from '../../img/symbols/delete.svg?raw'
import IconRestore from '../../img/symbols/history.svg?raw'
import {
	permanentDeletionDate,
	trashRetentionDays,
} from '../composables/useTrash.ts'

export default defineComponent({
	name: 'TrashedFormsList',

	components: {
		NcActionButton,
		NcButton,
		NcEmptyContent,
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
		const heading = ref<HTMLElement | null>(null)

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
				;(link ?? heading.value)?.focus()
			},
			{ flush: 'post' },
		)

		const deletionDetails = (form: FormsForm): string => {
			const date = permanentDeletionDate(form)
			if (date === null) {
				return ''
			}
			return t(
				'forms',
				'Deleted permanently {relativeDate}',
				{ relativeDate: moment(date).locale(getLanguage()).fromNow() },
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
			heading,
			deletionDetails,
			onDeletePermanently,
			trashRetentionDays,
			FormsIcon,
			IconDelete,
			IconRestore,
			n,
			t,
		}
	},
})
</script>

<style scoped lang="scss">
@use '../scssmixins/formsList.scss' as *;

@include forms-list;
</style>
