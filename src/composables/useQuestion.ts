/*!
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { PropType, Ref } from 'vue'
import type { AnswerTypeConfig } from '../models/AnswerTypes.ts'
import type {
	FormsMedia,
	FormsOption,
	FormsQuestion,
	FormsQuestionExtraSettings,
	MaxStringLengths,
} from '../types/Entities.d.ts'
import type { Jumps } from './useJumps.ts'

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { emit as emitEvent } from '@nextcloud/event-bus'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import debounce from 'debounce'
import { computed, inject, nextTick, onDeactivated, ref, watch } from 'vue'
import { INPUT_DEBOUNCE_MS } from '../models/Constants.ts'
import { getRefusal } from '../utils/getRefusal.ts'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'
import { getIdPrefix } from '../utils/Sections.ts'
import { suggestTechnicalName, technicalNameError } from '../utils/TechnicalName.ts'
import { useJumps } from './useJumps.ts'
import { READ_ONLY_ANSWERS_KEY } from './useReadOnlyAnswers.ts'

export const QUESTION_EMITS = [
	'update:text',
	'update:description',
	'update:isRequired',
	'update:extraSettings',
	'update:name',
	'update:values',
	'delete',
	'clone',
	'copyTo',
	'moveDown',
	'moveUp',
	'moveSection',
]

export const QUESTION_PROPS = {
	id: {
		type: Number,
		required: true,
	},
	formId: {
		type: Number,
		default: null,
	},
	text: {
		type: String,
		required: true,
	},
	description: {
		type: String,
		required: true,
	},
	isRequired: {
		type: Boolean,
		required: true,
	},
	index: {
		type: Number,
		required: true,
	},
	headingLevel: {
		type: Number,
		default: 3,
	},
	name: {
		type: String,
		default: '',
	},
	/**
	 * Technical names of the other questions of the form
	 */
	otherQuestionNames: {
		type: Array as PropType<string[]>,
		default: () => [],
	},
	values: {
		type: [Array, Object] as PropType<unknown[] | Record<string, unknown>>,
		default() {
			return []
		},
	},
	options: {
		type: Array as () => FormsOption[],
		required: true,
	},
	order: {
		type: Number,
		default: -1,
	},
	type: {
		type: String,
		default: null,
	},
	answerType: {
		type: Object as PropType<AnswerTypeConfig>,
		required: true,
	},
	readOnly: {
		type: Boolean,
		default: false,
	},
	maxStringLengths: {
		type: Object as PropType<MaxStringLengths>,
		required: true,
	},
	extraSettings: {
		default: (): FormsQuestionExtraSettings => {
			return {}
		},
	},
	accept: {
		type: Array,
		default() {
			return []
		},
	},
	canMoveUp: {
		type: Boolean,
		default: false,
	},
	canMoveDown: {
		type: Boolean,
		default: false,
	},
	/**
	 * Error shown instead of the error of the last validation, `null` for none
	 */
	answerError: {
		type: String,
		default: null,
	},
	/**
	 * Whether respondents see the answer but cannot change it
	 */
	fixedAnswer: {
		type: Boolean,
		default: false,
	},
} as const

const questionRequests = new Map<number, Promise<unknown>>()

/**
 * Send a request once the earlier requests of the questions have finished; later requests of these questions wait for it.
 *
 * @param questionIds the ids of the questions the request changes
 * @param request sends the request
 */
export function queueQuestionRequest<T>(
	questionIds: number[],
	request: () => Promise<T>,
): Promise<T> {
	const result = Promise.allSettled(
		questionIds.map((id) => questionRequests.get(id)),
	).then(request)
	const done = result.catch(() => undefined)
	questionIds.forEach((id) => {
		questionRequests.set(id, done)
		done.then(() => {
			if (questionRequests.get(id) === done) {
				questionRequests.delete(id)
			}
		})
	})
	return result
}

interface RootElementLike {
	$el?: HTMLElement
}

interface UseQuestionOptions {
	emit: (event: string, ...args: unknown[]) => void
	infoMessage?: Ref<string | null>
	rootElement?: Ref<RootElementLike | HTMLElement | null>
}

interface QuestionPropsLike {
	id: number
	formId: number | null
	index: number
	headingLevel: number
	text: string
	description: string
	isRequired: boolean
	readOnly: boolean
	name: string
	otherQuestionNames: string[]
	type: string | null
	maxStringLengths: MaxStringLengths
	canMoveUp: boolean
	canMoveDown: boolean
	extraSettings: Record<string, unknown>
	options: FormsOption[]
	answerError?: string | null
	fixedAnswer?: boolean
	[key: string]: unknown
}

