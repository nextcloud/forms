<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcAppContent
		:class="{ 'app-content--public': publicView && !summaryUrl }"
		:pageHeading="t('forms', 'Submit form')">
		<TopBar
			v-if="!publicView"
			:archived="isArchived"
			:locked="isFormLocked"
			:permissions="form?.permissions"
			:sidebarOpened="sidebarOpened"
			:submissionCount="form?.submissionCount"
			@shareForm="onShareForm" />
		<PublicTopBar
			v-if="publicView && summaryUrl"
			active="form"
			:summaryUrl="summaryUrl"
			:showsResponses="showsResponses" />

		<template v-if="!isLoadingForm">
			<!-- Forms title & description-->
			<header>
				<FormHeaderImage
					v-if="form.headerImage"
					:key="form.id"
					:headerImage="form.headerImage"
					readOnly />
				<h2 ref="title" class="form-title" dir="auto" tabindex="-1">
					{{ formTitle }}
				</h2>
				<NcRichText
					v-if="!loading && !success && !!form.description"
					class="form-desc"
					dir="auto"
					:text="form.description"
					useExtendedMarkdown />
				<!-- Show expiration message-->
				<p v-if="form.expires && form.showExpiration" class="info-message">
					{{ expirationMessage }}
				</p>
				<!-- Generate form information message-->
				<p v-if="infoMessage && !isPrefillMode" class="info-message">
					{{ infoMessage }}
				</p>
				<NcNoteCard
					v-if="isPrefillMode"
					class="prefill-note"
					type="info"
					:heading="t('forms', 'Get pre-filled link')">
					<p>
						{{
							t(
								'forms',
								'Fill in the answers the link should contain and copy the link. Nothing is submitted, and people can change the answers. Everyone who gets the link can read them.',
							)
						}}
					</p>
					<p v-if="prefillShare && canChangeReadOnly">
						{{
							t(
								'forms',
								'Answers you make read-only are stored with the link, and people cannot change them. You can change them later without sending a new link.',
							)
						}}
					</p>
					<p v-if="!prefillShareId">
						{{
							t(
								'forms',
								'The internal link only fills in the answers for people who are already logged in.',
							)
						}}
					</p>
					<p v-if="hasQuestionsWithoutPrefill">
						{{
							t(
								'forms',
								'File uploads and date polls cannot be pre-filled and are not shown.',
							)
						}}
					</p>
				</NcNoteCard>
			</header>

			<!-- Screen-reader-only live region for submission success announcement -->
			<div class="hidden-visually" aria-live="polite">
				{{ successAnnouncement }}
			</div>
			<div class="hidden-visually" aria-live="polite">
				{{ jumpAnnouncement }}
			</div>

			<NcEmptyContent
				v-if="loading"
				class="forms-emptycontent"
				:name="t('forms', 'Submitting form …')">
				<template #icon>
					<NcLoadingIcon :size="64" />
				</template>
			</NcEmptyContent>
			<NcEmptyContent
				v-else-if="
					!isPrefillMode
					&& (success
						|| (!form.canSubmit
							&& !isMaxSubmissionsReached
							&& !submissionId))
				"
				class="forms-emptycontent"
				:name="
					form.submissionMessage
						? ''
						: t('forms', 'Thank you for completing the form!')
				"
				:description="form.submissionMessage ?? undefined">
				<template #icon>
					<NcIconSvgWrapper :svg="IconCheckSvg" :size="64" />
				</template>
				<template v-if="showSubmissionMessage" #description>
					<NcRichText
						class="submission-message"
						dir="auto"
						:text="form.submissionMessage ?? ''"
						useExtendedMarkdown />
				</template>
			</NcEmptyContent>
			<NcEmptyContent
				v-else-if="
					!isPrefillMode && isMaxSubmissionsReached && !submissionId
				"
				class="forms-emptycontent"
				:name="t('forms', 'Limit reached')"
				:description="
					t(
						'forms',
						'This form has reached the maximum number of responses',
					)
				">
				<template #icon>
					<NcIconSvgWrapper :svg="IconCheckSvg" :size="64" />
				</template>
				<template v-if="summaryUrl" #action>
					<SeeResultsButton :href="summaryUrl" />
				</template>
			</NcEmptyContent>
			<NcEmptyContent
				v-else-if="!isPrefillMode && isExpired"
				class="forms-emptycontent"
				:name="t('forms', 'Form expired')"
				:description="
					t(
						'forms',
						'This form has expired and is no longer taking responses',
					)
				">
				<template #icon>
					<NcIconSvgWrapper :svg="IconCheckSvg" :size="64" />
				</template>
				<template v-if="summaryUrl" #action>
					<SeeResultsButton :href="summaryUrl" />
				</template>
			</NcEmptyContent>
			<NcEmptyContent
				v-else-if="!isPrefillMode && (isClosed || isArchived)"
				class="forms-emptycontent"
				:name="t('forms', 'Form closed')"
				:description="
					t(
						'forms',
						'This form was closed and is no longer taking responses',
					)
				">
				<template #icon>
					<NcIconSvgWrapper :svg="IconCheckSvg" :size="64" />
				</template>
				<template v-if="summaryUrl" #action>
					<SeeResultsButton :href="summaryUrl" />
				</template>
			</NcEmptyContent>
			<NcEmptyContent
				v-else-if="!isPrefillMode && isNotYetOpen"
				class="forms-emptycontent"
				:name="t('forms', 'Form not yet open')"
				:description="openingMessage">
				<template #icon>
					<NcIconSvgWrapper :svg="IconScheduleSvg" :size="64" />
				</template>
			</NcEmptyContent>

			<NcEmptyContent
				v-else-if="needsPersonalLink"
				class="forms-emptycontent"
				:name="t('forms', 'This form needs a personal link')"
				:description="
					t(
						'forms',
						'The link you used does not have all the information the form needs. Open the link you received again, or ask the person who sent it to you for a new one.',
					)
				">
				<template #icon>
					<NcIconSvgWrapper :svg="IconLinkSvg" :size="64" />
				</template>
			</NcEmptyContent>

			<!-- Questions list -->
			<form
				v-else
				ref="formElement"
				:novalidate="isPrefillMode"
				@invalid.capture="onInvalid"
				@keydown.enter="onKeydownEnter"
				@submit.prevent="onSubmit">
				<ul>
					<KeepAlive v-for="question in validQuestions" :key="question.id">
						<component
							:is="getComponent(question)"
							v-if="
								pageQuestionIds.has(question.id)
								&& !isEmptySection(question)
							"
							:key="isFixed(question) ? 'fixed' : 'editable'"
							ref="questionRefs"
							v-bind="question"
							:isRequired="
								question.isRequired
								|| answersToChooseAgain.has(question.id)
							"
							:answerError="getAnswerError(question)"
							:fixedAnswer="isFixed(question)"
							readOnly
							:answerType="answerTypes[question.type]"
							:index="shownNumbers.get(question.id)"
							:headingLevel="
								questionIdsInSection.has(question.id) ? 4 : 3
							"
							:maxStringLengths="maxStringLengths"
							:values="answers[question.id]"
							@update:values="
								(values: AnswerValue) => onUpdate(question, values)
							">
							<template v-if="canBeReadOnly(question)" #insert>
								<NcCheckboxRadioSwitch
									class="read-only-switch"
									type="switch"
									:modelValue="readOnlyIds.has(question.id)"
									:disabled="
										!readOnlyIds.has(question.id)
										&& !validAnswerIds.has(question.id)
									"
									:aria-describedby="
										readOnlyIds.has(question.id)
										|| validAnswerIds.has(question.id)
											? undefined
											: `read-only-hint-${question.id}`
									"
									:aria-label="
										t(
											'forms',
											'Read-only: {question}',
											{ question: question.text },
											{ escape: false, sanitize: false },
										)
									"
									@update:modelValue="
										(readOnly: boolean) =>
											setReadOnly(question, readOnly)
									">
									<!-- TRANSLATORS Setting of an answer on a link: people who use the link cannot change it -->
									{{ t('forms', 'Read-only') }}
								</NcCheckboxRadioSwitch>
								<p
									v-if="
										!readOnlyIds.has(question.id)
										&& !validAnswerIds.has(question.id)
									"
									:id="`read-only-hint-${question.id}`"
									class="read-only-hint">
									{{ t('forms', 'Enter a valid answer first') }}
								</p>
							</template>
						</component>
					</KeepAlive>
				</ul>
				<div class="form-buttons">
					<div v-if="showProgress" class="form-progress">
						<span :id="progressLabelId">
							{{
								t('forms', 'Page {current} of {total}', {
									current: pageIndex + 1,
									total: pages.length,
								})
							}}
						</span>
						<NcProgressBar
							class="form-progress__bar"
							:ariaLabelledby="progressLabelId"
							:value="
								Math.round(((pageIndex + 1) / pages.length) * 100)
							" />
					</div>
					<NcButton
						alignment="center-reverse"
						class="submit-button"
						:disabled="!hasAnswers"
						type="reset"
						variant="tertiary-no-background"
						@click.prevent="showClearFormDialog = true">
						<template #icon>
							<NcIconSvgWrapper :svg="IconRefreshSvg" />
						</template>
						{{ t('forms', 'Clear form') }}
					</NcButton>
					<NcButton
						v-if="pageIndex > 0"
						class="submit-button back-button"
						type="button"
						@click="goToPage(pageIndex - 1)">
						<template #icon>
							<NcIconSvgWrapper directional :svg="IconArrowBackSvg" />
						</template>
						{{ t('forms', 'Back') }}
					</NcButton>
					<template v-if="isPrefillMode">
						<NcButton
							v-if="!isLastPage"
							class="submit-button"
							type="button"
							@click="goToPage(pageIndex + 1)">
							<template #icon>
								<NcIconSvgWrapper
									directional
									:svg="IconArrowForwardSvg" />
							</template>
							{{ t('forms', 'Next') }}
						</NcButton>
						<NcButton
							class="submit-button"
							aria-keyshortcuts="Control+Enter Meta+Enter"
							:aria-disabled="isSavingReadOnly ? 'true' : undefined"
							type="submit"
							variant="primary">
							<template #icon>
								<NcLoadingIcon
									v-if="isSavingReadOnly"
									:name="t('forms', 'Saving …')" />
								<NcIconSvgWrapper v-else :svg="IconCopyAllSvg" />
							</template>
							{{ t('forms', 'Copy pre-filled link') }}
						</NcButton>
					</template>
					<NcButton
						v-else
						alignment="center-reverse"
						class="submit-button"
						aria-keyshortcuts="Control+Enter Meta+Enter"
						:disabled="loading"
						type="submit"
						variant="primary">
						<template #icon>
							<NcIconSvgWrapper
								:directional="!isLastPage"
								:svg="
									isLastPage ? IconSendSvg : IconArrowForwardSvg
								" />
						</template>
						{{ isLastPage ? t('forms', 'Submit') : t('forms', 'Next') }}
					</NcButton>
				</div>
			</form>

			<!-- Confirmation dialog if form is empty submitted -->
			<NcDialog
				v-model:open="showConfirmEmptyModal"
				:name="t('forms', 'Confirm submit')"
				:message="
					t('forms', 'Are you sure you want to submit an empty form?')
				"
				:buttons="confirmEmptyModalButtons" />
			<!-- Confirmation dialog if form is left unsubmitted -->
			<NcDialog
				v-model:open="showConfirmLeaveDialog"
				:name="t('forms', 'Leave form')"
				:message="
					t(
						'forms',
						'You have unsaved changes! Do you still want to leave?',
					)
				"
				:buttons="confirmLeaveFormButtons"
				noClose
				:closeOnClickOutside="false" />
			<!-- Whether changed read-only answers go to a new link -->
			<NcDialog
				v-model:open="showReadOnlyDialog"
				:name="t('forms', 'Change read-only answers')"
				:message="
					t(
						'forms',
						'This link already has read-only answers. If you change them, they change for everyone who already has the link.',
					)
				"
				:buttons="readOnlyDialogButtons" />
			<!-- Confirmation dialog for clear form -->
			<NcDialog
				v-model:open="showClearFormDialog"
				:name="t('forms', 'Clear form')"
				:message="t('forms', 'Do you want to clear all answers?')"
				:buttons="confirmClearFormButtons"
				noClose
				:closeOnClickOutside="false" />
			<!-- Confirmation dialog if form was changed -->
			<NcDialog
				v-model:open="showClearFormDueToChangeDialog"
				:name="t('forms', 'Clear form')"
				:buttons="confirmClearFormButtons"
				noClose
				:closeOnClickOutside="false">
				<p>
					{{ t('forms', 'The form has changed since your last visit.') }}
				</p>
				<p v-if="hasAnswersToDeletedQuestions">
					{{
						t(
							'forms',
							'Your answers to questions that no longer exist were removed.',
						)
					}}
				</p>
				<template v-if="questionsWithRemovedAnswers.length > 0">
					<p>
						{{
							t(
								'forms',
								'Some of your answers are no longer offered and were removed from these questions:',
							)
						}}
					</p>
					<ul class="changed-questions">
						<li
							v-for="question in questionsWithRemovedAnswers"
							:key="question.id"
							dir="auto">
							{{ question.text }}
						</li>
					</ul>
				</template>
				<p>{{ t('forms', 'Do you want to clear all answers?') }}</p>
			</NcDialog>
		</template>

		<!-- Form is loading, shown until the content above is rendered -->
		<FormLoadingContent
			v-if="isLoadingForm"
			:title="form.title"
			:questionCount="form.questions?.length"
			:failed="hasLoadingFailed"
			@retry="onRetry" />
	</NcAppContent>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import type {
	FormsForm,
	FormsOption,
	FormsQuestion,
	GridQuestionValues,
} from '../types/Entities.d.ts'
import type { AnswersMap, AnswerValue } from '../utils/Answers.ts'

