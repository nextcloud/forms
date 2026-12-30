<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section class="forms-list">
		<h2 ref="heading" class="forms-list__heading" tabindex="-1">
			{{ t('forms', 'Labels') }}
		</h2>
		<p class="forms-list__hint">
			{{
				t(
					'forms',
					'Labels group forms in the navigation. Only you can see your labels. Archived and deleted forms are counted too.',
				)
			}}
		</p>
		<form class="labels-list__create" @submit.prevent="onCreate">
			<NcTextField
				v-model="newName"
				class="labels-list__input"
				:label="t('forms', 'New label')"
				:maxlength="nameMaxLength" />
			<NcButton type="submit">
				<template #icon>
					<NcIconSvgWrapper :svg="IconNewLabel" />
				</template>
				{{ t('forms', 'Create label') }}
			</NcButton>
		</form>
		<table
			v-if="rows.length > 0"
			ref="table"
			class="labels-list__table"
			:aria-label="t('forms', 'Labels')">
			<thead>
				<tr>
					<th
						v-for="column in columns"
						:key="column.key"
						:aria-sort="sortedBy === column.key ? sortDirection : 'none'"
						scope="col">
						<NcButton
							class="labels-list__sort"
							:class="{
								'labels-list__sort--active': sortedBy === column.key,
							}"
							alignment="start-reverse"
							variant="tertiary"
							@click="sortBy(column.key)">
							<template #icon>
								<NcIconSvgWrapper :svg="sortIcon(column.key)" />
							</template>
							{{ column.name }}
						</NcButton>
					</th>
					<th scope="col">
						<span class="hidden-visually">
							{{ t('forms', 'Actions') }}
						</span>
					</th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="label in rows" :key="label.id" :data-label-id="label.id">
					<td v-if="renamingId === label.id" colspan="3">
						<form
							class="labels-list__rename"
							@submit.prevent="onRename(label)"
							@keydown.esc="$event.isComposing || stopRenaming(label)">
							<NcTextField
								v-model="draft"
								class="labels-list__input"
								:label="t('forms', 'Rename label')"
								:maxlength="nameMaxLength" />
							<NcButton type="submit" variant="primary">
								{{ t('forms', 'Save') }}
							</NcButton>
							<NcButton @click="stopRenaming(label)">
								{{ t('forms', 'Cancel') }}
							</NcButton>
						</form>
					</td>
					<template v-else>
						<th class="labels-list__name" scope="row">
							<div>
								<NcIconSvgWrapper :svg="IconLabel" />
								<span dir="auto">{{ label.name }}</span>
							</div>
						</th>
						<td class="labels-list__count">
							{{ n('forms', '%n form', '%n forms', formCount(label)) }}
						</td>
						<td>
							<div class="labels-list__actions">
								<NcButton
									class="labels-list__rename-button"
									:aria-label="
										t(
											'forms',
											'Rename label {name}',
											{ name: label.name },
											{ escape: false, sanitize: false },
										)
									"
									:title="t('forms', 'Rename label')"
									variant="tertiary"
									@click="startRenaming(label)">
									<template #icon>
										<NcIconSvgWrapper :svg="IconPencil" />
									</template>
								</NcButton>
								<NcButton
									:aria-label="
										t(
											'forms',
											'Delete label {name}',
											{ name: label.name },
											{ escape: false, sanitize: false },
										)
									"
									:title="t('forms', 'Delete label')"
									variant="tertiary"
									@click="$emit('delete', label)">
									<template #icon>
										<NcIconSvgWrapper :svg="IconDelete" />
									</template>
								</NcButton>
							</div>
						</td>
					</template>
				</tr>
			</tbody>
		</table>
		<NcEmptyContent
			v-else-if="loaded"
			:name="
				labels.length > 0
					? t('forms', 'No labels yet')
					: t('forms', 'An error occurred while loading the labels')
			">
			<template #icon>
				<NcIconSvgWrapper :svg="IconLabel" :size="64" />
			</template>
		</NcEmptyContent>
		<p class="hidden-visually" role="status">
			{{ announcement }}
		</p>
	</section>
