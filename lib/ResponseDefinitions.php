<?php

/**
 * SPDX-FileCopyrightText: 2024 Christian Hartmann <chris-hartmann@gmx.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms;

/**
 * @psalm-type FormsMedia = array{
 *   url?: ?string,
 *   alt?: ?string,
 *   type?: null|'image'|'video'|'audio',
 *   editable?: bool,
 * }
 *
 * @psalm-type FormsOption = array{
 *   id: int,
 *   correlationId: string,
 *   questionId: int|float,
 *   text: string,
 *   name: string,
 *   order: ?int,
 *   optionType?: "choice"|"row"|"column",
 *   media?: ?FormsMedia,
 * }
 *
 * @psalm-type FormsOrder = array{
 *   order: int
 * }
 *
 * @psalm-type FormsQuestionExtraSettings = array{
 *   allowMaybe?: bool,
 *   allowOtherAnswer?: bool,
 *   allowedFileExtensions?: list<string>,
 *   allowedFileTypes?: list<string>,
 *   dateMax?: string|int,
 *   dateMin?: string|int,
 *   dateRange?: bool,
 *   goTo?: list<array{option?: string, other?: bool, value?: int<0, 10>, target: string}>,
 *   lengthMax?: int,
 *   lengthMin?: int,
 *   maxAllowedFilesCount?: int,
 *   maxFileSize?: int,
 *   media?: ?FormsMedia,
 *   next?: string,
 *   numberExclude?: bool,
 *   numberInteger?: bool,
 *   numberMax?: int|float,
 *   numberMin?: int|float,
 *   optionsHighest?: 2|3|4|5|6|7|8|9|10,
 *   optionsLabelHighest?: string,
 *   optionsLabelLowest?: string,
 *   optionsLimitMax?: int,
 *   optionsLimitMin?: int,
 *   optionsLowest?: 0|1,
 *   ratingIcon?: "star"|"heart"|"thumb",
 *   shuffleOptions?: bool,
 *   textContains?: string,
 *   textNotContains?: string,
 *   timeMax?: string,
 *   timeMin?: string,
 *   timeRange?: bool,
 *   timeZone?: string,
 *   allDay?: bool,
 *   validationRegex?: string,
 *   validationType?: string,
 *   yesLimitPerPerson?: int|null,
 *   yesLimitPerSlot?: int|null,
 *   questionType?: string,
 * }
 *
 * @psalm-type FormsQuestionOrder = array{
 *   order: int,
 *   extraSettings?: FormsQuestionExtraSettings|\stdClass,
 * }
 *
 * @psalm-type FormsQuestionType = "dropdown"|"multiple"|"multiple_unique"|"date"|"datepoll"|"time"|"short"|"long"|"file"|"datetime"|"grid"|"linearscale"|"color"|"ranking"|"content"|"section"
 * @psalm-type FormsQuestionSubtype = "checkbox"|"number"|"radio"|"rating"|"promoter"
 *
 * @psalm-type FormsQuestion = array{
 *   id: int,
 *   correlationId: string,
 *   formId: int,
 *   order: int,
 *   type: FormsQuestionType,
 *   isRequired: bool,
 *   text: string,
 *   name: string,
 *   description: string,
 *   extraSettings: FormsQuestionExtraSettings|\stdClass,
 *   options: list<FormsOption>,
 *   accept: list<string>,
 * }
 *
 * @psalm-type FormsAnswer = array{
 *   id: int,
 *   submissionId: int,
 *   fileId: ?int,
 *   questionId: int,
 *   questionName?: string,
 *   questionCorrelationId: string,
 *   optionCorrelationId?: string,
 *   text: string
 * }
 *
 * @psalm-type FormsSubmission = array{
 *   id: int,
 *   formId: int,
 *   userId: string,
 *   timestamp: int,
 *   answers: list<FormsAnswer>,
 *   answersByKey: array<string, list<mixed>>|\stdClass,
 *   userDisplayName: string
 * }
 *
 * @psalm-type FormsSubmissions = array{
 *   submissions: list<FormsSubmission>,
 *   questions: list<FormsQuestion>,
 *   filteredSubmissionsCount: int
 * }
 *
 * @psalm-type FormsPublicSubmission = array{
 *   id: int,
 *   formId: int,
 *   timestamp: int,
 *   answers: list<FormsAnswer>,
 *   userDisplayName: string
 * }
 *
 * @psalm-type FormsPublicSubmissions = array{
 *   submissions: list<FormsPublicSubmission>,
 *   questions: list<FormsQuestion>,
 *   filteredSubmissionsCount: int
 * }
 *
 * @psalm-type FormsQuestionSummary = array{
 *   questionId: int,
 *   noResponse: int,
 *   counts?: list<array{text: string, count: int}>,
 *   ranks?: list<array{optionId: int, rankSum: int, count: int}>,
 *   cells?: list<array{rowId: int, columnId: int, count: int, sum: float}>,
 *   votes?: list<array{submissionId: int, userId: string, userDisplayName: string, text: string}>,
 *   answers?: list<array{text: string, fileId?: int, end?: string}>
 * }
 *
 * @psalm-type FormsSummary = array{
 *   questions: list<FormsQuestion>,
 *   submissionsCount: int,
 *   summaries: list<FormsQuestionSummary>
 * }
 *
 * @psalm-type FormsHeaderImage = array{
 *   url: string,
 *   alt?: ?string,
 *   editable?: bool,
 * }|array{
 *   library: string,
 *   alt?: ?string,
 * }
 *
 * @psalm-type FormsLibraryImage = array{
 *   name: string,
 *   title: string,
 *   alt: string,
 *   shipped: bool,
 * }
 *
 * @psalm-type FormsAccess = array{
 *   permitAllUsers?: bool,
 *   showToAllUsers?: bool
 * }
 *
 * @psalm-type FormsPermission = "edit"|"results"|"results_delete"|"results_responses"|"results_summary"|"submit"|"embed"
 *
 * @psalm-type FormsShare = array{
 *   id: int,
 *   formId: int,
 *   shareType: int,
 *   shareWith: string,
 *   permissions: list<FormsPermission>,
 *   displayName: string
 * }
 *
 * @psalm-type FormsPartialForm = array{
 *   id: int,
 *   hash: string,
 *   title: string,
 *   ownerId: string,
 *   ownerDisplayName: string,
 *   shareTypes: list<int>,
 *   access?: FormsAccess,
 *   expires: int,
 *   opens: int,
 *   permissions: list<FormsPermission>,
 *   partial: true,
 *   state: int,
 *   lockedBy: ?string,
 *   lockedUntil: ?int,
 *   favorite: bool,
 *   labels: list<int>,
 *   maxSubmissions: ?int,
 *   lastUpdated: int,
 *   headerImage: ?FormsHeaderImage,
 *   deletedAt: ?int,
 *   color: ?string,
 * }
 *
 * @psalm-type FormsLabel = array{
 *   id: int,
 *   name: string,
 *   type: 'custom'|'favorites'|'owned'|'shared',
 *   collapsed: bool,
 * }
 *
 * @psalm-type FormsForm = array{
 *   id: int,
 *   hash: string,
 *   title: string,
 *   description: string,
 *   ownerId: string,
 *   created: int,
 *   access: FormsAccess,
 *   expires: int,
 *   opens: int,
 *   fileFormat: ?string,
 *   fileTechnicalKeys: bool,
 *   fileId: ?int,
 *   filePath?: ?string,
 *   isAnonymous: bool,
 *   isMaxSubmissionsReached: bool,
 *   lastUpdated: int,
 *   submitMultiple: bool,
 *   allowEditSubmissions: bool,
 *   showExpiration: bool,
 *   canSubmit: bool,
 *   permissions: list<FormsPermission>,
 *   questions: list<FormsQuestion>,
 *   state: 0|1|2,
 *   lockedBy: ?string,
 *   lockedUntil: ?int,
 *   maxSubmissions: ?int,
 *   shares: list<FormsShare>,
 *   submissionCount?: int,
 *   submissionMessage: ?string,
 *   confirmationEmailEnabled: bool,
 *   confirmationEmailSubject: ?string,
 *   confirmationEmailBody: ?string,
 *   confirmationEmailQuestionId: ?int,
 *   allowComments: bool,
 *   shuffleQuestions: bool,
 *   showProgressBar: bool,
 *   headerImage: ?FormsHeaderImage,
 *   deletedAt: ?int,
 *   color: ?string,
 * }
 *
 * @psalm-type FormsImportedForm = array{
 *   form: FormsForm,
 *   labels: list<int>,
 *   droppedKeys: list<string>,
 *   skippedLabels: list<string>,
 * }
 *
 * @psalm-type FormsFormUpdateElement = array{
 *   actions: list<'added'|'removed'|'restored'|'changed'|'moved'>,
 *   element: 'question'|'option',
 *   id: ?int,
 *   correlationId: string,
 *   questionCorrelationId: ?string,
 *   questionType: string,
 *   optionType: ?string,
 *   text: string,
 *   hasAnswers?: bool,
 *   answerCount?: int,
 * }
 *
 * @psalm-type FormsFormUpdate = array{
 *   fingerprint: string,
 *   needsConfirmation: bool,
 *   elements: list<FormsFormUpdateElement>,
 *   settings: list<string>,
 *   warnings: list<'anonymousDisabled'|'anonymousEnabled'|'confirmationRecipientRemoved'|'linkedFileColumnsRemoved'|'maxSubmissionsReached'>,
 *   removedJumps: list<string>,
 *   droppedKeys: list<string>,
 * }
 *
 * @psalm-type FormsTemplate = array{
 *   id: int,
 *   name: string,
 *   title: string,
 *   color: ?string,
 *   headerImage: ?FormsHeaderImage,
 *   parts: list<'confirmationMail'|'datesAndAccess'|'labels'>,
 * }
 *
 * @psalm-type FormsUploadedFile = array{
 *   uploadedFileId: int,
 *   fileName: string,
 *   uploadToken: string,
 * }
 *
 * @psalm-type FormsAppConfigGroup = array{
 *   groupId: string,
 *   displayName: string,
 * }
 *
 * @psalm-type FormsAppConfig = array{
 *   allowPermitAll: bool,
 *   allowPublicLink: bool,
 *   allowCustomPublicShareTokens: bool,
 *   allowShowToAll: bool,
 *   creationAllowedGroups: list<FormsAppConfigGroup>,
 *   restrictCreation: bool,
 *   allowConfirmationEmail: bool,
 *   confirmationEmailRateLimit: int,
 *   isMailConfigured: bool,
 *   allowComments: bool,
 *   allowTrash: bool,
 *   trashRetentionDays: int,
 *   allowPermanentDelete: bool,
 *   hiddenHeaderImages: list<string>,
 *   allowShippedHeaderImages: bool,
 *   canCreateForms: bool,
 * }
 */
class ResponseDefinitions {
}