import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { emit as emitEvent } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { getLanguage, n, t } from '@nextcloud/l10n'
import moment from '@nextcloud/moment'
import { generateOcsUrl } from '@nextcloud/router'
import { useIsMobile } from '@nextcloud/vue'
import debounce from 'debounce'
import {
	computed,
	inject,
	nextTick,
	onBeforeMount,
	onMounted,
	onUnmounted,
	ref,
	useId,
	watch,
} from 'vue'
import { defineComponent } from 'vue'
import {
	onBeforeRouteLeave,
	onBeforeRouteUpdate,
	routeLocationKey,
} from 'vue-router'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar'
import NcRichText from '@nextcloud/vue/components/NcRichText'
import FormHeaderImage from '../components/FormHeaderImage.vue'
import FormLoadingContent from '../components/FormLoadingContent.vue'
import PublicTopBar from '../components/PublicTopBar.vue'
import Question from '../components/Questions/Question.vue'
import QuestionFixedField from '../components/Questions/QuestionFixedField.vue'
import QuestionLong from '../components/Questions/QuestionLong.vue'
import QuestionMultiple from '../components/Questions/QuestionMultiple.vue'
import QuestionShort from '../components/Questions/QuestionShort.vue'
import SeeResultsButton from '../components/SeeResultsButton.vue'
import TopBar from '../components/TopBar.vue'
import IconArrowBack from '../../img/symbols/arrow_back.svg?raw'
import IconArrowForward from '../../img/symbols/arrow_forward.svg?raw'
import IconCancel from '../../img/symbols/block.svg?raw'
import IconCheck from '../../img/symbols/check.svg?raw'
import IconCopyAll from '../../img/symbols/copy_all.svg?raw'
import IconLink from '../../img/symbols/link.svg?raw'
import IconRefresh from '../../img/symbols/refresh.svg?raw'
import IconSchedule from '../../img/symbols/schedule.svg?raw'
import IconSend from '../../img/symbols/send.svg?raw'
import { usePrefilledLink } from '../composables/usePrefilledLink.ts'
import { useViewForm } from '../composables/useViewForm.ts'
import answerTypes from '../models/AnswerTypes.ts'
import {
	FormState,
	OptionType,
	QUESTION_EXTRASETTINGS_OTHER_PREFIX,
} from '../models/Constants.ts'
import { PERMISSION_TYPES } from '../models/Permissions.ts'
import { hasValues, toTextValues } from '../utils/Answers.ts'
import { formatDatePollError, parseDatePollVotes } from '../utils/DatePoll.ts'
import { formatList, getJumps, getVisibleQuestions } from '../utils/Jumps.ts'
import logger from '../utils/Logger.ts'
import OcsResponse2Data from '../utils/OcsResponse2Data.ts'
import {
	getPrefilledAnswers,
	hasPrefillParams,
	isHidden,
	isPrefillable,
	isPrefillableAnswer,
	isWithinLimits,
	withoutHiddenQuestions,
} from '../utils/PrefilledLink.ts'
import { relativeDate } from '../utils/RelativeDate.ts'
import {
	getNumbers,
	getPages,
	getQuestionIdsInSections,
	isEmptySection,
	QUESTION_TYPE_SECTION,
} from '../utils/Sections.ts'
import SetWindowTitle from '../utils/SetWindowTitle.ts'
import {
	getShuffleSeed,
	removeShuffleSeed,
	seededRandom,
	shuffleQuestions,
} from '../utils/Shuffle.ts'

const formsAppName = 'forms'

/**
 * The question types whose read-only answer is shown in a single field instead of their own controls
 */
const SINGLE_FIELD_TYPES = [
	'short',
	'long',
	'dropdown',
	'date',
	'datetime',
	'time',
	'color',
]

/**
 * Whether a question has jumps per answer
 *
 * @param question the question
 */
function hasJumpsPerAnswer(question: FormsQuestion): boolean {
	return getJumps(question.extraSettings).length > 0
}

interface StoredAnswerState {
	value: AnswerValue
	type: string
}

interface StoredAnswersMap {
	[key: string]: StoredAnswerState
}

interface SubmitQuestion extends FormsQuestion {
	options?: FormsOption[]
	extraSettings?: Record<string, unknown> & {
		allowOtherAnswer?: boolean
	}
	isRequired?: boolean
}

interface LoadedSubmissionAnswer {
	id: number
	questionId: number | string
	text: string
}

interface LoadedSubmissionResponse {
	answers: LoadedSubmissionAnswer[]
}

interface QuestionComponentRef {
	id: number
	validate: () => Promise<boolean>
	applySubmissionError?: (message: string) => boolean
}

interface DialogButton {
	label: string
	icon?: string
	variant?:
		| 'primary'
		| 'secondary'
		| 'tertiary'
		| 'tertiary-no-background'
		| 'tertiary-on-primary'
		| 'error'
		| 'warning'
		| 'success'
	callback: () => void
}