interface QuestionForwardedProps {
	index: number
	headingLevel: number
	text: string
	description: string
	isRequired: boolean
	readOnly: boolean
	maxStringLengths: MaxStringLengths
	name: string
	nameError: string
	suggestedName: string
	type: string | null
	canMoveUp: boolean
	canMoveDown: boolean
	jumps: Jumps
	media: FormsMedia | null
	hidden: boolean
	fixedAnswer: boolean
	readOnlyLinks: number
}

/**
 * Shared question helpers previously provided via QuestionMixin.
 *
 * @param props Question component props used by shared question logic.
 * @param options Emits bridge for forwarding events to parent components.
 */
export function useQuestion(props: QuestionPropsLike, options: UseQuestionOptions) {
	const validationError = ref<string | null>(null)
	const errorMessage = computed<string | null>({
		get: () => props.answerError ?? validationError.value,
		set: (message) => {
			validationError.value = message
		},
	})
	watch(
		() => props.answerError,
		(current, previous) => {
			if (previous && !current) {
				validationError.value = null
			}
		},
	)
	onDeactivated(() => {
		errorMessage.value = null
	})

	let pendingExtraSettings: Record<string, unknown> = {}
	const saveExtraSettings = debounce(function () {
		const newExtraSettings = { ...props.extraSettings, ...pendingExtraSettings }
		pendingExtraSettings = {}
		saveQuestionProperty('extraSettings', newExtraSettings)
	}, INPUT_DEBOUNCE_MS)

	/**
	 * Show changed extra settings at once and save them; changes within the debounce time are saved together
	 *
	 * @param newSettings the changed extra settings
	 */
	const onExtraSettingsChange = (newSettings: Record<string, unknown>): void => {
		pendingExtraSettings = { ...pendingExtraSettings, ...newSettings }
		options.emit('update:extraSettings', {
			...props.extraSettings,
			...pendingExtraSettings,
		})
		saveExtraSettings()
	}

	const jumps = useJumps(props, (newSettings: Record<string, unknown>): void => {
		onExtraSettingsChange(newSettings)
		saveExtraSettings.flush()
	})

	const readOnlyAnswers = inject(READ_ONLY_ANSWERS_KEY, null)

	const media = computed(
		() => (props.extraSettings?.media as FormsMedia | undefined) ?? null,
	)

	const questionProps = computed<QuestionForwardedProps>(() => ({
		index: props.index,
		headingLevel: props.headingLevel,
		text: props.text,
		description: props.description,
		isRequired: props.isRequired,
		readOnly: props.readOnly,
		maxStringLengths: props.maxStringLengths,
		name: props.name,
		nameError: technicalNameError(props.name, props.otherQuestionNames),
		suggestedName: suggestTechnicalName(props.text, props.otherQuestionNames),
		type: props.type,
		canMoveUp: props.canMoveUp,
		canMoveDown: props.canMoveDown,
		jumps,
		media: media.value,
		hidden: props.extraSettings?.hidden === true,
		fixedAnswer: props.fixedAnswer === true,
		readOnlyLinks: readOnlyAnswers?.countLinks(props.id) ?? 0,
	}))

	const optionNames = computed(() =>
		props.options.flatMap((option) => (option.name ? [option.name] : [])),
	)

	const idPrefix = computed(() => getIdPrefix(props.type, props.index))

	const titleId = computed(() => idPrefix.value + '_title')

	const descriptionId = computed(() => idPrefix.value + '_desc')

	const hasError = computed(() => {
		return !!errorMessage.value
	})

	const hasInfo = computed(() => {
		return !!options.infoMessage?.value
	})

	const errorId = computed(() => `${idPrefix.value}_error`)

	const infoId = computed(() => `${idPrefix.value}_info`)

	const describedBy = computed(
		() =>
			[
				props.readOnly && props.description ? descriptionId.value : '',
				props.readOnly && media.value?.url && media.value.alt
					? 'q' + props.index + '_media'
					: '',
				hasInfo.value && !hasError.value ? infoId.value : '',
				hasError.value ? errorId.value : '',
			]
				.filter(Boolean)
				.join(' ') || undefined,
	)

	const onTitleChange = debounce(function (text: string) {
		options.emit('update:text', text)
		saveQuestionProperty('text', text)
	}, INPUT_DEBOUNCE_MS)

	const onDescriptionChange = debounce(function (description: string) {
		options.emit('update:description', description)
		saveQuestionProperty('description', description)
	}, INPUT_DEBOUNCE_MS)

	const onRequiredChange = debounce(function (isRequiredValue: boolean) {
		options.emit('update:isRequired', isRequiredValue)
		saveQuestionProperty('isRequired', isRequiredValue)
	}, INPUT_DEBOUNCE_MS)

	const onNameChange = debounce(function (name: string) {
		options.emit('update:name', name)
		if (!technicalNameError(name, props.otherQuestionNames)) {
			saveQuestionProperty('name', name)
		}
	}, INPUT_DEBOUNCE_MS)

	const onShuffleOptionsChange = (shuffle: boolean): void => {
		onExtraSettingsChange({ shuffleOptions: shuffle })
	}

	const onValuesChange = (
		values:
			| string
			| number
			| boolean
			| Array<string | number | boolean | Record<string, unknown>>
			| Record<string, unknown>
			| null
			| unknown,
	): void => {
		options.emit('update:values', values)
	}

	const onDelete = (): void => {
		options.emit('delete')
	}

	const onClone = (): void => {
		options.emit('clone')
	}

	const focus = (): void => {
		const raw = options.rootElement?.value
		const element = (raw && '$el' in raw ? raw.$el : raw) as
			HTMLElement | null | undefined
		element?.scrollIntoView({ behavior: 'smooth' })
		nextTick(() => {
			const title = element?.querySelector(
				'.question__header__title__text__input',
			) as HTMLInputElement | null
			if (title) {
				title.focus()
			}
		})
	}

	const queuedValues = new Map<string, unknown>()
	const savingKeys = new Set<string>()

	/**
	 * Persist a single question field to the backend once its earlier change and the earlier requests of the question are done; of the values queued meanwhile only the latest is saved.
	 *
	 * @param key Question property name.
	 * @param value Question property value.
	 */
	async function saveQuestionProperty(key: string, value: unknown): Promise<void> {
		queuedValues.set(key, value)
		if (savingKeys.has(key)) {
			return
		}
		savingKeys.add(key)
		try {
			while (queuedValues.has(key)) {
				const queuedValue = queuedValues.get(key)
				queuedValues.delete(key)
				await queueQuestionRequest([props.id], () =>
					patchQuestionProperty(key, queuedValue),
				)
			}
		} finally {
			savingKeys.delete(key)
		}
	}

	/**
	 * Persist a single question field to the backend.
	 * Extra settings the server adjusted replace the local ones, unless these changed in the meantime.
	 *
	 * @param key Question property name.
	 * @param value Question property value.
	 */
	async function patchQuestionProperty(
		key: string,
		value:
			| string
			| number
			| boolean
			| Array<unknown>
			| Record<string, unknown>
			| null
			| unknown,
	): Promise<void> {
		const url = generateOcsUrl(
			'apps/forms/api/v3/forms/{id}/questions/{questionId}',
			{
				id: props.formId,
				questionId: props.id,
			},
		)
		try {
			const response = await axios.patch(url, {
				keyValuePairs: {
					[key]: value,
				},
			})
			emitEvent('forms:last-updated:set', props.formId)
			if (key === 'text' || key === 'extraSettings') {
				void readOnlyAnswers?.onQuestionSaved(props.id)
			}
			if (response.headers['x-forms-adjusted']) {
				const question = await axios
					.get(url)
					.then((reply) => OcsResponse2Data<FormsQuestion>(reply))
					.catch((error) => {
						logger.error('Error while loading the adjusted question', {
							error,
						})
						return null
					})
				if (
					question
					&& !queuedValues.has('extraSettings')
					&& Object.keys(pendingExtraSettings).length === 0
				) {
					options.emit('update:extraSettings', question.extraSettings)
				}
			}
		} catch (error) {
			logger.error('Error while saving question', { error })
			showError(getRefusal(error) ?? t('forms', 'Error while saving question'))
		}
	}

	const commonListeners = computed(() => {
		return {
			clone: onClone,
			copyTo: () => options.emit('copyTo'),
			delete: onDelete,
			'update:text': onTitleChange,
			'update:description': onDescriptionChange,
			'update:isRequired': onRequiredChange,
			'update:name': onNameChange,
			'update:media': (media: FormsMedia | null) =>
				onExtraSettingsChange({ media }),
			'update:hidden': (hidden: boolean) => onExtraSettingsChange({ hidden }),
			moveDown: (...args: unknown[]) => options.emit('moveDown', ...args),
			moveUp: (...args: unknown[]) => options.emit('moveUp', ...args),
			moveSection: () => options.emit('moveSection'),
		}
	})

	return {
		errorMessage,
		jumps,
		optionNames,
		questionProps,
		titleId,
		descriptionId,
		hasError,
		hasInfo,
		errorId,
		infoId,
		describedBy,
		commonListeners,
		onTitleChange,
		onDescriptionChange,
		onRequiredChange,
		onExtraSettingsChange,
		saveExtraSettings,
		onNameChange,
		onShuffleOptionsChange,
		onValuesChange,
		onDelete,
		onClone,
		focus,
		saveQuestionProperty,
	}
}