</template>

<script setup lang="ts">
import type { FormsForm, FormsLabel } from '../types/Entities.d.ts'

import { getCanonicalLocale, n, t } from '@nextcloud/l10n'
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconArrowDown from '../../img/symbols/arrow_downward.svg?raw'
import IconArrowUp from '../../img/symbols/arrow_upward.svg?raw'
import IconDelete from '../../img/symbols/delete.svg?raw'
import IconPencil from '../../img/symbols/edit.svg?raw'
import IconLabel from '../../img/symbols/label.svg?raw'
import IconNewLabel from '../../img/symbols/new_label.svg?raw'
import { nameMaxLength, useLabels } from '../composables/useLabels.ts'

type SortKey = 'name' | 'forms'

const props = defineProps<{
	forms: FormsForm[]
	loaded: boolean
}>()

defineEmits<{
	delete: [label: FormsLabel]
}>()

const { labels, customLabels, createLabel, renameLabel } = useLabels()

const heading = useTemplateRef<HTMLElement>('heading')
const table = useTemplateRef<HTMLElement>('table')
const newName = ref('')
const renamingId = ref<number | null>(null)
const draft = ref('')
const announcement = ref('')
/** The column to sort by, or null for the order of the navigation */
const sortedBy = ref<SortKey | null>(null)
const sortDirection = ref<'ascending' | 'descending'>('ascending')
const columns: { key: SortKey; name: string }[] = [
	{ key: 'name', name: t('forms', 'Name') },
	{ key: 'forms', name: t('forms', 'Forms') },
]
let creating = false
/** Ids of the labels whose new name is being saved */
const saving = new Set<number>()
/** The element that had the focus before the rows changed */
let focused: Element | null = null

const formCounts = computed(() => {
	const counts = new Map<number, number>()
	for (const id of props.forms.flatMap((form) => form.labels ?? [])) {
		counts.set(id, (counts.get(id) ?? 0) + 1)
	}
	return counts
})

/** The labels in the order to show them */
const rows = computed(() => {
	if (sortedBy.value === null) {
		return customLabels.value
	}
	const compare =
		sortedBy.value === 'name'
			? (a: FormsLabel, b: FormsLabel) =>
					a.name.localeCompare(b.name, getCanonicalLocale(), {
						numeric: true,
					})
			: (a: FormsLabel, b: FormsLabel) => formCount(a) - formCount(b)
	const sign = sortDirection.value === 'ascending' ? 1 : -1
	return [...customLabels.value].sort((a, b) => sign * compare(a, b))
})

/**
 * @param label The label.
 * @return The number of forms with the label.
 */
function formCount(label: FormsLabel): number {
	return formCounts.value.get(label.id) ?? 0
}

/**
 * Sort by a column, or reverse the order if the labels are sorted by it already.
 *
 * @param key The column.
 */
function sortBy(key: SortKey): void {
	sortDirection.value =
		sortedBy.value === key && sortDirection.value === 'ascending'
			? 'descending'
			: 'ascending'
	sortedBy.value = key
}

/**
 * @param key The column.
 * @return The icon for the direction the labels are sorted in, or would be by the column.
 */
function sortIcon(key: SortKey): string {
	return sortedBy.value === key && sortDirection.value === 'descending'
		? IconArrowDown
		: IconArrowUp
}

/**
 * Move the focus to the field to rename a label, or to the button that shows it.
 *
 * @param labelId The id of the label.
 */
function focusRow(labelId: number): void {
	table.value
		?.querySelector<HTMLElement>(
			`[data-label-id="${labelId}"] :is(input, .labels-list__rename-button)`,
		)
		?.focus()
}