export default defineComponent({
	// eslint-disable-next-line vue/multi-word-component-names
	name: 'Submit',

	components: {
		NcAppContent,
		NcButton,
		NcCheckboxRadioSwitch,
		NcDialog,
		NcEmptyContent,
		NcLoadingIcon,
		NcIconSvgWrapper,
		NcNoteCard,
		NcProgressBar,
		NcRichText,
		FormHeaderImage,
		FormLoadingContent,
		PublicTopBar,
		SeeResultsButton,
		Question,
		QuestionLong,
		QuestionShort,
		QuestionMultiple,
		TopBar,
	},

	props: {
		isLoggedIn: {
			type: Boolean,
			required: false,
			default: false,
		},

		shareHash: {
			type: String,
			default: '',
		},

		hash: {
			type: String,
			default: '',
		},

		form: {
			type: Object,
			required: true,
		},

		publicView: {
			type: Boolean,
			default: false,
		},

		formPreloaded: {
			type: Boolean,
			default: false,
		},

		sidebarOpened: {
			type: Boolean,
			required: true,
		},

		showsResponses: {
			type: Boolean,
			default: false,
		},

		summaryUrl: {
			type: String,
			default: '',
		},

		/**
		 * The answers of the public link respondents cannot change, by question id
		 */
		readOnlyAnswers: {
			type: Object as PropType<Record<number, AnswerValue>>,
			default: () => ({}),
		},
	},

	emits: [
		'update:form',
		'update:sidebarOpened',
		'open-sharing',
		'formPreloadConsumed',
	],

	setup(props, { emit }) {
		// Public submit app has no vue-router; inject returns null there.
		const route = inject(routeLocationKey, null)
		const title = ref<HTMLElement | null>(null)
		const isMobile = useIsMobile()
		const formElement = ref<HTMLFormElement | null>(null)
		const questionRefs = ref<
			QuestionComponentRef[] | QuestionComponentRef | null
		>(null)
		const viewForm = useViewForm({
			form: () => props.form,
			emit,
		})

		const answers = ref<AnswersMap>({})
		const {
			isPrefillMode,
			prefillShareId,
			prefillShare,
			canChangeReadOnly,
			readOnlyIds,
			idsToCorrect,
			showReadOnlyDialog,
			readOnlyDialogButtons,
			isSavingReadOnly,
			hasUnsavedReadOnly,
			canBeReadOnly,
			setReadOnly,
			loadReadOnlyAnswers,
			resetReadOnlyAnswers,
			copyPrefilledLink,
		} = usePrefilledLink({
			answers,
			isFormLocked: viewForm.isFormLocked,
			getForm: () => props.form as FormsForm,
			getLinkContent,
			toOfferedAnswers,
			goToPageOf,
			validateQuestion: validateQuestions,
			updateForm: (form) => emit('update:form', form),
		})
		const loading = ref(false)
		const success = ref(false)
		const successAnnouncement = ref('')
		const submitForm = ref(false)
		const showConfirmEmptyModal = ref(false)
		const showConfirmLeaveDialog = ref(false)
		const showClearFormDialog = ref(false)
		const showClearFormDueToChangeDialog = ref(false)
		const maxStringLengths = loadState(
			formsAppName,
			'maxStringLengths',
		) as Record<string, number>

		/**
		 * Whether the form was opened without the answer of a required hidden question
		 */
		const needsPersonalLink = ref(false)
		/**
		 * The hidden questions shown while editing a response, as it lacks their required answer
		 */
		const hiddenIdsToAnswer = ref<Set<number>>(new Set())
		const removedAnswerQuestionIds = ref<number[]>([])
		const hasAnswersToDeletedQuestions = ref(false)
		const answersToChooseAgain = ref<Set<number>>(new Set())
		const confirmButtonCallback = ref<(val: boolean) => void>(() => {})

		const shuffleSeedKey = computed(
			() =>
				`nextcloud_forms_${props.publicView ? props.shareHash : props.hash}`,
		)
		const shuffleSeed = ref<number | null>(null)
		const orderedQuestions = computed<FormsQuestion[]>(() => {
			const questions = props.form.questions ?? []
			return props.form.shuffleQuestions
				&& !isPrefillMode.value
				&& shuffleSeed.value !== null
				? shuffleQuestions(questions, seededRandom(shuffleSeed.value))
				: questions
		})

		/**
		 * Take the respondent's seed of the question order from the browser, or draw one, while the form shuffles its questions
		 */
		function loadShuffleSeed(): void {
			shuffleSeed.value = props.form.shuffleQuestions
				? getShuffleSeed(shuffleSeedKey.value, props.isLoggedIn)
				: null
		}

		watch(
			() => [props.form.shuffleQuestions, shuffleSeedKey.value],
			loadShuffleSeed,
			{ immediate: true },
		)

		/**
		 * Draw a new question order for the next response
		 */
		function reshuffle(): void {
			removeShuffleSeed(shuffleSeedKey.value, props.isLoggedIn)
			loadShuffleSeed()
		}

		const validQuestions = computed<SubmitQuestion[]>(() => {
			const questions = orderedQuestions.value.map((question) =>
				hiddenIdsToAnswer.value.has(question.id)
					? {
							...question,
							extraSettings: {
								...question.extraSettings,
								hidden: false,
							},
						}
					: question,
			)
			return questions.filter((question: FormsQuestion) => {
				// All questions must have a valid title, sections may go without
				if (
					question.type !== QUESTION_TYPE_SECTION
					&& question.text?.trim() === ''
				) {
					return false
				}

				if (
					isPrefillMode.value
					&& !answerTypes[question.type].layout
					&& !isPrefillable(question)
				) {
					return false
				}

				// If specific conditions provided, test against them
				const answerType = answerTypes[question.type]
				if (typeof answerType.validate === 'function') {
					return answerType.validate(question)
				}
				return true
			}) as SubmitQuestion[]
		})

		const hasQuestionsWithoutPrefill = computed<boolean>(() =>
			(props.form.questions ?? []).some(
				(question: FormsQuestion) =>
					!answerTypes[question.type].layout && !isPrefillable(question),
			),
		)

		const validQuestionsIds = computed<Set<number>>(() => {
			return new Set(validQuestions.value.map((question) => question.id))
		})

		const visibleQuestionIds = computed<Set<number>>(() => {
			return new Set(
				getVisibleQuestions(
					(props.form.questions ?? []).map((question: FormsQuestion) =>
						validQuestionsIds.value.has(question.id)
						&& (!isHidden(question)
							|| hasValues(answers.value[question.id])
							|| (isPrefillMode.value && question.isRequired))
							? question
							: {
									...question,
									extraSettings: {
										...question.extraSettings,
										goTo: [],
									},
								},
					),
					answers.value,
				).map((question) => question.id),
			)
		})

		const shownQuestions = computed<SubmitQuestion[]>(() => {
			const questions = validQuestions.value.filter(
				(question) =>
					visibleQuestionIds.value.has(question.id)
					|| idsToCorrect.value.has(question.id),
			)
			return isPrefillMode.value
				? questions
				: withoutHiddenQuestions(questions)
		})

		const questionIdsInSection = computed(() =>
			getQuestionIdsInSections(shownQuestions.value),
		)

		const shownNumbers = computed(() => getNumbers(shownQuestions.value))

		const pages = computed<SubmitQuestion[][]>(() =>
			getPages(shownQuestions.value).filter(
				(page) => !page.every(isEmptySection),
			),
		)
		const currentPage = ref(0)
		const pageIndex = computed<number>(() =>
			Math.max(0, Math.min(currentPage.value, pages.value.length - 1)),
		)
		const pageQuestionIds = computed<Set<number>>(
			() =>
				new Set(
					(pages.value[pageIndex.value] ?? []).map(
						(question) => question.id,
					),
				),
		)
		const isLastPage = computed<boolean>(
			() => pageIndex.value >= pages.value.length - 1,
		)
		const showProgress = computed<boolean>(
			() =>
				!!props.form.showProgressBar
				&& getPages(
					isPrefillMode.value
						? validQuestions.value
						: withoutHiddenQuestions(validQuestions.value),
				).filter((page) => !page.every(isEmptySection)).length > 1,
		)
		const progressLabelId = `form-progress-${useId()}`

		const submittedAnswers = computed<AnswersMap>(() => {
			return Object.fromEntries(
				Object.entries(answers.value).filter(([questionId]) =>
					visibleQuestionIds.value.has(Number(questionId)),
				),
			)
		})

		const jumpAnnouncement = ref('')
		let shownBeforeAnnouncement: SubmitQuestion[] | null = null

		/**
		 * The status of the questions added to or skipped from the path, empty without changes; sections do not count
		 *
		 * @param oldQuestions the questions shown before
		 * @param newQuestions the questions shown now
		 */
		function getPathChangeStatus(
			oldQuestions: SubmitQuestion[],
			newQuestions: SubmitQuestion[],
		): string {
			const oldIds = new Set(oldQuestions.map((question) => question.id))
			const newIds = new Set(newQuestions.map((question) => question.id))
			const added = newQuestions.filter(
				(question) =>
					!oldIds.has(question.id)
					&& question.type !== QUESTION_TYPE_SECTION,
			)
			const removed = oldQuestions.filter(
				(question) =>
					!newIds.has(question.id)
					&& question.type !== QUESTION_TYPE_SECTION,
			)
			return formatList(
				[
					added.length > 0
						? n(
								'forms',
								'%n question added',
								'%n questions added',
								added.length,
							)
						: '',
					removed.length > 0
						? n(
								'forms',
								'%n question skipped',
								'%n questions skipped',
								removed.length,
							)
						: '',
				].filter(Boolean),
				getLanguage(),
			)
		}

		const announcePathStatus = debounce((): void => {
			jumpAnnouncement.value = getPathChangeStatus(
				shownBeforeAnnouncement ?? [],
				shownQuestions.value,
			)
			shownBeforeAnnouncement = null
		}, 100)

		/**
		 * Announce the questions answers added to or skipped from the path, once for answers in quick succession
		 *
		 * @param oldQuestions the questions shown before the answer
		 */
		function announcePathChange(oldQuestions: SubmitQuestion[]): void {
			if (
				shownBeforeAnnouncement === null
				&& getPathChangeStatus(oldQuestions, shownQuestions.value) === ''
			) {
				return
			}
			shownBeforeAnnouncement ??= oldQuestions
			jumpAnnouncement.value = ''
			announcePathStatus()
		}

		/**
		 * Stop announcing changes of the path and empty its live region
		 */
		function clearPathAnnouncement(): void {
			announcePathStatus.clear()
			shownBeforeAnnouncement = null
			jumpAnnouncement.value = ''
		}

		const isRequiredUsed = computed<boolean>(() => {
			return (
				shownQuestions.value.some((question) =>
					answersToChooseAgain.value.has(question.id),
				)
				|| validQuestions.value.some(
					(question) =>
						Boolean(question.isRequired)
						&& question.type !== QUESTION_TYPE_SECTION
						&& !isHidden(question),
				)
			)
		})

		/**
		 * Check if form is expired
		 */
		const isExpired = computed<boolean>(() => {
			return props.form.expires > 0 && moment().unix() > props.form.expires
		})

		const isNotYetOpen = computed<boolean>(() => {
			return props.form.opens > moment().unix()
		})

		const isArchived = computed<boolean>(() => {
			return props.form.state === FormState.FormArchived
		})

		const isClosed = computed<boolean>(() => {
			return props.form.state === FormState.FormClosed
		})

		const isMaxSubmissionsReached = computed<boolean>(() => {
			return props.form.isMaxSubmissionsReached === true
		})

		/**
		 * Checks if the current state is active.
		 *
		 * @return - Returns true if active, otherwise false.
		 */
		const isActive = computed<boolean>(() => {
			return (
				!isArchived.value
				&& !isClosed.value
				&& !isExpired.value
				&& !isNotYetOpen.value
			)
		})

		const submissionId = computed<number | null>(() => {
			const rawSubmissionId = route?.params?.submissionId
			const routeSubmissionId = Array.isArray(rawSubmissionId)
				? rawSubmissionId[0]
				: rawSubmissionId
			return routeSubmissionId ? parseInt(String(routeSubmissionId), 10) : null
		})

		const sendsHiddenAnswers = computed<boolean>(() =>
			validQuestions.value.some(
				(question) =>
					isHidden(question)
					&& hasValues(submittedAnswers.value[question.id]),
			),
		)

		const infoMessage = computed<string>(() => {
			let message = ''
			if (props.form.isAnonymous) {
				message += t('forms', 'Responses are anonymous.')
				if (sendsHiddenAnswers.value && !submissionId.value) {
					message +=
						' '
						+ t(
							'forms',
							'The link you used adds information that this form does not show.',
						)
				}
			}
			if (!props.form.isAnonymous && props.isLoggedIn) {
				message += t('forms', 'Responses are connected to your account.')
			}
			if (isRequiredUsed.value) {
				message +=
					' '
					+ t('forms', 'An asterisk (*) indicates mandatory questions.')
			}

			return message
		})

		/**
		 * Whether the custom submission message is shown
		 */
		const showSubmissionMessage = computed<boolean>(
			() =>
				!!props.form.submissionMessage
				&& (success.value || !props.form.canSubmit),
		)

		const expirationMessage = computed<string>(() => {
			if (isExpired.value) {
				return t(
					'forms',
					'Expired {relativeDate}.',
					{ relativeDate: relativeDate(props.form.expires) },
					{ escape: false, sanitize: false },
				)
			}
			return t(
				'forms',
				'Expires {relativeDate}.',
				{ relativeDate: relativeDate(props.form.expires) },
				{ escape: false, sanitize: false },
			)
		})

		const openingMessage = computed<string>(() => {
			const date = moment(props.form.opens, 'X').format('LLL')
			return t(
				'forms',
				'This form will open on {date}',
				{ date },
				{ escape: false, sanitize: false },
			)
		})

		/**
		 * Buttons for the "confirm submit empty form" dialog
		 */
		const confirmEmptyModalButtons = computed<DialogButton[]>(() => {
			return [
				{
					label: t('forms', 'Abort'),
					icon: IconCancel,
					callback: () => {},
				},
				{
					label: t('forms', 'Submit'),
					icon: IconCheck,
					variant: 'primary',
					callback: () => {
						void onConfirmedSubmit()
					},
				},
			]
		})

		/**
		 * Buttons for the "confirm leave unsubmitted form" dialog
		 */
		const confirmLeaveFormButtons = computed<DialogButton[]>(() => {
			return [
				{
					label: t('forms', 'Abort'),
					icon: IconCancel,
					callback: () => confirmButtonCallback.value(false),
				},
				{
					label: t('forms', 'Leave'),
					icon: IconCheck,
					variant: 'error',
					callback: () => confirmButtonCallback.value(true),
				},
			]
		})

		/**
		 * Buttons for the "confirm clear form" dialog
		 */
		const confirmClearFormButtons = computed<DialogButton[]>(() => {
			return [
				{
					label: t('forms', 'Abort'),
					icon: IconCancel,
					callback: () => {},
				},
				{
					label: t('forms', 'Clear'),
					icon: IconCheck,
					variant: 'error',
					callback: () => onResetSubmission(),
				},
			]
		})

		const hasAnswers = computed<boolean>(() => {
			return (
				Object.keys(answers.value).length
				> Object.keys(getLinkAnswers()).length
			)
		})

		/**
		 * LocalStorage key of the current user's answer draft, or null without a logged-in user, while editing a response and while building a pre-filled link
		 */
		const draftStorageKey = computed<string | null>(() => {
			const uid = getCurrentUser()?.uid
			return uid && !submissionId.value && !isPrefillMode.value
				? `nextcloud_forms_${uid}_${props.publicView ? props.shareHash : props.hash}`
				: null
		})

		/**
		 * Load saved values for current form from LocalStorage
		 *
		 * @return
		 */
		function getFormValuesFromLocalStorage(): StoredAnswersMap | null {
			if (!draftStorageKey.value) {
				return null
			}
			const fromLocalStorage = localStorage.getItem(draftStorageKey.value)
			if (fromLocalStorage) {
				return JSON.parse(fromLocalStorage)
			}
			return null
		}

		/**
		 * Whether the stored draft has an answer the form still offers, not counting those that only come from the link
		 */
		function hasDraft(): boolean {
			const draft = getFormValuesFromLocalStorage() ?? {}
			return validQuestions.value.some(
				(question) =>
					question.id in draft
					&& !isFromLink(question)
					&& hasValues(
						withOfferedValues(question, draft[question.id].value),
					),
			)
		}

		/**
		 * The values of a grid answer for rows and columns the question still has
		 *
		 * @param question the grid question
		 * @param gridValues the values by row
		 */
		function withExistingGridCells(
			question: SubmitQuestion,
			gridValues: GridQuestionValues,
		): GridQuestionValues {
			const optionIdsByType = (optionType: OptionType) =>
				new Set(
					(question.options ?? [])
						.filter((option) => option.optionType === optionType)
						.map((option) => option.id),
				)
			const rowIds = optionIdsByType(OptionType.Row)
			const columnIds = optionIdsByType(OptionType.Column)

			const existingValues: GridQuestionValues = {}
			for (const [rowId, rowValue] of Object.entries(gridValues)) {
				if (!rowIds.has(Number(rowId))) {
					continue
				}
				if (Array.isArray(rowValue)) {
					const columns = rowValue.filter((columnId) =>
						columnIds.has(Number(columnId)),
					)
					if (columns.length > 0) {
						existingValues[Number(rowId)] = columns
					}
				} else if (typeof rowValue === 'object' && rowValue !== null) {
					const cells = Object.fromEntries(
						Object.entries(rowValue).filter(([columnId]) =>
							columnIds.has(Number(columnId)),
						),
					)
					if (Object.keys(cells).length > 0) {
						existingValues[Number(rowId)] = cells
					}
				} else if (columnIds.has(Number(rowValue))) {
					existingValues[Number(rowId)] = rowValue
				}
			}
			return existingValues
		}

		/**
		 * The values of an answer the question still offers: its options or an answer "Other" while it allows one, the rows and columns of a grid, the values within the bounds of a linear scale as their plain number
		 *
		 * @param question the question
		 * @param value the values of the answer
		 */
		function withOfferedValues(
			question: SubmitQuestion,
			value: AnswerValue,
		): AnswerValue {
			if (!Array.isArray(value)) {
				return question.type === 'grid'
					? withExistingGridCells(question, value)
					: value
			}
			if (question.type === 'linearscale') {
				const lowest = Number(question.extraSettings?.optionsLowest ?? 1)
				const highest = Number(question.extraSettings?.optionsHighest ?? 5)
				return value
					.filter((choice) => /^\d+$/.test(String(choice)))
					.map((choice) => String(Number(choice)))
					.filter(
						(choice) =>
							Number(choice) >= lowest && Number(choice) <= highest,
					)
			}
			if (!answerTypes[question.type]?.predefined) {
				return value
			}
			return value.filter(
				(choice) =>
					(question.options ?? []).some(
						(option) => String(option.id) === String(choice),
					)
					|| (!!question.extraSettings?.allowOtherAnswer
						&& String(choice).startsWith(
							QUESTION_EXTRASETTINGS_OTHER_PREFIX,
						)),
			)
		}

		/**
		 * Number of values in an answer, counting each cell of a grid
		 *
		 * @param value the values of the answer
		 */
		function countValues(value: AnswerValue): number {
			if (Array.isArray(value)) {
				return value.length
			}
			return Object.values(value).reduce<number>(
				(count, rowValue) =>
					count
					+ (Array.isArray(rowValue)
						? rowValue.length
						: typeof rowValue === 'object' && rowValue !== null
							? Object.keys(rowValue).length
							: 1),
				0,
			)
		}

		/**
		 * Remember a question that lost an earlier answer because it is no longer offered
		 *
		 * @param questionId the id of the question
		 */
		function noteRemovedAnswer(questionId: number): void {
			if (!removedAnswerQuestionIds.value.includes(questionId)) {
				removedAnswerQuestionIds.value.push(questionId)
			}
			showClearFormDueToChangeDialog.value = true
		}

		/**
		 * The values of an earlier answer the question still offers, remembering the question if any were removed
		 *
		 * @param question the question
		 * @param value the values of the earlier answer
		 */
		function withOfferedEarlierValues(
			question: SubmitQuestion,
			value: AnswerValue,
		): AnswerValue {
			const offered = withOfferedValues(question, value)
			if (countValues(offered) < countValues(value)) {
				noteRemovedAnswer(question.id)
			}
			return offered
		}

		const questionsWithRemovedAnswers = computed(() =>
			validQuestions.value.filter((question) =>
				removedAnswerQuestionIds.value.includes(question.id),
			),
		)

		/**
		 * Initialize answers from saved state in LocalStorage
		 */
		function initFromLocalStorage(): void {
			const savedState = getFormValuesFromLocalStorage()
			if (!savedState || !props.form.questions) {
				return
			}

			const questions = new Map(
				validQuestions.value.map((question) => [question.id, question]),
			)
			const localAnswers: AnswersMap = {}
			for (const [questionId, answer] of Object.entries(savedState)) {
				const question = questions.get(parseInt(questionId, 10))
				// Clean up answers for questions that do not exist anymore
				if (!question) {
					hasAnswersToDeletedQuestions.value = true
					showClearFormDueToChangeDialog.value = true
					logger.debug('Question does not exist anymore', {
						questionId,
					})
					continue
				}
				if (isFromLink(question)) {
					continue
				}

				const value = ['QuestionMultiple', 'QuestionRanking'].includes(
					answer.type,
				)
					? (answer.value as string[]).map(String)
					: answer.value
				localAnswers[question.id] = withOfferedEarlierValues(question, value)
			}
			answers.value = localAnswers
		}

		/**
		 * The answers respondents cannot change: those of hidden questions and read-only ones, those the user cannot change while building a pre-filled link
		 */
		function getLinkAnswers(): AnswersMap {
			return Object.fromEntries(
				validQuestions.value
					.filter(
						(question) =>
							(isPrefillMode.value
								? isFixed(question)
								: isFromLink(question))
							&& answers.value[question.id] !== undefined,
					)
					.map((question) => [question.id, answers.value[question.id]]),
			)
		}

		/**
		 * Whether the answer to a question only comes from the link
		 *
		 * @param question the question
		 */
		function isFromLink(question: SubmitQuestion): boolean {
			return isHidden(question) || question.id in props.readOnlyAnswers
		}

		/**
		 * Whether the view shows the answer to a question without letting the user change it: respondents of a link with a read-only answer, and users building such a link who cannot change its read-only answers
		 *
		 * @param question the question
		 */
		function isFixed(question: SubmitQuestion): boolean {
			return isPrefillMode.value
				? readOnlyIds.value.has(question.id) && !canChangeReadOnly.value
				: question.id in props.readOnlyAnswers
		}

		/**
		 * The component that shows a question
		 *
		 * @param question the question
		 */
		function getComponent(question: SubmitQuestion) {
			return isFixed(question) && SINGLE_FIELD_TYPES.includes(question.type)
				? QuestionFixedField
				: answerTypes[question.type].component
		}

		/**
		 * The parts of answers the form still offers
		 *
		 * @param linkAnswers the answers by question id
		 */
		function toOfferedAnswers(linkAnswers: AnswersMap): AnswersMap {
			const textAnswers = toTextValues(linkAnswers)
			return Object.fromEntries(
				validQuestions.value
					.filter((question) => question.id in textAnswers)
					.map((question) => [
						question.id,
						withOfferedValues(question, textAnswers[question.id]),
					]),
			)
		}

		/**
		 * The first required hidden question on the path without an answer
		 */
		function findUnansweredHidden(): SubmitQuestion | undefined {
			return validQuestions.value.find(
				(question) =>
					visibleQuestionIds.value.has(question.id)
					&& question.isRequired
					&& isHidden(question)
					&& !hasValues(answers.value[question.id]),
			)
		}

		/**
		 * Whether a question has an answer that a link can pre-fill and that is within its limits
		 *
		 * @param question the question
		 */
		function hasValidAnswer(question: SubmitQuestion): boolean {
			const answer = answers.value[question.id]
			return (
				answer !== undefined
				&& hasValues(answer)
				&& isPrefillableAnswer(question, answer)
				&& isWithinLimits(question, answer, maxStringLengths.answerText)
			)
		}

		/**
		 * The questions with a valid answer for the link being built
		 */
		const validAnswerIds = computed<Set<number>>(
			() =>
				new Set(
					validQuestions.value
						.filter(hasValidAnswer)
						.map((question) => question.id),
				),
		)
		/**
		 * The answers on the path, the questions shown, the questions with a valid answer and the hidden question without its required answer, for the link being built
		 */
		function getLinkContent() {
			return {
				answers: submittedAnswers.value,
				questions: shownQuestions.value,
				validAnswerIds: validAnswerIds.value,
				unanswered: findUnansweredHidden(),
			}
		}

		/**
		 * Whether the respondent has to give the answer to a hidden question of an earlier response: a required one is missing, or the question no longer accepts or offers it
		 *
		 * @param question the hidden question
		 */
		function needsNewAnswer(question: SubmitQuestion): boolean {
			return hasValues(answers.value[question.id])
				? !hasValidAnswer(question)
				: !!question.isRequired
						|| removedAnswerQuestionIds.value.includes(question.id)
		}

		/**
		 * Initialize answers from the draft of the respondent, or from the fragment of a pre-filled link while there is none; the answers of hidden questions always come from the link, and read-only ones from the server
		 */
		function initAnswers(): void {
			if (isPrefillMode.value) {
				loadReadOnlyAnswers()
				return
			}
			if (props.isLoggedIn) {
				initFromLocalStorage()
			}
			const isDraftStarted = hasDraft()

			const prefilled = getPrefilledAnswers(
				validQuestions.value,
				new URLSearchParams(window.location.hash.slice(1)),
			)
			for (const question of validQuestions.value) {
				if (isHidden(question)) {
					delete answers.value[question.id]
				} else if (isDraftStarted) {
					continue
				}
				const offered = withOfferedValues(
					question,
					prefilled[question.id] ?? [],
				)
				if (
					hasValues(offered)
					&& (!isHidden(question)
						|| isWithinLimits(
							question,
							offered,
							maxStringLengths.answerText,
						))
				) {
					answers.value[question.id] = offered
				}
			}
			answers.value = {
				...answers.value,
				...toOfferedAnswers(props.readOnlyAnswers),
			}
			needsPersonalLink.value = !!findUnansweredHidden()
		}

		/**
		 * Save the current answer to a question in the stored draft, keeping its answers to other questions
		 *
		 * @param question the question
		 */
		function addFormFieldToLocalStorage(question: SubmitQuestion): void {
			if (!draftStorageKey.value) {
				return
			}
			localStorage.setItem(
				draftStorageKey.value,
				JSON.stringify({
					...(getFormValuesFromLocalStorage() ?? {}),
					[`${question.id}`]: {
						value: answers.value[question.id],
						type: answerTypes[question.type].component.name,
					},
				}),
			)
		}

		/**
		 * Replace the stored draft with all current answers, except those that only come from the link
		 */
		function saveAllAnswersToLocalStorage(): void {
			if (!draftStorageKey.value) {
				return
			}
			const state: StoredAnswersMap = {}
			for (const question of validQuestions.value) {
				const value = answers.value[question.id]
				if (
					value === undefined
					|| !hasValues(value)
					|| isFromLink(question)
				) {
					continue
				}
				state[`${question.id}`] = {
					value,
					type: answerTypes[question.type].component.name ?? '',
				}
			}
			localStorage.setItem(draftStorageKey.value, JSON.stringify(state))
		}

		/**
		 * Deletes a non-existing field from local storage
		 */
		function deleteFormFieldFromLocalStorage(): void {
			if (!draftStorageKey.value) {
				return
			}
			localStorage.removeItem(draftStorageKey.value)
		}

		/**
		 * Fetches the submission data for the given id from the server
		 */
		async function fetchSubmission(): Promise<void> {
			logger.debug(`Loading response ${submissionId.value}`)

			try {
				const response = await axios.get(
					generateOcsUrl(
						'apps/forms/api/v3/forms/{id}/submissions/{submissionId}',
						{
							id: props.form.id,
							submissionId: submissionId.value,
						},
					),
				)

				const loaded: AnswersMap = {}
				const otherAnswerIdsWithJumps = new Set<number>()
				const loadedAnswers =
					OcsResponse2Data<LoadedSubmissionResponse>(response).answers
				for (const answer of loadedAnswers) {
					const questionId = Number(answer.questionId)
					const text = answer.text

					// Only initialize once, don't overwrite previous answers
					if (!loaded[questionId]) {
						loaded[questionId] = []
					}
					// Grid answers get replaced by a values-object below, all
					// other question types collect their answers in this list
					const questionAnswers = loaded[questionId] as string[]

					logger.debug(`questionId: ${questionId}, answerId: ${answer.id}`)
					// Clean up answers for questions that do not exist anymore
					if (!validQuestionsIds.value.has(questionId)) {
						hasAnswersToDeletedQuestions.value = true
						showClearFormDueToChangeDialog.value = true
						logger.debug('Question does not exist anymore', {
							questionId,
						})
						continue
					}

					const question = props.form.questions.find(
						(question: FormsQuestion) => question.id === questionId,
					) as SubmitQuestion | undefined
					if (!question) {
						continue
					}
					if (question.type === 'ranking') {
						try {
							questionAnswers.push(...JSON.parse(text).map(String))
						} catch (error) {
							logger.debug(
								`Could not parse ranking answer ${text} for question ${questionId}`,
								{ error },
							)
						}
					} else if (question.type === 'grid') {
						try {
							loaded[questionId] = JSON.parse(text)
						} catch (error) {
							logger.debug(
								`Could not parse grid answer ${text} for question ${questionId}`,
								{ error },
							)
						}
					} else if (
						['multiple', 'multiple_unique', 'dropdown'].includes(
							question.type,
						)
					) {
						const option = (question.options ?? []).filter(
							(option) => option.text === text,
						)
						if (option.length > 0) {
							questionAnswers.push(String(option[0].id))
						} else if (
							question.extraSettings?.allowOtherAnswer
							&& !questionAnswers.some((localAnswer) =>
								String(localAnswer).startsWith(
									QUESTION_EXTRASETTINGS_OTHER_PREFIX,
								),
							)
						) {
							questionAnswers.push(
								QUESTION_EXTRASETTINGS_OTHER_PREFIX + text,
							)
							if (hasJumpsPerAnswer(question)) {
								otherAnswerIdsWithJumps.add(questionId)
							}
						} else {
							noteRemovedAnswer(questionId)
							logger.debug(
								`option ${text} could not be mapped to an option for question ${questionId}`,
							)
						}
					} else if (question.type === 'datepoll') {
						loaded[questionId] = parseDatePollVotes(text)
					} else if (question.type === 'file') {
						// File answers cannot be restored when editing a submission —
						// the uploaded file has already been moved to permanent storage
						// and the temporary uploadedFileId no longer exists.
						// The user must re-upload files if needed.
						logger.debug(
							`Skipping file answer for question ${questionId} — cannot restore uploaded files`,
						)
					} else {
						questionAnswers.push(text)
					}
				}

				for (const question of validQuestions.value) {
					if (loaded[question.id] !== undefined) {
						loaded[question.id] = withOfferedEarlierValues(
							question,
							loaded[question.id],
						)
					}
				}
				answers.value = loaded
				if (
					Object.entries(loaded).some(
						([questionId, value]) =>
							!visibleQuestionIds.value.has(Number(questionId))
							&& hasValues(value),
					)
				) {
					showClearFormDueToChangeDialog.value = true
					otherAnswerIdsWithJumps.forEach((questionId) => {
						delete loaded[questionId]
					})
					answers.value = { ...loaded }
				}
				answersToChooseAgain.value = new Set(
					validQuestions.value
						.filter(
							(question) =>
								hasJumpsPerAnswer(question)
								&& loadedAnswers.some(
									(answer) =>
										Number(answer.questionId) === question.id,
								)
								&& !hasValues(loaded[question.id]),
						)
						.map((question) => question.id),
				)
				hiddenIdsToAnswer.value = new Set(
					validQuestions.value
						.filter(
							(question) =>
								isHidden(question) && needsNewAnswer(question),
						)
						.map((question) => question.id),
				)
			} catch (error) {
				logger.error('Error while loading response', { error })
				showError(
					t('forms', 'There was an error while loading the response'),
				)
			}
		}

		/**
		 * The error of a question without the answer it needs: it is read-only in the link being built, or the form no longer offers its earlier answer
		 *
		 * @param question the question
		 */
		function getAnswerError(question: SubmitQuestion): string | null {
			if (
				isPrefillMode.value
				&& canChangeReadOnly.value
				&& readOnlyIds.value.has(question.id)
				&& (!hasValues(answers.value[question.id])
					|| (question.type === 'grid'
						&& !validAnswerIds.value.has(question.id)))
			) {
				return t('forms', 'Enter an answer or turn off read-only.')
			}
			if (
				isFixed(question)
				&& prefillShare.value?.invalidReadOnlyAnswers?.includes(question.id)
			) {
				return t(
					'forms',
					'This read-only answer is not valid anymore. Only someone who can edit the link can change it, and not while the form is locked or archived.',
				)
			}
			return answersToChooseAgain.value.has(question.id)
				&& !hasValues(answers.value[question.id])
				? t(
						'forms',
						'Your earlier answer is no longer available. Choose again.',
					)
				: null
		}

		/**
		 * Focus the first question of the current page whose earlier answer the form no longer offers
		 */
		async function focusAnswerToChooseAgain(): Promise<void> {
			const question = (pages.value[pageIndex.value] ?? []).find((question) =>
				answersToChooseAgain.value.has(question.id),
			)
			if (question) {
				await focusQuestion(question)
			}
		}

		/**
		 * Move the focus to the first field of a question on the current page, or to its heading if it has none
		 *
		 * @param question the question
		 */
		async function focusQuestion(
			question: Pick<FormsQuestion, 'id'>,
		): Promise<void> {
			await nextTick()
			const index = (pages.value[pageIndex.value] ?? [])
				.filter((question) => !isEmptySection(question))
				.findIndex(({ id }) => id === question.id)
			const item =
				formElement.value?.querySelectorAll(':scope > ul > li')[index]
			const field = item?.querySelector<HTMLElement>(
				':is(input, select, textarea, button):enabled',
			)
			const heading = item?.querySelector<HTMLElement>('h3, h4')
			if (!field && heading) {
				heading.tabIndex = -1
			}
			;(field ?? heading)?.focus({ preventScroll: true })
			item?.scrollIntoView({ block: 'center' })
		}

		/**
		 * Update answers of a give value
		 *
		 * @param question The question to answer
		 * @param values The new values
		 */
		function onUpdate(question: SubmitQuestion, values: AnswerValue): void {
			const shownBefore = shownQuestions.value
			answers.value = {
				...answers.value,
				[question.id]: values,
			}
			announcePathChange(shownBefore)
			if (hasDraft()) {
				addFormFieldToLocalStorage(question)
			} else {
				saveAllAnswersToLocalStorage()
			}
		}

		/**
		 * Proxy for update events emitted by question components.
		 *
		 * @param question The question being updated.
		 * @param values The updated question values.
		 */
		function updateQuestionValues(
			question: SubmitQuestion,
			values: AnswerValue,
		): void {
			onUpdate(question, values)
		}

		/**
		 * Submit the form on Ctrl+Enter or Cmd+Enter in any input or text area.
		 * On Enter with other or no modifiers in a single-line input, focus the
		 * next form control instead of submitting, skipping field sets, the other
		 * radio buttons of the same group and the button that clears the form.
		 * Enter that confirms an IME composition is left to the input method.
		 *
		 * @param event The fired event.
		 */
		function onKeydownEnter(event: KeyboardEvent): void {
			const target = event.target
			if (
				event.defaultPrevented
				|| event.isComposing
				|| event.keyCode === 229
				|| !(
					target instanceof HTMLInputElement
					|| target instanceof HTMLTextAreaElement
				)
			) {
				return
			}
			if (event.ctrlKey || event.metaKey) {
				event.preventDefault()
				formElement.value?.requestSubmit()
				return
			}
			if (target instanceof HTMLTextAreaElement || target.type === 'file') {
				return
			}
			event.preventDefault()

			const formInputs = Array.from(
				formElement.value?.elements ?? [],
			) as HTMLElement[]
			formInputs
				.slice(formInputs.indexOf(target) + 1)
				.find(
					(input) =>
						!(input instanceof HTMLFieldSetElement)
						&& !input.matches(':disabled')
						&& (input as HTMLButtonElement).type !== 'reset'
						&& !input.classList.contains('back-button')
						&& !(
							target.type === 'radio'
							&& (input as HTMLInputElement).name === target.name
						),
				)
				?.focus()
		}

		/**
		 * Show a page of the path and move the focus to the heading of its first question or section
		 *
		 * @param index the index of the page
		 */
		async function goToPage(index: number): Promise<void> {
			currentPage.value = index
			await nextTick()
			const heading = formElement.value?.querySelector<HTMLElement>(
				':scope > ul > li :is(h3, h4)',
			)
			if (heading) {
				heading.tabIndex = -1
				heading.focus({ preventScroll: true })
				heading.closest('li')?.scrollIntoView({ block: 'start' })
			}
		}

		/**
		 * Show the page of a question and focus the question, unless it is not on the path
		 *
		 * @param question the question
		 */
		async function goToPageOf(
			question: Pick<FormsQuestion, 'id'>,
		): Promise<void> {
			const page = pages.value.findIndex((questions) =>
				questions.some(({ id }) => id === question.id),
			)
			if (page !== -1) {
				currentPage.value = page
				await focusQuestion(question)
			}
		}

		let invalidShown = false

		/**
		 * Validate every question shown on the current page, or only one of them
		 *
		 * @param questionId the id of the only question to validate
		 * @return One result per question, false where it is invalid
		 */
		function validateQuestions(questionId?: number): Promise<boolean[]> {
			const rawQuestionRefs = Array.isArray(questionRefs.value)
				? questionRefs.value
				: [questionRefs.value].filter(Boolean)
			return Promise.all(
				(rawQuestionRefs as QuestionComponentRef[])
					.filter(
						({ id }) => questionId === undefined || id === questionId,
					)
					.map((question) => question.validate()),
			)
		}

		/**
		 * Bring the first invalid question of a submit attempt into view and focus
		 * its input, and show the errors of all questions, including those the
		 * browser does not validate. The questions handle the invalid event
		 * themselves, which stops the browser from doing so.
		 *
		 * @param event The invalid event of one input.
		 */
		function onInvalid(event: Event): void {
			if (invalidShown) {
				return
			}
			invalidShown = true
			setTimeout(() => {
				invalidShown = false
			})

			const input = event.target as HTMLElement
			input.focus({ preventScroll: true })
			input.closest('.question')?.scrollIntoView({ block: 'center' })
			validateQuestions()
		}

		/**
		 * Whether leaving the view loses answers of the respondent or changed read-only answers
		 */
		const hasUnsavedChanges = computed<boolean>(() =>
			isPrefillMode.value
				? hasUnsavedReadOnly.value
				: isActive.value
					&& !submitForm.value
					&& !needsPersonalLink.value
					&& hasAnswers.value,
		)

		/*
		 * Methods for catching unwanted unload events
		 */
		/**
		 * Block closing or reloading while there are unsaved changes.
		 *
		 * @param e The beforeunload browser event.
		 */
		function beforeWindowUnload(e: BeforeUnloadEvent): void {
			if (hasUnsavedChanges.value || isSavingReadOnly.value) {
				// Cancel the window unload event
				e.preventDefault()
				e.returnValue = ''
			}
		}

		/**
		 * Checks if the user is attempting to leave the form under certain conditions
		 * and shows a confirmation dialog if necessary.
		 *
		 * Conditions to show the confirmation dialog while answering the form:
		 * - The form is active.
		 * - The form is not currently submitted.
		 * - There are answers provided in the form other than those of hidden questions.
		 * While building a pre-filled link, the dialog is shown for unsaved read-only answers.
		 *
		 * If the conditions are met, a confirmation dialog is shown and a promise is returned.
		 * The promise resolves with the value passed to the confirm button callback.
		 *
		 * @return - Returns a promise that resolves with the value
		 * passed to the confirm button callback if the dialog is shown, otherwise returns true.
		 */
		function confirmLeaveForm(): Promise<boolean> | boolean {
			if (hasUnsavedChanges.value) {
				showConfirmLeaveDialog.value = true
				return new Promise((resolve) => {
					confirmButtonCallback.value = (val: boolean) => {
						showConfirmLeaveDialog.value = false
						resolve(val)
					}
				})
			}

			return true
		}

		/**
		 * Submit the form after the browser validated it 🚀 or show confirmation modal if empty
		 *
		 * @param event The submit event of the form
		 */
		async function onSubmit(event: Event): Promise<void> {
			if (isPrefillMode.value) {
				await copyPrefilledLink(event)
				return
			}

			try {
				const result = await validateQuestions()
				if (result.some((v) => !v)) {
					throw new Error('One question did not validate sucessfully')
				}

				if (!isLastPage.value) {
					await goToPage(pageIndex.value + 1)
					return
				}

				if (findUnansweredHidden()) {
					showError(
						t(
							'forms',
							'The link you used does not have all the information the form needs for your answers.',
						),
					)
					return
				}

				// in case no answer is set or all are empty show the confirmation dialog
				if (
					Object.keys(submittedAnswers.value).length === 0
					|| Object.values(submittedAnswers.value).every((localAnswers) =>
						Array.isArray(localAnswers)
							? localAnswers.length === 0
							: Object.keys(localAnswers).length === 0,
					)
				) {
					showConfirmEmptyModal.value = true
				} else {
					// otherwise do the real submit
					await onConfirmedSubmit()
				}
			} catch (error) {
				logger.debug('One question is not valid', { error })
				showError(t('forms', 'Some answers are not valid'))
			}
		}

		/**
		 * Handle the real submit of the form, this is only called if the form is not empty or user confirmed to submit
		 */
		async function onConfirmedSubmit(): Promise<void> {
			showConfirmEmptyModal.value = false
			loading.value = true
			let submissionError: string | null = null

			try {
				if (submissionId.value) {
					await axios.put(
						generateOcsUrl(
							'apps/forms/api/v3/forms/{id}/submissions/{submissionId}',
							{
								id: props.form.id,
								submissionId: submissionId.value,
							},
						),
						{
							answers: submittedAnswers.value,
						},
					)
				} else {
					await axios.post(
						generateOcsUrl('apps/forms/api/v3/forms/{id}/submissions', {
							id: props.form.id,
						}),
						{
							answers: submittedAnswers.value,
							shareHash: props.shareHash,
						},
					)
				}
				submitForm.value = true
				success.value = true
				answersToChooseAgain.value = new Set()
				deleteFormFieldFromLocalStorage()
				reshuffle()
				emitEvent('forms:last-updated:set', props.form.id)
			} catch (error) {
				const response = (
					error as {
						response?: {
							status?: number
							data?: { ocs?: { meta?: { message?: string } } }
						}
					}
				).response
				submissionError =
					response?.status === 429 ? null : submissionErrorMessage(error)
				logger.error('Error while submitting the form', { error })
				if (response?.status === 429) {
					showError(
						t(
							'forms',
							'Too many submissions. Please wait a minute and try again.',
						),
					)
				} else if (submissionError) {
					showError(
						t(
							'forms',
							'There was an error submitting the form: {message}',
							{
								message: formatDatePollError(submissionError),
							},
						),
					)
				} else {
					showError(t('forms', 'There was an error submitting the form'))
				}
			} finally {
				loading.value = false
				if (!props.publicView) {
					await viewForm.fetchFullForm(props.form.id)
				}
				await showSubmissionError(submissionError)
			}
		}

		/**
		 * The message Nextcloud returned for a failed submission.
		 *
		 * @param error The failed request
		 */
		function submissionErrorMessage(error: unknown): string | null {
			const data = (
				error as {
					response?: { data?: { ocs?: { meta?: { message?: string } } } }
				}
			).response?.data
			const message = data?.ocs?.meta?.message
			return message ? message : null
		}

		/**
		 * Show a failed submission on the first question it names, after the form has rendered again.
		 *
		 * @param message The message returned by the server
		 */
		async function showSubmissionError(message: string | null): Promise<void> {
			if (!message) {
				return
			}
			await nextTick()
			const rawQuestionRefs = Array.isArray(questionRefs.value)
				? questionRefs.value
				: [questionRefs.value].filter(Boolean)
			for (const question of rawQuestionRefs as QuestionComponentRef[]) {
				if (question.applySubmissionError?.(message)) {
					return
				}
			}
		}

		/**
		 * Clear the answers the respondent can change and the draft
		 */
		function onResetSubmission(): void {
			const linkAnswers = getLinkAnswers()
			const hiddenIds = hiddenIdsToAnswer.value
			const isLinkIncomplete = needsPersonalLink.value
			deleteFormFieldFromLocalStorage()
			resetData()
			answers.value = linkAnswers
			hiddenIdsToAnswer.value = hiddenIds
			needsPersonalLink.value = isLinkIncomplete
			if (isPrefillMode.value && !canChangeReadOnly.value) {
				loadReadOnlyAnswers()
			}
		}

		/**
		 * Reset View-Data
		 */
		function resetData(): void {
			answers.value = {}
			resetReadOnlyAnswers()
			currentPage.value = 0
			clearPathAnnouncement()
			loading.value = false
			showConfirmLeaveDialog.value = false
			showClearFormDialog.value = false
			showClearFormDueToChangeDialog.value = false
			removedAnswerQuestionIds.value = []
			hasAnswersToDeletedQuestions.value = false
			answersToChooseAgain.value = new Set()
			needsPersonalLink.value = false
			hiddenIdsToAnswer.value = new Set()
			success.value = false
			submitForm.value = false
		}

		watch(showClearFormDueToChangeDialog, (open: boolean): void => {
			if (!open) {
				void focusAnswerToChooseAgain()
			}
		})

		watch(success, (newVal: boolean): void => {
			if (newVal) {
				clearPathAnnouncement()
				// Delay populating the live region to avoid the announcement being
				// swallowed by the simultaneous large DOM change (form replaced by
				// success view). Screen readers need a moment to process the new DOM
				// before a polite live region update registers.
				setTimeout(() => {
					successAnnouncement.value =
						props.form.submissionMessage
						|| t('forms', 'Thank you for completing the form!')
				}, 100)
			} else {
				successAnnouncement.value = ''
			}
		})

		watch(
			() => props.hash,
			async (hash: string): Promise<void> => {
				// If public view, abort. Should normally not occur.
				if (props.publicView) {
					logger.error('Hash changed on public view. Aborting.')
					return
				}
				resetData()
				// Fetch full form on change
				await viewForm.fetchFullForm(props.form.id)
				if (hash !== props.hash) {
					return
				}
				initAnswers()
				SetWindowTitle(viewForm.formTitle.value)
			},
		)

		watch(
			isPrefillMode,
			(isActive: boolean): void => {
				if (isActive && isMobile.value) {
					emit('update:sidebarOpened', false)
				}
			},
			{ immediate: true },
		)

		watch([submissionId, isPrefillMode], async (): Promise<void> => {
			if (props.publicView || !props.isLoggedIn) {
				return
			}
			resetData()
			if (submissionId.value) {
				await fetchSubmission()
			} else {
				initAnswers()
			}
		})

		// Navigation guards only work inside the routed Forms app, not the public submit entry.
		if (!props.publicView) {
			onBeforeRouteUpdate(async (to, from) => {
				if (to.fullPath.split('#')[0] === from.fullPath.split('#')[0]) {
					return
				}
				// This navigation guard is called when the route parameters changed (e.g. form hash)
				// continue with the navigation if there are no changes or the user confirms to leave the form
				if (await confirmLeaveForm()) {
					return
				} else {
					// Otherwise cancel the navigation
					return false
				}
			})

			onBeforeRouteLeave(async () => {
				// This navigation guard is called when the route changed and a new view should be shown
				// continue with the navigation if there are no changes or the user confirms to leave the form
				if (await confirmLeaveForm()) {
					return
				} else {
					// Otherwise cancel the navigation
					return false
				}
			})
		}

		/**
		 * Load the page again for another pre-filled link to this form opened in the same tab
		 */
		function onHashChange(): void {
			if (
				!isPrefillMode.value
				&& !submissionId.value
				&& !loading.value
				&& hasPrefillParams(
					props.form.questions,
					new URLSearchParams(window.location.hash.slice(1)),
				)
			) {
				window.location.reload()
			}
		}

		onMounted((): void => {
			window.addEventListener('beforeunload', beforeWindowUnload)
			window.addEventListener('hashchange', onHashChange)
		})

		onUnmounted((): void => {
			window.removeEventListener('beforeunload', beforeWindowUnload)
			window.removeEventListener('hashchange', onHashChange)
			clearPathAnnouncement()
		})

		/**
		 * Load the form unless it is loaded, and the answers to show in it
		 */
		const loadForm = async (): Promise<void> => {
			// Public and freshly preloaded forms do not need another fetch.
			if (props.publicView || props.formPreloaded) {
				viewForm.isLoadingForm.value = false
				if (props.formPreloaded) {
					emit('formPreloadConsumed')
				}
			} else {
				await viewForm.fetchFullForm(props.form.id)
				if (viewForm.isLoadingForm.value) {
					return
				}
			}

			if (
				props.isLoggedIn
				&& submissionId.value
				&& (props.form.allowEditSubmissions
					|| props.form.permissions.includes(
						PERMISSION_TYPES.PERMISSION_RESULTS_DELETE,
					))
			) {
				await fetchSubmission()
			} else {
				initAnswers()
			}

			SetWindowTitle(viewForm.formTitle.value)
		}

		/**
		 * Load the form again and move the focus to it
		 */
		const onRetry = async (): Promise<void> => {
			await loadForm()
			await nextTick()
			title.value?.focus()
		}

		onBeforeMount(loadForm)

		// Non reactive properties
		return {
			...viewForm,
			onRetry,
			answerTypes,
			answers,
			questionsWithRemovedAnswers,
			hasAnswersToDeletedQuestions,
			answersToChooseAgain,
			getAnswerError,
			getComponent,
			isFixed,
			canBeReadOnly,
			validAnswerIds,
			isSavingReadOnly,
			setReadOnly,
			readOnlyIds,
			canChangeReadOnly,
			prefillShare,
			showReadOnlyDialog,
			readOnlyDialogButtons,
			jumpAnnouncement,
			shownQuestions,
			questionIdsInSection,
			isEmptySection,
			shownNumbers,
			confirmClearFormButtons,
			confirmEmptyModalButtons,
			confirmLeaveFormButtons,
			expirationMessage,
			openingMessage,
			formElement,
			hasAnswers,
			infoMessage,
			isPrefillMode,
			prefillShareId,
			hasQuestionsWithoutPrefill,
			needsPersonalLink,
			isArchived,
			isClosed,
			isExpired,
			isNotYetOpen,
			isMaxSubmissionsReached,
			loading,
			onInvalid,
			onKeydownEnter,
			onSubmit,
			onUpdate,
			questionRefs,
			showClearFormDialog,
			showClearFormDueToChangeDialog,
			showConfirmEmptyModal,
			showConfirmLeaveDialog,
			submissionId,
			showSubmissionMessage,
			success,
			successAnnouncement,
			updateQuestionValues,
			validQuestions,
			visibleQuestionIds,
			title,
			goToPage,
			isLastPage,
			pageIndex,
			pages,
			progressLabelId,
			showProgress,
			pageQuestionIds,
			IconArrowBackSvg: IconArrowBack,
			IconArrowForwardSvg: IconArrowForward,
			IconCheckSvg: IconCheck,
			IconCopyAllSvg: IconCopyAll,
			IconLinkSvg: IconLink,
			IconScheduleSvg: IconSchedule,
			IconRefreshSvg: IconRefresh,
			IconSendSvg: IconSend,
			t,

			maxStringLengths,
		}
	},
})
</script>

