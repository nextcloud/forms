<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<fieldset ref="rootElement" class="answer-restrictions">
		<legend class="answer-restrictions__legend">
			{{ legend ?? t('forms', 'Restrictions') }}
		</legend>
		<div
			v-for="(row, index) in rows"
			:key="row.id"
			class="answer-restrictions__restriction">
			<div
				class="answer-restrictions__row"
				:class="{
					'answer-restrictions__row--text':
						row.kind === 'contains' || row.kind === 'notContains',
				}">
				<div class="answer-restrictions__controls">
					<NcSelect
						class="answer-restrictions__select"
						:ariaLabelCombobox="
							t('forms', 'Restriction {number}', { number: index + 1 })
						"
						:clearable="false"
						:searchable="false"
						:options="kindOptions[row.kind]"
						:modelValue="selectedKinds[row.id]"
						@update:modelValue="(option) => changeKind(row, option.id)">
						<template #option="option">
							{{ option.label }}
						</template>
						<template #selected-option="option">
							<span class="answer-restrictions__selected">
								{{ option.label }}
							</span>
						</template>
					</NcSelect>
					<NcSelect
						v-if="row.kind === 'length' || row.kind === 'number'"
						class="answer-restrictions__select"
						:ariaLabelCombobox="
							t('forms', 'Condition of {restriction}', {
								restriction: kindLabels[row.kind],
							})
						"
						:clearable="false"
						:searchable="false"
						:options="conditionOptions[row.kind]"
						:modelValue="selectedConditions[row.id]"
						@update:modelValue="
							(option) => changeCondition(row, option.id)
						">
						<template #option="option">
							{{ option.label }}
						</template>
						<template #selected-option="option">
							<span class="answer-restrictions__selected">
								{{ option.label }}
							</span>
						</template>
					</NcSelect>
					<template v-if="row.kind === 'length'">
						<NcTextField
							v-if="row.condition !== 'atMost'"
							type="number"
							min="1"
							:label="t('forms', 'Minimum characters')"
							:modelValue="fieldValue('lengthMin')"
							v-bind="fieldState('lengthMin')"
							@update:modelValue="
								(value) => saveField('lengthMin', value)
							" />
						<NcTextField
							v-if="row.condition !== 'atLeast'"
							type="number"
							min="1"
							:label="t('forms', 'Maximum characters')"
							:modelValue="fieldValue('lengthMax')"
							v-bind="fieldState('lengthMax')"
							@update:modelValue="
								(value) => saveField('lengthMax', value)
							" />
					</template>
					<template
						v-else-if="
							row.kind === 'number'
							&& (row.condition === 'between'
								|| row.condition === 'notBetween')
						">
						<NcTextField
							type="number"
							step="any"
							:label="t('forms', 'Lowest number')"
							:modelValue="fieldValue('numberMin')"
							v-bind="fieldState('numberMin')"
							@update:modelValue="
								(value) => saveField('numberMin', value)
							" />
						<NcTextField
							type="number"
							step="any"
							:label="t('forms', 'Highest number')"
							:modelValue="fieldValue('numberMax')"
							v-bind="fieldState('numberMax')"
							@update:modelValue="
								(value) => saveField('numberMax', value)
							" />
					</template>
					<NcTextField
						v-else-if="row.kind === 'number'"
						type="number"
						step="any"
						:label="t('forms', 'Number')"
						:modelValue="fieldValue('number')"
						v-bind="fieldState('number')"
						@update:modelValue="(value) => saveField('number', value)" />
					<NcTextField
						v-else-if="
							row.kind === 'contains' || row.kind === 'notContains'
						"
						:label="
							row.kind === 'contains'
								? t('forms', 'Required text')
								: t('forms', 'Excluded text')
						"
						:maxlength="answerLengthMax"
						:modelValue="fieldValue(textField(row.kind))"
						v-bind="fieldState(textField(row.kind))"
						@update:modelValue="
							(value) => saveField(textField(row.kind), value)
						" />
				</div>
				<NcButton
					variant="tertiary"
					:aria-label="
						t('forms', 'Remove restriction {restriction}', {
							restriction: kindLabels[row.kind],
						})
					"
					@click="removeRow(row)">
					<template #icon>
						<NcIconSvgWrapper :svg="IconClose" />
					</template>
				</NcButton>
			</div>
			<p
				v-if="rowErrors[row.kind]"
				class="answer-restrictions__error"
				role="alert">
				{{ rowErrors[row.kind] }}
			</p>
		</div>
		<NcButton
			v-if="unusedKinds.length"
			ref="addButton"
			variant="tertiary"
			@click="addRow">
			<template #icon>
				<NcIconSvgWrapper :svg="IconAdd" />
			</template>
			{{ t('forms', 'Add restriction') }}
		</NcButton>
	</fieldset>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type {
	NumberRestriction,
	RestrictionKind,
	RestrictionSettings,
} from '../../composables/useRestrictions.ts'