/**
 * Create a label from the name typed by the user, and empty the field unless the user has
 * typed something else since.
 */
async function onCreate(): Promise<void> {
	if (creating) {
		return
	}
	creating = true
	announcement.value = ''
	const name = newName.value
	const label = await createLabel(name)
	creating = false
	if (label) {
		if (newName.value === name) {
			newName.value = ''
		}
		announcement.value = t(
			'forms',
			'Label {name} created',
			{ name: label.name },
			{ escape: false, sanitize: false },
		)
	}
}

/**
 * Show the field to rename a label.
 *
 * @param label The label.
 */
async function startRenaming(label: FormsLabel): Promise<void> {
	draft.value = label.name
	renamingId.value = label.id
	await nextTick()
	focusRow(label.id)
}

/**
 * Hide the field to rename a label and move the focus to the button that showed it, unless
 * the focus is elsewhere already.
 *
 * @param label The label.
 */
async function stopRenaming(label: FormsLabel): Promise<void> {
	renamingId.value = null
	await nextTick()
	if (document.activeElement === document.body) {
		focusRow(label.id)
	}
}

/**
 * Rename a label to the name typed by the user, and hide the field unless the user has typed
 * something else since.
 *
 * @param label The label.
 */
async function onRename(label: FormsLabel): Promise<void> {
	if (saving.has(label.id)) {
		return
	}
	saving.add(label.id)
	const name = draft.value
	const renamed = await renameLabel(label, name)
	saving.delete(label.id)
	if (renamed && renamingId.value === label.id && draft.value === name) {
		await stopRenaming(label)
	}
}

watch(rows, () => {
	focused = document.activeElement
})

watch(
	rows,
	(newRows, oldRows) => {
		if (document.activeElement !== document.body) {
			return
		}
		if (
			focused instanceof HTMLElement
			&& focused !== document.body
			&& focused.isConnected
		) {
			focused.focus()
			return
		}
		const index = oldRows.findIndex(
			(label) => !newRows.some(({ id }) => id === label.id),
		)
		if (index < 0) {
			return
		}
		const next = newRows[index] ?? newRows[index - 1]
		if (next) {
			focusRow(next.id)
		} else {
			heading.value?.focus()
		}
	},
	{ flush: 'post' },
)
</script>

<style scoped lang="scss">
@use '../scssmixins/formsList.scss' as *;

@include forms-list;

.labels-list {
	&__create,
	&__rename {
		display: flex;
		flex-wrap: wrap;
		align-items: flex-end;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__create {
		margin-block-end: calc(var(--default-grid-baseline) * 4);
		margin-inline-start: calc(
			var(--default-clickable-area) + var(--app-navigation-padding)
		);
	}

	&__input {
		flex: 1 1 calc(var(--default-clickable-area) * 5);
		max-width: calc(var(--default-clickable-area) * 12);
	}

	&__table {
		width: 100%;
		border-collapse: collapse;

		tr {
			border-block-end: 1px solid var(--color-border);

			&:hover {
				background-color: transparent;
			}
		}

		th,
		td {
			padding-block: var(--default-grid-baseline);
			vertical-align: middle;
		}

		thead th {
			color: var(--color-text-maxcontrast);

			&:first-child {
				width: 100%;
				padding-inline-start: calc(
					var(--default-clickable-area) - var(--default-grid-baseline)
				);
			}
		}
	}

	&__sort {
		&:not(&--active, :hover, :focus-visible) :deep(.button-vue__icon) {
			opacity: 0;
		}
	}

	&__name {
		font-weight: normal;
		text-align: start;

		> div {
			display: flex;
			align-items: center;
			gap: var(--app-navigation-padding);
			overflow-wrap: anywhere;
		}
	}

	&__count {
		padding-inline: calc(var(--default-grid-baseline) * 3);
		color: var(--color-text-maxcontrast);
		white-space: nowrap;
	}

	&__actions {
		display: flex;
	}
}
</style>