<style lang="scss" scoped>
@use '../scssmixins/markdownOutput.scss' as *;

.forms-emptycontent {
	height: 100%;
}

.app-content {
	display: flex;
	align-items: center;
	flex-direction: column;

	&--public:not(.app-forms-embedded *) {
		// Compensate top-padding for missing topbar
		padding-block-start: 50px;
	}

	header,
	form {
		width: 100%;
		max-width: 750px;
		display: flex;
		flex-direction: column;
	}

	// Title & description header
	header {
		margin-block-end: 24px;
		padding-inline-start: calc(var(--default-clickable-area) / 2);

		.form-header-image {
			width: calc(100% - var(--default-clickable-area) * 1.5);
			margin-block-start: 32px;
			margin-inline-start: calc(var(--default-clickable-area) / 2);

			+ .form-title {
				margin-block-start: 16px;
			}
		}

		.form-title,
		.form-desc,
		.info-message {
			width: calc(100% - 58px + var(--default-clickable-area) / 2);
			font-size: 100%;
			padding-block: 0;
			padding-inline: 18px;
			border: none;
		}
		.form-title {
			font-size: 28px;
			font-weight: bold;
			color: var(--color-main-text);
			line-height: 34px;
			min-height: 36px;
			margin-block: 32px;
			margin-inline: 0;
			padding-block-end: 4px;
			overflow: hidden;
			text-overflow: ellipsis;
		}
		.form-desc {
			line-height: 22px;
			padding-block-end: 20px;
			resize: none;
			min-height: 42px;
			color: var(--color-main-text);

			@include markdown-output;
		}

		.prefill-note {
			margin-inline: 18px;
		}

		.info-message {
			padding-block-end: 20px;
			margin-block-start: 4px;
			resize: none;
			color: var(--color-text-maxcontrast);
		}
	}

	.submission-message {
		@include markdown-output;
		& {
			text-align: center;
		}
	}

	form {
		.question {
			// Less padding needed as submit view does not have drag handles
			padding-inline: var(--default-clickable-area);
		}

		.read-only-switch {
			margin-block-start: calc(var(--default-grid-baseline) * 2);
		}

		.read-only-hint {
			// Aligned with the label of the switch
			padding-inline-start: calc(var(--default-grid-baseline) * 12);
			color: var(--color-text-maxcontrast);
		}

		.form-buttons {
			display: flex;
			flex-wrap: wrap;
			align-items: center;
			justify-content: flex-end;
			gap: calc(var(--default-grid-baseline) * 2);
			padding-inline: var(--default-clickable-area);
			margin-block-end: 160px;
		}

		.form-progress {
			display: flex;
			flex: 1 1 calc(var(--default-grid-baseline) * 60);
			align-items: center;
			gap: calc(var(--default-grid-baseline) * 3);
			min-height: var(--default-clickable-area);
			color: var(--color-text-maxcontrast);

			&__bar {
				flex: 1 1 auto;
			}
		}
	}
}

.changed-questions {
	list-style: disc;
	padding-inline-start: calc(var(--default-grid-baseline) * 5);
	margin-block: var(--default-grid-baseline);
}
</style>