import IconAdd from '@material-symbols/svg-400/outlined/add.svg?raw'
import IconClose from '@material-symbols/svg-400/outlined/close.svg?raw'
import { n, t } from '@nextcloud/l10n'
import { computed, defineComponent, nextTick, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import {
	numberRestriction,
	numberRestrictionSettings,
	restrictionsConflict,
} from '../../composables/useRestrictions.ts'

type LengthCondition = 'atLeast' | 'atMost' | 'between'

type RestrictionRow = {
	id: number
	kind: RestrictionKind
	condition: LengthCondition | NumberRestriction | null
}

type RestrictionField =
	| 'lengthMin'
	| 'lengthMax'
	| 'numberMin'
	| 'numberMax'
	| 'number'
	| 'textContains'
	| 'textNotContains'

const RESTRICTION_KEYS: Record<RestrictionKind, (keyof RestrictionSettings)[]> = {
	length: ['lengthMin', 'lengthMax'],
	contains: ['textContains'],
	notContains: ['textNotContains'],
	number: ['numberMin', 'numberMax', 'numberExclude'],
	whole: ['numberInteger'],
}

/**
 * The extra settings of one kind of restriction, each removed
 *
 * @param kind the kind of restriction
 */
function cleared(kind: RestrictionKind): RestrictionSettings {
	return Object.fromEntries(RESTRICTION_KEYS[kind].map((key) => [key, undefined]))
}

/**
 * Whether a kind of restriction is set
 *
 * @param kind the kind of restriction
 * @param settings the extra settings of the question
 */
function isSet(kind: RestrictionKind, settings: RestrictionSettings): boolean {
	return RESTRICTION_KEYS[kind].some((key) => settings[key] !== undefined)
}

/**
 * The condition the settings of a kind of restriction describe
 *
 * @param kind the kind of restriction
 * @param settings the extra settings of the question
 */
function conditionOf(
	kind: RestrictionKind,
	settings: RestrictionSettings,
): RestrictionRow['condition'] {
	if (kind === 'length') {
		if (settings.lengthMin && settings.lengthMax) {
			return 'between'
		}
		return settings.lengthMin ? 'atLeast' : 'atMost'
	}
	if (kind === 'number') {
		const restriction = numberRestriction(settings)
		return restriction === 'any' ? 'between' : restriction
	}
	return null
}

export default defineComponent({
	name: 'AnswerRestrictions',

	components: {
		NcButton,
		NcIconSvgWrapper,
		NcSelect,
		NcTextField,
	},

	props: {
		/**
		 * The kinds of restrictions the question offers, in display order
		 */
		kinds: {
			type: Array as PropType<RestrictionKind[]>,
			required: true,
		},

		/**
		 * The extra settings of the question
		 */
		extraSettings: {
			type: Object as PropType<RestrictionSettings>,
			required: true,
		},

		/**
		 * The longest answer that can be stored
		 */
		answerLengthMax: {
			type: Number,
			required: true,
		},

		/**
		 * The legend of the fieldset, where the restrictions apply to one part
		 * of the question only, like the "Other" answer of choice questions
		 */
		legend: {
			type: String,
			default: null,
		},
	},

	emits: ['change'],

	setup(props, { emit }) {
		const rootElement = ref<HTMLElement | null>(null)
		const addButton = ref<{ $el: HTMLElement } | null>(null)

		const kindLabels: Record<RestrictionKind, string> = {
			length: t('forms', 'Length'),
			contains: t('forms', 'Must contain'),
			notContains: t('forms', 'Must not contain'),
			number: t('forms', 'Number'),
			whole: t('forms', 'Whole numbers only'),
		}

		const lengthConditions: Record<LengthCondition, string> = {
			atLeast: t('forms', 'At least'),
			atMost: t('forms', 'At most'),
			between: t('forms', 'Between'),
		}

		const numberConditions: Record<Exclude<NumberRestriction, 'any'>, string> = {
			between: t('forms', 'Between'),
			notBetween: t('forms', 'Not between'),
			greaterThan: t('forms', 'Greater than'),
			atLeast: t('forms', 'At least'),
			lessThan: t('forms', 'Less than'),
			atMost: t('forms', 'At most'),
			equal: t('forms', 'Equal to'),
			notEqual: t('forms', 'Not equal to'),
		}

		const conditionLabels: Record<string, string> = {
			...numberConditions,
			...lengthConditions,
		}

		let nextRowId = 0

		const rows = ref<RestrictionRow[]>(
			props.kinds
				.filter((kind) => isSet(kind, props.extraSettings))
				.map((kind) => ({
					id: nextRowId++,
					kind,
					condition: conditionOf(kind, props.extraSettings),
				})),
		)

		const unusedKinds = computed(() =>
			props.kinds.filter(
				(kind) => !rows.value.some((row) => row.kind === kind),
			),
		)

		/**
		 * Why the last change of a restriction was not saved, by kind of restriction
		 */
		const rowErrors = ref<Partial<Record<RestrictionKind, string>>>({})

		/**
		 * Why the value last entered in a field was not saved, by field
		 */
		const fieldErrors = ref<Partial<Record<RestrictionField, string>>>({})

		/**
		 * The values entered in fields that were not saved, by field
		 */
		const drafts = ref<Partial<Record<RestrictionField, string>>>({})

		/**
		 * Drop the unsaved values and errors of the fields of a kind of restriction
		 *
		 * @param kind the kind of restriction
		 */
		const forget = (kind: RestrictionKind): void => {
			const fields: string[] = [
				...RESTRICTION_KEYS[kind],
				...(kind === 'number' ? ['number'] : []),
			]
			const without = <T,>(values: Partial<Record<RestrictionField, T>>) =>
				Object.fromEntries(
					Object.entries(values).filter(
						([field]) => !fields.includes(field),
					),
				) as Partial<Record<RestrictionField, T>>
			drafts.value = without(drafts.value)
			fieldErrors.value = without(fieldErrors.value)
		}

		/**
		 * The kinds a row can switch to, by the kind of the row: its own and
		 * those without a row
		 */
		const kindOptions = computed(
			() =>
				Object.fromEntries(
					props.kinds.map((kind) => [
						kind,
						[kind, ...unusedKinds.value]
							.sort(
								(a, b) =>
									props.kinds.indexOf(a) - props.kinds.indexOf(b),
							)
							.map((id) => ({ id, label: kindLabels[id] })),
					]),
				) as Record<
					RestrictionKind,
					{ id: RestrictionKind; label: string }[]
				>,
		)

		/**
		 * The conditions of the kinds of restrictions that have conditions
		 */
		const conditionOptions = {
			length: Object.entries(lengthConditions).map(([id, label]) => ({
				id,
				label,
			})),

			number: Object.entries(numberConditions).map(([id, label]) => ({
				id,
				label,
			})),
		}

		/**
		 * The selected kind of each row, by row id
		 */
		const selectedKinds = computed(() =>
			Object.fromEntries(
				rows.value.map((row) => [
					row.id,
					{ id: row.kind, label: kindLabels[row.kind] },
				]),
			),
		)

		/**
		 * The selected condition of each row, by row id
		 */
		const selectedConditions = computed(() =>
			Object.fromEntries(
				rows.value.map((row) => [
					row.id,
					{
						id: row.condition,
						label: conditionLabels[row.condition ?? ''],
					},
				]),
			),
		)

		/**
		 * The settings of a new restriction of a kind
		 *
		 * @param kind the kind of restriction
		 * @param settings the extra settings of the question without the restriction
		 */
		const defaults = (
			kind: RestrictionKind,
			settings: RestrictionSettings,
		): RestrictionSettings => {
			if (kind === 'number') {
				return numberRestrictionSettings('between', settings)
			}
			return kind === 'whole' ? { numberInteger: true } : {}
		}

		/**
		 * Save changed settings of a restriction unless they contradict another restriction,
		 * which is then reported below the restriction
		 *
		 * @param kind the kind of restriction
		 * @param changes the changed settings
		 * @param fallback the settings saved instead when the changes contradict another restriction
		 * @return true if the changes were saved
		 */
		const apply = (
			kind: RestrictionKind,
			changes: RestrictionSettings,
			fallback?: RestrictionSettings,
		): boolean => {
			const problem = restrictionsConflict({
				...props.extraSettings,
				...changes,
			})
			rowErrors.value = { ...rowErrors.value, [kind]: problem ?? undefined }
			if (problem) {
				if (fallback) {
					emit('change', fallback)
				}
				return false
			}
			if (Object.keys(changes).length) {
				emit('change', changes)
			}
			return true
		}

		/**
		 * Add a row of the first kind without one and focus it
		 */
		const addRow = async (): Promise<void> => {
			const kind = unusedKinds.value[0]
			rows.value = [
				...rows.value,
				{ id: nextRowId++, kind, condition: conditionOf(kind, {}) },
			]
			apply(kind, defaults(kind, props.extraSettings))
			await nextTick()
			rootElement.value
				?.querySelector<HTMLElement>(
					'.answer-restrictions__restriction:last-of-type input',
				)
				?.focus()
		}

		/**
		 * Remove a restriction and focus the button to add one
		 *
		 * @param row the row of the restriction
		 */
		const removeRow = async (row: RestrictionRow): Promise<void> => {
			rows.value = rows.value.filter((other) => other !== row)
			rowErrors.value = { ...rowErrors.value, [row.kind]: undefined }
			forget(row.kind)
			emit('change', cleared(row.kind))
			await nextTick()
			addButton.value?.$el.focus()
		}

		/**
		 * Turn a row into a restriction of another kind, removing its previous restriction
		 *
		 * @param row the row
		 * @param kind the new kind of restriction
		 */
		const changeKind = (row: RestrictionRow, kind: RestrictionKind): void => {
			const removed = cleared(row.kind)
			rowErrors.value = { ...rowErrors.value, [row.kind]: undefined }
			forget(row.kind)
			rows.value = rows.value.map((other) =>
				other === row
					? { ...row, kind, condition: conditionOf(kind, {}) }
					: other,
			)
			apply(
				kind,
				{
					...removed,
					...defaults(kind, { ...props.extraSettings, ...removed }),
				},
				removed,
			)
		}

		/**
		 * Change the condition of a restriction, keeping its numbers where possible
		 *
		 * @param row the row of the restriction
		 * @param condition the new condition
		 */
		const changeCondition = (
			row: RestrictionRow,
			condition: LengthCondition | NumberRestriction,
		): void => {
			const settings = props.extraSettings
			let changes: RestrictionSettings = {}
			if (row.kind === 'number') {
				changes = numberRestrictionSettings(
					condition as NumberRestriction,
					settings,
				)
			} else if (condition === 'atLeast') {
				changes = {
					lengthMin: settings.lengthMin ?? settings.lengthMax,
					lengthMax: undefined,
				}
			} else if (condition === 'atMost') {
				changes = {
					lengthMin: undefined,
					lengthMax: settings.lengthMax ?? settings.lengthMin,
				}
			}
			if (apply(row.kind, changes)) {
				forget(row.kind)
				rows.value = rows.value.map((other) =>
					other === row ? { ...row, condition } : other,
				)
			}
		}

		/**
		 * The settings field of a restriction about a text
		 *
		 * @param kind the kind of restriction
		 */
		const textField = (
			kind: RestrictionKind,
		): 'textContains' | 'textNotContains' =>
			kind === 'contains' ? 'textContains' : 'textNotContains'

		/**
		 * The settings a value entered in a field gives, or null if the value is
		 * incomplete
		 *
		 * @param field the field
		 * @param input the entered value
		 */
		const fieldSettings = (
			field: RestrictionField,
			input: string,
		): RestrictionSettings | null => {
			if (field === 'textContains' || field === 'textNotContains') {
				return { [field]: input || undefined }
			}
			const value = field.startsWith('length')
				? Number.parseInt(input, 10)
				: Number.parseFloat(input)
			if (isNaN(value)) {
				return null
			}
			if (field === 'number') {
				const { numberMin, numberMax } = props.extraSettings
				return {
					numberMin: numberMin === undefined ? undefined : value,
					numberMax: numberMax === undefined ? undefined : value,
				}
			}
			return { [field]: value }
		}

		/**
		 * Why the settings of a field cannot be saved: a length below 1 or above
		 * the stored answer length, a minimum above its maximum, or a contradiction
		 * with another restriction; null if they can
		 *
		 * @param field the field
		 * @param changes the settings the field gives
		 */
		const fieldProblem = (
			field: RestrictionField,
			changes: RestrictionSettings,
		): string | null => {
			const settings = { ...props.extraSettings, ...changes }
			if (field === 'lengthMin' || field === 'lengthMax') {
				const value = changes[field] as number
				if (value < 1) {
					return t('forms', 'Enter a number of at least {min}', { min: 1 })
				}
				if (value > props.answerLengthMax) {
					return n(
						'forms',
						'An answer can have at most %n character',
						'An answer can have at most %n characters',
						props.answerLengthMax,
					)
				}
			}
			const [min, max] = field.startsWith('length')
				? [settings.lengthMin, settings.lengthMax]
				: [settings.numberMin, settings.numberMax]
			if (min !== undefined && max !== undefined && min > max) {
				return t('forms', 'The minimum must not be greater than the maximum')
			}
			return restrictionsConflict(settings)
		}

		/**
		 * Save the value of a field if it fits; a value that does not fit stays
		 * in the field unsaved, and a reported error follows the current value
		 *
		 * @param field the field
		 * @param value the entered value
		 */
		const saveField = (
			field: RestrictionField,
			value: string | number,
		): void => {
			const input = String(value)
			const changes = fieldSettings(field, input)
			const problem = changes && fieldProblem(field, changes)
			if (!changes || problem) {
				drafts.value = { ...drafts.value, [field]: input }
				if (fieldErrors.value[field]) {
					fieldErrors.value = {
						...fieldErrors.value,
						[field]: problem || undefined,
					}
				}
				return
			}
			drafts.value = { ...drafts.value, [field]: undefined }
			fieldErrors.value = { ...fieldErrors.value, [field]: undefined }
			emit('change', changes)
		}

		watch(
			() => props.kinds,
			(kinds) => {
				for (const row of rows.value) {
					if (!kinds.includes(row.kind)) {
						rowErrors.value = {
							...rowErrors.value,
							[row.kind]: undefined,
						}
						forget(row.kind)
					}
				}
				rows.value = rows.value.filter((row) => kinds.includes(row.kind))
			},
		)

		watch(
			() => props.extraSettings,
			() => {
				for (const [field, draft] of Object.entries(drafts.value)) {
					if (draft !== undefined) {
						saveField(field as RestrictionField, draft)
					}
				}
				for (const row of rows.value) {
					if (!rowErrors.value[row.kind]) {
						continue
					}
					if (isSet(row.kind, props.extraSettings)) {
						rowErrors.value = {
							...rowErrors.value,
							[row.kind]: undefined,
						}
					} else {
						apply(row.kind, defaults(row.kind, props.extraSettings))
					}
				}
			},
			{ deep: true },
		)

		/**
		 * The saved value of a field
		 *
		 * @param field the field
		 */
		const savedValue = (field: RestrictionField): string => {
			const { extraSettings } = props
			const value =
				field === 'number'
					? (extraSettings.numberMin ?? extraSettings.numberMax)
					: extraSettings[field]
			return String(value ?? '')
		}

		/**
		 * The value a field shows: the unsaved value entered, otherwise the saved one
		 *
		 * @param field the field
		 */
		const fieldValue = (field: RestrictionField): string =>
			drafts.value[field] ?? savedValue(field)

		/**
		 * The error state of a field, and the check when it loses focus: a value
		 * that does not fit stays and is reported, an incomplete value is replaced
		 * by the saved one
		 *
		 * @param field the field
		 */
		const fieldState = (field: RestrictionField) => {
			const error = fieldErrors.value[field]
			return {
				error: !!error,
				helperText: error,
				'aria-invalid': error ? ('true' as const) : undefined,
				onBlur: (event: FocusEvent): void => {
					const draft = drafts.value[field]
					const changes =
						draft === undefined ? null : fieldSettings(field, draft)
					if (draft !== undefined && changes) {
						const problem = fieldProblem(field, changes)
						if (problem) {
							fieldErrors.value = {
								...fieldErrors.value,
								[field]: problem,
							}
						} else {
							saveField(field, draft)
						}
						return
					}
					drafts.value = { ...drafts.value, [field]: undefined }
					const input = event.target as HTMLInputElement
					input.value = savedValue(field)
				},
			}
		}

		return {
			IconAdd,
			IconClose,
			addButton,
			addRow,
			changeCondition,
			changeKind,
			conditionLabels,
			conditionOptions,
			fieldState,
			fieldValue,
			kindLabels,
			kindOptions,
			removeRow,
			rootElement,
			rowErrors,
			rows,
			saveField,
			selectedConditions,
			selectedKinds,
			t,
			textField,
			unusedKinds,
		}
	},
})
</script>

<style lang="scss" scoped>
.answer-restrictions {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-block-start: calc(var(--default-grid-baseline) * 3);
	margin-inline-start: -12px;
	width: calc(100% - var(--default-clickable-area));
	min-width: 0;
	padding: 0;
	border: none;

	&__legend {
		padding-inline-start: 12px;
		margin-block-end: var(--default-grid-baseline);
		color: var(--color-text-maxcontrast);
		font-weight: bold;
	}

	&__row,
	&__controls {
		display: flex;
		align-items: flex-start;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__controls {
		flex: 1 1 auto;
		flex-wrap: wrap;
		min-width: 0;
	}

	& &__select {
		width: 260px;
		min-width: 0;
		max-width: 100%;
		margin: 0;

		&.v-select.vs--single:has(.vs__clear) :deep(.vs__selected) {
			padding-inline-end: calc(
				var(--default-clickable-area) + var(--default-grid-baseline)
			);
		}
	}

	&__controls > :deep(.input-field) {
		width: 160px;
		min-width: 0;
		max-width: 100%;
		flex: 0 1 auto;
	}

	&__row--text &__controls > :deep(.input-field) {
		width: 240px;
	}

	&__selected {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	&__error {
		color: var(--color-text-error, var(--color-error));
	}
}
</style>
