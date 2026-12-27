<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcDialog
		:name="texts.name"
		size="normal"
		isForm
		:closeOnClickOutside="false"
		:noClose="saving"
		contentClasses="team-dialog"
		@submit="onSubmit"
		@update:open="!$event && $emit('close')">
		<NcSelect
			v-model="target"
			class="team-dialog__select"
			:options="targets"
			:inputLabel="texts.label"
			:loading="loading"
			:clearable="false"
			:disabled="saving"
			required />
		<div role="status">
			<ul v-if="consequences.length > 0" class="team-dialog__consequences">
				<li v-for="text in consequences" :key="text">
					{{ text }}
				</li>
			</ul>
		</div>
		<NcNoteCard v-if="error" type="error" showAlert :text="error" />
		<template v-if="fileLoss">
			<NcNoteCard type="warning" showAlert :text="fileLoss" />
			<NcCheckboxRadioSwitch
				ref="fileLossCheckbox"
				v-model="acceptFileLoss"
				:disabled="saving">
				{{ t('forms', 'Move the form without its files') }}
			</NcCheckboxRadioSwitch>
		</template>
		<template #actions>
			<NcButton :aria-disabled="saving" @click="saving || $emit('close')">
				{{ t('forms', 'Cancel') }}
			</NcButton>
			<NcButton
				type="submit"
				:variant="fileLoss ? 'error' : 'primary'"
				:disabled="!target || (!!fileLoss && !acceptFileLoss)"
				:aria-disabled="saving">
				<template v-if="saving" #icon>
					<NcLoadingIcon />
				</template>
				{{ texts.submit }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type { FormsForm, FormsTeam } from '../types/Entities.d.ts'

import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, defineComponent, nextTick, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { getRefusal } from '../utils/getRefusal.ts'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'

/** A team, or the forms of the user without an id */
interface Target {
	id: string | null
	label: string
}

export default defineComponent({
	name: 'TeamDialog',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcDialog,
		NcLoadingIcon,
		NcNoteCard,
		NcSelect,
	},

	props: {
		/** Create a form for a team, or choose where a copy of the form or the form itself goes */
		mode: {
			type: String as PropType<'create' | 'copy' | 'move'>,
			required: true,
		},

		/** The form to copy or move */
		form: {
			type: Object as PropType<FormsForm>,
			default: undefined,
		},
	},

	emits: {
		close: () => true,
		/**
		 * The form was created
		 *
		 * @param form The new form
		 */
		created: (form: FormsForm) => Boolean(form),
		/**
		 * The form was moved to the team or person of the given name
		 *
		 * @param formId The id of the form
		 * @param targetName The name of the team or list
		 */
		moved: (formId: number, targetName: string) =>
			formId > 0 && targetName !== '',
	},

	setup(props, { emit }) {
		const teams = ref<FormsTeam[]>([])
		const target = ref<Target | null>(null)
		const loading = ref(true)
		const saving = ref(false)
		const error = ref('')
		const fileLoss = ref('')
		const acceptFileLoss = ref(false)
		const fileLossCheckbox = ref<InstanceType<
			typeof NcCheckboxRadioSwitch
		> | null>(null)

		const texts = computed(() => {
			switch (props.mode) {
				case 'create':
					return {
						name: t('forms', 'New team form'),
						label: t('forms', 'Team that owns the form'),
						submit: t('forms', 'Create form'),
						error: t('forms', 'Unable to create a new form'),
					}
				case 'copy':
					return {
						name: t('forms', 'Copy form'),
						label: t('forms', 'Where to put the copy'),
						submit: t('forms', 'Copy form'),
						error: t('forms', 'Unable to copy form'),
					}
				default:
					return {
						name: t('forms', 'Move form'),
						label: t('forms', 'Where to move the form'),
						submit: t('forms', 'Move form'),
						error: t('forms', 'Unable to move the form'),
					}
			}
		})

		const targets = computed<Target[]>(() => {
			const teamId = props.form?.teamId
			const options: Target[] = teams.value.map(({ id, displayName }) => ({
				id,
				label: displayName,
			}))
			if (props.mode !== 'create' && teamId) {
				options.push({ id: null, label: t('forms', 'Your forms') })
			}
			return props.mode === 'move'
				? options.filter(({ id }) => id !== teamId)
				: options
		})

		const consequences = computed<string[]>(() => {
			if (props.mode !== 'move' || !target.value) {
				return []
			}
			const texts: string[] = []
			if (props.form?.teamId) {
				texts.push(
					t(
						'forms',
						'Members of {team} lose access to the form and its responses, unless it is shared with them.',
						{ team: props.form.teamName ?? t('forms', 'the team') },
						{ escape: false, sanitize: false },
					),
				)
			}
			if (target.value.id !== null) {
				texts.push(
					t(
						'forms',
						'All members of {team} can edit the form, share it, and see and export its responses.',
						{ team: target.value.label },
						{ escape: false, sanitize: false },
					),
					t(
						'forms',
						'The owner and admins of {team} manage the form. Only they can archive it, delete it permanently or move it again.',
						{ team: target.value.label },
						{ escape: false, sanitize: false },
					),
				)
			}
			if (!fileLoss.value) {
				texts.push(
					t(
						'forms',
						'Uploaded files and a linked spreadsheet are moved as well. The form is locked until this is done.',
					),
				)
			}
			return texts
		})

		watch(target, () => {
			fileLoss.value = ''
			acceptFileLoss.value = false
		})

		const focusFileLossCheckbox = async (): Promise<void> => {
			await nextTick()
			const checkbox = fileLossCheckbox.value?.$el as HTMLElement | undefined
			checkbox?.querySelector('input')?.focus()
		}

		const onSubmit = async (): Promise<void> => {
			if (
				!target.value
				|| saving.value
				|| (fileLoss.value && !acceptFileLoss.value)
			) {
				return
			}
			saving.value = true
			error.value = ''
			const { id: teamId, label } = target.value
			try {
				if (props.mode === 'move') {
					await axios.patch(
						generateOcsUrl('apps/forms/api/v3/forms/{id}', {
							id: props.form!.id,
						}),
						{
							keyValuePairs: { teamId },
							acceptFileLoss: acceptFileLoss.value,
						},
					)
					emit('moved', props.form!.id, label)
				} else {
					const response = await axios.post(
						generateOcsUrl('apps/forms/api/v3/forms'),
						{ fromId: props.form?.id, teamId },
					)
					emit('created', OcsResponse2Data<FormsForm>(response))
				}
				emit('close')
			} catch (failure) {
				acceptFileLoss.value = false
				fileLoss.value = getRefusal(failure, [409]) ?? ''
				if (!fileLoss.value) {
					logger.error(texts.value.error, { error: failure })
					error.value =
						getRefusal(failure, [400, 403]) ?? texts.value.error
				}
			} finally {
				saving.value = false
			}
			if (fileLoss.value) {
				await focusFileLossCheckbox()
			}
		}

		onMounted(async () => {
			try {
				teams.value = OcsResponse2Data<FormsTeam[]>(
					await axios.get(generateOcsUrl('apps/forms/api/v3/teams')),
				)
			} catch (failure) {
				logger.error('Could not load the teams', { error: failure })
				error.value = t('forms', 'The teams could not be loaded.')
			}
			loading.value = false
			target.value ??=
				targets.value.find(
					({ id }) => props.mode === 'copy' && id === props.form?.teamId,
				) ?? (targets.value.length === 1 ? targets.value[0] : null)
		})

		return {
			acceptFileLoss,
			consequences,
			error,
			fileLoss,
			fileLossCheckbox,
			loading,
			onSubmit,
			saving,
			t,
			target,
			targets,
			texts,
		}
	},
})
</script>

<style lang="scss" scoped>
.team-dialog__select.nc-select.v-select {
	width: 100%;
	margin-block: calc(3 * var(--default-grid-baseline))
		calc(2 * var(--default-grid-baseline));
}

.team-dialog__consequences {
	padding-inline-start: calc(5 * var(--default-grid-baseline));
	list-style: disc;

	li {
		margin-block-end: var(--default-grid-baseline);
	}
}
</style>
