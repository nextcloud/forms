<!--
  - SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-only
-->

# Forms Data Structure

**State: Forms v5.3.0 - tbd**

This document describes the Object-Structure, that is used within the Forms App and on Forms API v3. It does partially **not** equal the actual database structure behind.

## Data Structures

### Form

| Property                    | Type                                 | Restrictions                            | Description                                                                                                                      |
| --------------------------- | ------------------------------------ | --------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| id                          | Integer                              | unique                                  | An instance-wide unique id of the form                                                                                           |
| hash                        | 16-char String                       | unique                                  | An instance-wide unique hash                                                                                                     |
| title                       | String                               | max. 256 ch.                            | The form title                                                                                                                   |
| description                 | String                               | max. 8192 ch.                           | The Form description                                                                                                             |
| ownerId                     | String                               |                                         | The nextcloud userId of the form owner                                                                                           |
| ownerDisplayName            | String                               | condensed forms only                    | The display name of the form owner                                                                                               |
| teamId                      | String / null                        | changed as the only key                 | The single ID of the team that owns the form, `null` for a personal form                                                         |
| teamName | String or null | read-only | The name of the team that owns the form, `null` on personal forms. Not part of public forms |
| isOwner | Boolean | read-only | If the current user has the rights of the owner of the form, on a team form also as owner or admin of the team. Not part of public forms |
| canShare | Boolean | read-only | If the current user may create shares of the form. Not part of public forms |
| canTrash | Boolean | read-only | If the current user may move the form to the trash and restore it. Not part of public forms |
| teamFolderPath | String or null | read-only | Where the current user finds the folder of the team in their files. Not part of partial forms and public forms |
| hasTeamFolder | Boolean or null | read-only | If files can be stored in the folder of the team, `null` on personal forms, while the folder is not available, and for users who can neither edit the form nor see its results. Not part of partial forms and public forms |
| submissionMessage           | String                               | max. 2048 ch.                           | Optional custom message, with Markdown support, to be shown to users when the form is submitted (default is used if set to null) |
| confirmationEmailEnabled    | Boolean                              |                                         | If enabled, send a confirmation email to the respondent after submission                                                         |
| confirmationEmailSubject    | String                               | max. 255 ch.                            | Optional confirmation email subject template (supports placeholders)                                                             |
| confirmationEmailBody       | String                               |                                         | Optional confirmation email body template (plain text, supports placeholders)                                                    |
| confirmationEmailQuestionId | Integer                              |                                         | The id of the question belonging to the form, that holds the email address of the respondent                                     |
| created                     | unix timestamp                       |                                         | When the form has been created                                                                                                   |
| access                      | [Access-Object](#access-object)      |                                         | Describing access-settings of the form                                                                                           |
| expires                     | unix-timestamp                       |                                         | When the form should expire. Timestamp `0` indicates _never_                                                                     |
| opens                       | unix-timestamp                       |                                         | From when the form accepts responses. Timestamp `0` indicates _immediately_                                                      |
| isAnonymous                 | Boolean                              |                                         | If Answers will be stored anonymously                                                                                            |
| state                       | Integer                              | [Form state](#form-state)               | The state of the form                                                                                                            |
| lockedBy                    | String                               |                                         | The user ID for who has exclusive edit access at the moment, `null` with `lockedUntil` `0` while the files of the form are moved |
| lockedUntil                 | unix timestamp                       |                                         | When the form lock will expire, `0` for a lock that does not expire                                                              |
| favorite                    | Boolean                              | condensed forms only                    | If the current user marked the form as favorite                                                                                  |
| labels                      | Array of Integer                     | condensed forms only                    | IDs of the current user's [labels](#label) on the form                                                                           |
| submitMultiple              | Boolean                              |                                         | If users are allowed to submit multiple times to the form                                                                        |
| allowEditSubmissions        | Boolean                              |                                         | If users are allowed to edit or delete their response                                                                            |
| showExpiration              | Boolean                              |                                         | If the expiration date will be shown on the form                                                                                 |
| shuffleQuestions            | Boolean                              |                                         | If respondents get the questions in a random order, see [Shuffled question order](#shuffled-question-order)                      |
| showProgressBar             | Boolean                              |                                         | If respondents see which page of their path they are on, see [Progress bar](#progress-bar)                                       |
| headerImage                 | Object / null                        |                                         | The image shown above the title, see [Header image](#header-image)                                                               |
| deletedAt                   | unix timestamp / null                |                                         | When the form was moved to the trash, `null` if it is not in the trash, see [Trash](#trash)                                      |
| color                       | String / null                        |                                         | Colour of the form as `#rrggbb`, read-only: the dominant colour of its header image, or else the colour an avatar of its title gets |
| canSubmit                   | Boolean                              |                                         | If the user can Submit to the form, i.e. calculated information out of `submitMultiple` and existing submissions.                |
| permissions                 | Array of [Permissions](#permissions) | Array of permissions regarding the form |
| questions                   | Array of [Questions](#question)      |                                         | Array of questions belonging to the form                                                                                         |
| shares                      | Array of [Shares](#share)            |                                         | Array of shares of the form, empty unless the current user may edit the form                                                     |
| shareTypes                  | Array of Integer                     | condensed forms only                    | The distinct types of the form's [shares](#share), empty unless the current user owns the form                                   |
| submissions                 | Array of [Submissions](#submission)  |                                         | Array of submissions belonging to the form                                                                                       |
| submissionCount             | Integer                              |                                         | Number of submissions to the form                                                                                                |
| submissionMessage           | String                               |                                         | Message to show after a submission                                                                                               |

```
{
  "id": 3,
  "hash": "em4djk8B9BpXnkYG",
  "title": "Form 1",
  "description": "Description Text",
  "ownerId": "jonas",
  "teamId": null,
  "confirmationEmailEnabled": false,
  "confirmationEmailSubject": null,
  "confirmationEmailBody": null,
  "confirmationEmailQuestionId": null,
  "created": 1611240961,
  "access": {},
  "expires": 0,
  "opens": 0,
  "isAnonymous": false,
  "submitMultiple": true,
  "allowEditSubmissions": false,
  "showExpiration": false,
  "shuffleQuestions": false,
  "showProgressBar": false,
  "headerImage": null,
  "color": "#0082c9",
  "canSubmit": true,
  "permissions": [
    "edit",
    "results",
    "submit"
  ],
  "questions": [],
  "state": 0,
  "lockedBy": null,
  "lockedUntil": null,
  "shares": []
  "submissions": [],
  "submissionCount": 0,
  "submissionMessage": "string"
}
```

#### Trash

Deleting a form moves it to its owner's trash, unless an admin turned the trash off in the Forms admin settings (`allowTrash`). A form in the trash keeps its state, questions, shares and submissions, but it is not listed, not found by the API and its share links show "Form not found", except to its owner and users who may edit it, who get a notice instead. Only the owner can restore it, or delete it permanently. For a team form, see [Team forms](#team-forms). The owner can also delete a form permanently without moving it to the trash first, unless an admin turned that off (`allowPermanentDelete`, on by default and always on while the trash is off). A background job deletes it permanently `trashRetentionDays` days (default 30) after `deletedAt` (1 to 3650 days; a larger value counts as 3650, a smaller value or one that is not a number as 30); the setting is read on every run, so changing it also applies to forms already in the trash. A user data export (`user_migration`) carries the forms in the trash with their `deletedAt` in `forms/trash.json`, apart from the other forms in `forms/forms.json`; importing it puts them back into the trash with the time they had left. Versions before Forms 6.0 do not read that file and leave them out.

#### Form state

The form state is used for additional states, currently following states are defined:

| Value | Meaning                                                                                  |
| ----- | ---------------------------------------------------------------------------------------- |
| 0     | Form is active and open for new submissions                                              |
| 1     | Form is closed and does not allow new submissions                                        |
| 2     | Form is archived, it does not allow new submissions and can also not be modified anymore |

### Question

| Property      | Type                              | Restrictions                  | Description                                                                                                                  |
| ------------- | --------------------------------- | ----------------------------- | ---------------------------------------------------------------------------------------------------------------------------- |
| id            | Integer                           | unique                        | An instance-wide unique id of the question                                                                                   |
| correlationId | String                            | unique within form; read-only | UUID v7 identifying the question across form copies and exports; kept by a copy of the question unless the form holds it or the `correlationId` of one of its options already, see [Copy questions](API_v3.md#copy-questions) |
| formId        | Integer                           |                               | The id of the form, the question belongs to                                                                                  |
| order         | Integer                           | unique within form; _not_ `0` | The order of the question within that form. Value `0` indicates deleted questions within database (typ. not visible outside) |
| type          | [Question-Type](#question-types)  |                               | Type of the question                                                                                                         |
| isRequired    | Boolean                           |                               | If the question is required to fill the form                                                                                 |
| text          | String                            | max. 2048 ch.                 | The question-text                                                                                                            |
| name          | String                            | see [Technical names](#technical-names) | Optional technical name of the question, e.g. used as HTML name attribute; empty for none                          |
| options       | Array of [Options](#option)       |                               | Array of options belonging to the question. Only relevant for question-type with predefined options.                         |
| extraSettings | [Extra Settings](#extra-settings) |                               | Additional settings for the question.                                                                                        |

```
{
  "id": 1,
  "correlationId": "0193b8e2-4c1a-7d2e-9f3b-6a2c41d0e1f5",
  "formId": 3,
  "order": 1,
  "type": "dropdown",
  "isRequired": false,
  "text": "Question 1",
  "name": "firstname",
  "options": [],
  "extraSettings": {}
}
```

The `correlationId` of questions and options identifies an element only within one form and its copies. Imports keep the values of the imported file if they are UUIDs in lowercase and unique within the form, and replace all others, including upper-case, nil and duplicate values, with new ones. As imported values are kept, it is no identity or ownership key: look elements up by it only inside a form that access was already checked for.

### Option

Options are predefined answer-possibilities corresponding to questions with appropriate question-type.

| Property      | Type                          | Restrictions                  | Description                                                                                              |
| ------------- | ----------------------------- | ----------------------------- | -------------------------------------------------------------------------------------------------------- |
| id            | Integer                       | unique                        | An instance-wide unique id of the option                                                                 |
| correlationId | String                        | unique within form; read-only | UUID v7 identifying the option across form copies and exports; kept by a copy of its question unless the form holds the `correlationId` of the question or of one of its options already |
| questionId    | Integer                       |                               | The id of the question, the option belongs to                                                            |
| order         | Integer                       |                               | The order of the option                                                                                  |
| text          | String                        | max. 1024 ch.                 | The option-text                                                                                          |
| name          | String                        | see [Technical names](#technical-names) | Optional technical name of the option; empty for none                                          |
| optionType    | [Option Types](#option-types) |                               | The visual/semantic type of the option.                                                                  |
| media         | Object / null                 |                               | The image shown with the option, see [Media](#media); only on `multiple` and `multiple_unique` questions |

```
{
  "id": 1,
  "correlationId": "0193b8e2-4c1a-7d2e-9f3b-6a2c41d0e1f6",
  "questionId": 1,
  "order": 1,
  "text": "Option 1",
  "name": "",
  "optionType": "choice",
  "media": null
}
```

For `datepoll`, `text` is a Unix timestamp in seconds, or a date `YYYY-MM-DD` when `extraSettings.allDay` is `true`. Slots are unique and ordered by time. A slot with a time is a moment and has no timezone of its own. The question stores the timezone the slots are planned in, `extraSettings.timeZone`: the editor shows the slots in it and reads typed times in it, so the slots keep their hours when the form is edited from another timezone. Changing it keeps the moments of the slots and shows them in the new timezone. The form shows each slot in the timezone of the person filling it in, and a respondent can pick another timezone to show the slots in. That choice only changes the display and is not stored. A poll of whole days (`extraSettings.allDay`) has no timezone: a day is the same day everywhere.

### Share

A share-object describes a single share of the form.
| Property | Type | Restrictions | Description |
|-------------|-----------------|--------------|-------------|
| id | Integer | unique | An instance-wide unique id of the share |
| formId | Integer | | The id of the form, the share belongs to |
| shareType | NC-IShareType (Int) | `IShare::TYPE_USER = 0`, `IShare::TYPE_GROUP = 1`, `IShare::TYPE_LINK = 3` | Type of the share. Thus also describes how to interpret shareWith. |
| shareWith | String | | User/Group/Hash - depending on the shareType |
| displayName | String | | Display name of share-target. |
| createdBy | String or null | read-only | The userId of the user who created the share on a form owned by a team, `null` for the owner of the form |
| canEdit | Boolean | read-only | If the current user may change or delete the share |
| createdByFormerMember | Boolean | read-only | If the user who created the share is no member of the team that owns the form any more, or their account was deleted. Only sent to the owner and admins of that team |
| creatorDisplayName | String or null | read-only | The display name of the user who created the share if `createdByFormerMember` is `true`, `null` if their account was deleted. Only sent to the owner and admins of the team that owns the form |
| readOnlyAnswers | Object or null | only for `shareType: IShare::TYPE_LINK = 3` (link shares) | The answers respondents who use the link cannot change, by question id and in the format of a submission, see [Read-only answers](Prefilled_links.md#read-only-answers) |
| invalidReadOnlyAnswers | Array of Integers | only with `readOnlyAnswers` in `GET /api/v3/forms/{formId}` | The ids of the questions whose read-only answer is not valid anymore. The link takes no submissions while there are any. |

### Team forms

A form with a `teamId` belongs to a team. What its members may do depends on their role in the team; members of a group or team that is a member itself have the role of that group or team.

| Role | Rights |
|------|--------|
| Owner, admin | Everything the owner of a personal form may do, except changing `ownerId` |
| Moderator | The rights of a member, and deleting responses |
| Member | Edit the form, see and export its results, see all shares, create shares, and change or delete the shares they created |

- Members can only grant permissions they have themselves.
- The share with the team that owns the form is created with the form and cannot be changed or deleted.
- A form can be moved from its owner to a team, between teams and out of a team with `teamId` (see [Update form properties](API_v3.md#update-form-properties)). Whoever creates, moves or copies a form into a team stays its creator while the form is in that team.
- The member who brought the form into the team may move it to the trash and restore it. Only the owner and admins may delete it permanently.
- The owner and admins can also create, rename and delete forms of the team on the page of the team. Deleting there moves a form to the trash unless an admin turned the trash off.
- Shares stay when the member who created them leaves the team or gets another role. The owner and admins see which shares were created by former members.
- While the files of a form are being moved, the form is locked. Shares can still be deleted, permissions of shares removed, and the form moved to the trash and restored.
- Users outside the team have the permissions of their shares. They cannot share the form, not even with the `edit` permission.
- Uploaded files are stored in the `Forms` folder of the team folder, and the linked results file and the shared files used as header image or media have to be in the team folder as well.
- Without a team folder, file questions cannot be added and no results file can be linked. A form that already has a file question takes no answers until the team has a team folder again.
- The uploaded files of responses, questions and forms that are deleted while the team has no team folder stay in its former folder. They are there again if that folder becomes the folder of the team again, and have to be deleted by hand.
- `ownerId` follows the owner of the team. If that is no user of the server, it is the user with the highest role in the team.
- When the team is deleted, its forms are deleted permanently with their responses, also those in the trash. When the account of the user in `createdBy` is deleted, `createdBy` is `null` and only the owner and admins manage what that user created. Public links of that user that do not work, as the account is disabled and the shares of disabled accounts are hidden, are deleted then, and also when the form is moved to where that user is no member.
- While the Teams app is disabled or does not answer, only the user in `ownerId` has the rights of the owner, and members have none beyond their other shares.

### Label

A label a user created to group forms in the navigation, or the position of a built-in navigation section. Labels are personal: only their user sees them.
| Property | Type | Restrictions | Description |
|----------|---------|---------------------|-------------|
| id | Integer | unique | An instance-wide unique id of the label |
| name | String | 1 to 64 characters, unique per user ignoring case; empty for built-in sections | Name of the label |
| type | String | `custom`, `favorites`, `owned` or `shared` | `custom` for a label of the user, otherwise the built-in section "Favorites", "Your forms" or "Shared with you" |
| collapsed | Boolean | | Whether the user collapsed the section in the navigation |

### Submission

A submission-object describes a single submission by a user to a form.
| Property | Type | Restrictions | Description |
|-------------|-----------------|--------------|-------------|
| id | Integer | unique | An instance-wide unique id of the submission |
| formId | Integer | | The id of the form, the submission belongs to |
| userId | String | | The nextcloud userId of the submitting user. If submission is anonymous, this contains `anon-user-<hash>` |
| timestamp | unix timestamp | | When the user submitted, or last edited the submission |
| answers | Array of [Answers](#answer) | | Array of the actual user answers, belonging to this submission.
| answersByKey | Object | read-only | The answers by the [key](#answer-keys) of their question; not in the responses of a public link share
| userDisplayName | String | | Display name of the nextcloud-user, derived from `userId`. Contains `Anonymous user` if submitted anonymously. Not stored in DB.

```
{
  "id": 5,
  "formId": 3,
  "userId": "jonas",
  "timestamp": 1611274433,
  "answers": [],
  "answersByKey": {},
  "userDisplayName": "jonas"
}
```

### Answer

The actual answers of users on submission.

| Property     | Type    | Restrictions  | Description                                          |
| ------------ | ------- | ------------- | ---------------------------------------------------- |
| id           | Integer | unique        | An instance-wide unique id of the submission         |
| submissionId | Integer |               | The id of the submission, the answer belongs to      |
| questionId   | Integer |               | The id of the question, the answer belongs to        |
| questionName | String  |               | The technical name that was assigned to the question |
| questionCorrelationId | String | read-only | The correlation ID of the question |
| optionCorrelationId | String | read-only; optional | The correlation ID of the chosen option, for `multiple`, `multiple_unique` and `dropdown` answers that match an option |
| text         | String  | max. 4096 ch. | The actual answer text, the user submitted           |

```json
{
	"id": 5,
	"submissionId": 5,
	"questionId": 1,
	"questionName": "preference",
	"questionCorrelationId": "0193b8e2-4c1a-7d2e-9f3b-6a2c41d0e1f6",
	"optionCorrelationId": "0193b8e2-4c1a-7d2e-9f3b-6a2c41d0e1f8",
	"text": "Option 2"
}
```

For a `datepoll` question, `text` is one JSON object. Each key is a slot id and each value is `yes`, `no`, or `maybe`, for example `{"10":"yes","11":"no"}`.

### Answer keys

`answersByKey` of a submission and of the `FormSubmittedEvent` webhook payload maps the key of each answered question to a list with one value per answer. The key of a question or option is its [technical name](#technical-names) where it is set, follows the rule and is unique, else its correlation ID.

- `multiple`, `multiple_unique` and `dropdown`: the key of the chosen option; `{"deleted": "<text>"}` for an answer whose option was deleted since, with the text of the option at the time of the answer; or `{"other": "<text>"}` for an answer without option: an "Other" answer, or an older answer whose text matched none of the options when answers were first linked to their options.
- `grid`, `ranking` and `datepoll`: the stored answer with the option ids replaced by option keys, for example `["first", "second"]` for a ranking or `{"<slot key>": "yes"}` for a date poll. Options deleted since are left out, as these answers keep no text of their options, and an answer left without any option is left out as well.
- All other questions: the answer text.

```json
{
	"email": ["jane@example.com"],
	"colour": ["red", { "other": "teal" }],
	"0193b8e2-4c1a-7d2e-9f3b-6a2c41d0e1f9": ["Some text"]
}
```

The `FormSubmittedEvent` webhook payload carries `answers` and `answersByKey` with every answer of the submission, also of anonymous forms and including the names and file ids of uploaded files. Only administrators, and users the administrator delegated the webhooks setting to, can register webhooks; the webhooks app keeps each payload in a background job until it is delivered. As a background job takes at most 32000 characters of JSON, texts of answers in a longer payload are cut to 2048 characters, ending with `…`, and halved down to 128 until the payload fits; Forms logs this as an error. A payload that does not fit even then is not delivered, which is logged as well.

## Permissions

Array of permissions, the user has on the form. Permissions are named by resp. routes on frontend.
| Permission | Description |
| ---------------|-------------|
| edit | User is allowed to edit the form |
| results | User is allowed to access the form results |
| results_delete | User is allowed to delete form submissions |
| submit | User is allowed to submit to the form |
| embed | only for `shareType: IShare::TYPE_LINK = 3` (link shares): allow [embedding](Embedding.md) |
| results_summary | only for `shareType: IShare::TYPE_LINK = 3` (link shares): anyone with the link can see the summary of the responses to choice, dropdown, linear scale, ranking and grid questions |
| results_responses | only for `shareType: IShare::TYPE_LINK = 3` (link shares) together with `results_summary`: anyone with the link can also see every response, with the display names of logged-in respondents, and the answers to all questions except file uploads |

## Access Object

Defines some extended options of sharing / access
| Property | Type | Description |
|------------------|-----------|-------------|
| permitAllUsers | Boolean | All logged in users of this instance are allowed to submit to the form |
| showToAllUsers | Boolean | Only active, if permitAllUsers is true - Show the form to all users on appNavigation |

```
{
  "permitAllUsers": false,
  "showToAllUsers": false
}
```

### Technical names

Questions and options can have an optional technical name, a readable alias for integrations, like the technical names of Tables columns. A name is never an identifier: it can change at any time, and the correlation ID stays the identifier.

- Empty means no name, and is the default.
- A name starts with a lowercase letter and only contains lowercase letters, numbers, and underscores, at most 200 characters.
- Question names are unique within a form. Option names are unique within their question, across its options, rows and columns. `other` is reserved for option names. Options of a `datepoll` question have no names.
- Names stored before these rules stay until they are edited, even if they break the rule. A name that more than one question of a form uses is kept by the oldest of them; the others get the first free suffix `_2`, `_3`, … on upgrade.
- A cloned or copied question keeps its name unless the form uses it already, deleted questions included; then the name gets the first free suffix `_2`, `_3`, …, shortened to 200 characters. Copied forms keep the names as they are. Imported forms keep the names that follow the rules, are not reserved and are not used twice among their siblings, and drop the others.

## Question Types

Currently supported Question-Types are:

| Type-ID           | Description                                                                                                                                                                       |
| ----------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `multiple`        | Typically known as 'Checkboxes'. Using pre-defined options, the user can select one or multiple from. Needs at least one option available.                                        |
| `multiple_unique` | Typically known as 'Radio Buttons'. Using pre-defined options, the user can select exactly one from. Needs at least one option available.                                         |
| `dropdown`        | Similar to `multiple_unique`, but rendered as dropdown field.                                                                                                                     |
| `short`           | A short text answer. Single text line                                                                                                                                             |
| `long`            | A long text answer. Multi-line supported                                                                                                                                          |
| `date`            | Showing a dropdown calendar to select a date.                                                                                                                                     |
| `datepoll`        | The creator proposes date and time slots. Respondents vote yes, no, or maybe on each slot. Needs at least one slot. |
| _`datetime`_      | _deprecated: No longer available for new questions. Showing a dropdown calendar to select a date **and** a time._                                                                 |
| `time`            | Showing a dropdown menu to select a time.                                                                                                                                         |
| `file`            | One or multiple files. It is possible to specify which mime types are allowed                                                                                                     |
| `linearscale`     | A linear or Likert scale question where you choose an option that best fits your opinion. Sub types (set via `questionType`): `rating` (1 to N scale drawn as icons) and `promoter` (0 to 10 Net Promoter Score scale). |
| `color`           | A color answer, hex string representation (e. g. `#123456`)                                                                                                                       |
| `ranking`         | Using pre-defined options, the user ranks them from most to least preferred. Needs at least one option available. Answers are stored in ranked order (one answer row per option). |
| `grid`            | A two-dimensional selection matrix built from `rows` and `columns`, where each cell is a `checkbox`, `number` or `radio` input (set via `questionType`).                          |
| `content`         | A content block without an answer: its title, its description and optionally one image, video or audio item (see [Media](#media)). Submissions must not answer it, and exports leave it out. |
| `section`         | A structural element to group questions into sections. It cannot be answered and has no options.                                                                               |

### Sections

Once a form has a section, every question is in a section: the form starts with a section, and each question belongs to the section before it.

- A request that would put more questions before the first section is rejected, see [Create a new question](API_v3.md#create-a-new-question) and [Reorder questions](API_v3.md#reorder-questions). To add the first section below existing questions, first insert a section at position 1, so that it holds them. The editor does this by itself and leaves the title of that section empty.
- Deleting the first section moves the next section up to its place, so the questions of the deleted section join the next section. Deleting any other section lets its questions join the section before it. Deleting the only section leaves a form without sections.
- A form whose questions were stored before the first section by an earlier version keeps them there, and requests that do not add to them keep working.

### Shuffled question order

With `shuffleQuestions` set, the submit page shows each respondent the questions in a random order; the stored order, the results and the exports do not change.

- Sections keep their order and questions never move to another section. A form without sections counts as one section, and so do questions stored before the first section.
- A section is shuffled only if none of its questions and content blocks has a jump (`goTo` or `next`, see [Jumps](#jumps)) and no content block stands between two of its questions. Content blocks at the beginning or the end of a section keep their place. The section's own `next` does not prevent shuffling.
- The server stores the setting only: in a shuffled section the questions on a respondent's path do not depend on their order, so submissions are validated against the stored order.

### Progress bar

With `showProgressBar` set, the submit page of a form with sections shows "Page X of Y" and a progress bar next to its buttons. Each page is one section of the respondent's path: sections that jumps skip do not count, so the number of pages follows the answers. A form without sections has a single page and shows no progress bar; the setting is kept for when sections are added again.

### Header image

`headerImage` of a form holds the image shown above its title to respondents, on public share links and in embedded forms, and in the editor:

```json
"headerImage": {
  "url": "https://cloud.example.com/s/Ab12Cd34",
  "alt": "Our team at the summer party"
}
```

Or the same with an image of the [Header image library](#header-image-library), by its file name instead of `url`:

```json
"headerImage": {
  "library": "nextcloud-party.webp",
  "alt": "Balloons on a purple to pink gradient"
}
```

- `url` is the public share link of an image file on this instance (or its download address) that can be downloaded without a password, as for an image in [Media](#media), that the instance can make previews of (for example PNG, JPEG or WebP, but not SVG; it is shown as a still preview, so an animated GIF shows its first frame). The server checks it whenever `headerImage` is saved with a new `url` and keeps the stored `url` without checking it again.
- `library` is the file name of an image of the header image library; it cannot be combined with `url`.
- `alt` is the description for screen readers, a string or `null`; without it the image counts as decorative.
- `editable` is only part of a `headerImage` with `url` in the form sent to users who can edit the form: `true` when the share link of the image also allows changing, adding or deleting files, `false` otherwise. Like `editable` in [Media](#media), the server checks it with the current permissions of the share whenever it sends the form; it is not stored, and a value sent with `headerImage` is ignored.
- `null` removes the header image. Other keys, values of other types, a `url` longer than 2048 or an `alt` longer than 1024 characters, any other address and a `library` the library has no image of, or one an admin hid, are rejected with 400 "Invalid headerImage".
- Like the share pages, the server counts share links of this instance that lead to no such image per requesting address, and rejects further ones with 429 once the address reaches the limit of the instance.
- A copy of the form keeps the header image; the results and the exports do not show it.

### Header image library

Forms ships images that editors can pick as header image, and admins add their own in the Forms admin settings. Both are listed by `GET /api/v3/header-images` (see [List the header image library](API_v3.md#list-the-header-image-library)):

| Property | Type    | Description                                                                                                         |
| -------- | ------- | ------------------------------------------------------------------------------------------------------------------- |
| name     | String  | The file name, stored as `headerImage.library`                                                                      |
| title    | String  | The title shown in the picker: in the language of the user for shipped images, as the admin set it for uploads    |
| alt      | String  | A description for screen readers, as `title`; empty if the admin set none for an upload; the picker prefills `alt` with it |
| shipped  | Boolean | Whether Forms ships the image; admins uploaded the others                                                           |

`/index.php/apps/forms/header-images/{name}` serves each image without login, so it shows in the app, on public share links and in embedded forms; `/index.php/apps/forms/header-images/{name}/preview` serves a copy of 800 pixels wide that the picker shows (an uploaded image of at most that width serves itself). A form whose library image is no longer available shows no header image. The authorship and licence of the shipped images are recorded in `REUSE.toml`.

- File names are one namespace for shipped and uploaded images: an upload under a name the library already has is rejected. A form refers to an image by its file name only, so a form file naming `team.png` shows whatever image of that name the instance it is imported into has.
- Admins can hide shipped images: a hidden image is no longer listed for the picker and is rejected like an unknown one when a form is saved with it as a new header image or imported. Forms showing it keep it, and can still change its description, until their header image is changed.
- Uploads are JPEG, PNG, GIF or WebP images, checked by their content, whose file name ends in an extension of their type; SVG is not accepted. JPEG and PNG images are decoded and encoded again in their type (JPEG at quality 90), which drops their metadata such as GPS positions, and scaled down to 4096 pixels wide. GIF and WebP images are stored as uploaded. Images of more than 25 megapixels are rejected; otherwise only the upload limit of PHP applies. Images wider than 800 pixels get a copy of that width for the picker, in their type (the first frame of a GIF).
- An upload's title is its file name without extension until an admin sets one with its description for screen readers; see [Describe an image of the header image library](API_v3.md#describe-an-image-of-the-header-image-library).
- Exports of a form, such as the user migration, carry a library image by its file name only, not the image itself. Importing a form keeps `headerImage.library` only if the instance has an image of that name that its admin did not hide; otherwise the form is imported without header image, as with a share link that does not lead to an image of the instance.
- Deleting an uploaded image removes it from every form that shows it; `GET /api/v3/header-images/{name}/usage` tells how many forms that are.

## Extra Settings

Optional extra settings for some [Question Types](#question-types). How the restrictions (lengths, numbers, required texts) behave for form owners and respondents is described in [Restrictions](./Restrictions.md).

| Extra Setting           | Question Type                                  | Type             | Values                                      | Description                                                                 |
| ----------------------- | ---------------------------------------------- | ---------------- | ------------------------------------------- | --------------------------------------------------------------------------- |
| `allowOtherAnswer`      | `multiple, multiple_unique`                    | Boolean          | `true/false`                                | Allows the user to specify a custom answer                                  |
| `shuffleOptions`        | `dropdown, multiple, multiple_unique, ranking` | Boolean          | `true/false`                                | The list of options should be shuffled                                      |
| `optionsLimitMax`       | `multiple`                                     | Integer          | -                                           | Maximum number of options that can be selected                              |
| `optionsLimitMin`       | `multiple`                                     | Integer          | -                                           | Minimum number of options that must be selected                             |
| `validationType`        | `short`                                        | string           | `null, 'phone', 'email', 'url', 'regex', 'number'` | Custom validation for checking a submission; `url` accepts `http` and `https` addresses |
| `validationRegex`       | `short`                                        | string           | regular expression                          | if `validationType` is 'regex' this defines the regular expression to apply |
| `lengthMin`             | `short, long, multiple, multiple_unique`                                  | Integer          | `1` to `4096`                               | Minimum number of characters of the answer; for `short` only without `validationType`; for `multiple` and `multiple_unique` the length of the "Other" answer text |
| `lengthMax`             | `short, long, multiple, multiple_unique`                                  | Integer          | `1` to `4096`                               | Maximum number of characters of the answer, not below `lengthMin`; for `short` only without `validationType`; for `multiple` and `multiple_unique` the length of the "Other" answer text |
| `numberMin`             | `short`                                        | Number           | -                                           | Lowest number accepted, only with `validationType` 'number'                 |
| `numberMax`             | `short`                                        | Number           | -                                           | Highest number accepted, not below `numberMin`, only with `validationType` 'number' |
| `numberExclude`         | `short`                                        | Boolean          | `true`                                      | Reject the numbers from `numberMin` to `numberMax` instead of accepting only them (*not between*, or *not equal* if both are the same); with `numberMin` only it accepts numbers less than it, with `numberMax` only numbers greater than it; needs at least one |
| `numberInteger`         | `short`                                        | Boolean          | `true`                                      | Accept whole numbers only, only with `validationType` 'number'; a range from `numberMin` to `numberMax` must then contain a whole number |
| `textContains`          | `short`                                        | string           | `1` to `4096` characters                    | Text the answer must contain, ignoring case; only without `validationType`, not longer than `lengthMax` and not containing `textNotContains` |
| `textNotContains`       | `short`                                        | string           | `1` to `4096` characters                    | Text the answer must not contain, ignoring case; only without `validationType`, not part of `textContains` |
| `allowedFileTypes`      | `file`                                         | Array of strings | `'image', 'x-office/document'`              | Allowed file types for file upload                                          |
| `allowedFileExtensions` | `file`                                         | Array of strings | `'jpg', 'png'`                              | Allowed file extensions for file upload                                     |
| `maxAllowedFilesCount`  | `file`                                         | Integer          | -                                           | Maximum number of files that can be uploaded, 0 means no limit              |
| `maxFileSize`           | `file`                                         | Integer          | -                                           | Maximum file size in bytes, 0 means no limit                                |
| `dateMax`               | `date`                                         | string / Integer | -                                           | Maximum allowed date to be chosen (as `YYYY-MM-DD` string, or Unix timestamp) |
| `dateMin`               | `date`                                         | string / Integer | -                                           | Minimum allowed date to be chosen (as `YYYY-MM-DD` string, or Unix timestamp) |
| `dateRange`             | `date`                                         | Boolean          | `true/false`                                | The date picker should query a date range                                   |
| `allowMaybe`            | `datepoll`                                     | Boolean          | `true/false`                                | Allow a `maybe` vote. When omitted or false, maybe is not offered              |
| `yesLimitPerPerson`     | `datepoll`                                     | Integer / null   | -                                           | Maximum number of `yes` votes one person can give. Empty means unlimited       |
| `yesLimitPerSlot`       | `datepoll`                                     | Integer / null   | -                                           | Maximum number of `yes` votes one slot can receive. Empty means unlimited      |
| `timeZone`              | `datepoll`                                     | string           | IANA timezone, e.g. `Europe/Berlin`         | Timezone the slots are planned in. The editor shows and takes the slot times in it. Stored with the first saved slot, in the timezone of the browser of the person editing; an unknown timezone is rejected |
| `allDay`                | `datepoll`                                     | Boolean          | `true/false`                                | Slots are whole days without a time, stored as `YYYY-MM-DD`. Can only change while the question has no options |
| `timeMax`               | `time`                                         | string           | -                                           | Maximum allowed time to be chosen (as `HH:mm` string)                       |
| `timeMin`               | `time`                                         | string           | -                                           | Minimum allowed time to be chosen (as `HH:mm` string)                       |
| `timeRange`             | `time`                                         | Boolean          | `true/false`                                | The time picker should query a time range                                   |
| `optionsLowest`         | `linearscale`                                  | Integer          | `0, 1`                                      | Set the lowest value of the scale, default: `1`; always `1` for the `rating` sub type, always `0` for the `promoter` sub type |
| `optionsHighest`        | `linearscale`                                  | Integer          | `2, 3, 4, 5, 6, 7, 8, 9, 10`                | Set the highest value of the scale, default: `5`; always `10` for the `promoter` sub type |
| `optionsLabelLowest`    | `linearscale`                                  | string           | -                                           | Set the label of the lowest value, default: `'Strongly disagree'`, `'Not at all likely'` for the `promoter` sub type; not allowed for the `rating` sub type |
| `optionsLabelHighest`   | `linearscale`                                  | string           | -                                           | Set the label of the highest value, default: `'Strongly agree'`, `'Extremely likely'` for the `promoter` sub type; not allowed for the `rating` sub type |
| `columns`               | `grid`                                         | Array            | -                                           | Array of column identifiers / labels for grid questions                     |
| `rows`                  | `grid`                                         | Array            | -                                           | Array of row identifiers / labels for grid questions                        |
| `questionType`          | `grid`                                         | String           | `checkbox`, `number`, `radio`               | Type of cell for grid questions (checkbox, numeric input, or radio)         |
| `questionType`          | `linearscale`                                  | String           | `rating`, `promoter`                        | Sub type, fixed at creation; `rating` is a 1 to N scale drawn as icons, `promoter` is a 0 to 10 scale whose results show the promoter score; absent for a plain scale |
| `ratingIcon`            | `linearscale` with `questionType` `rating`     | string           | `'star', 'heart', 'thumb'`                  | Set the icon of the rating, default: `'star'`                               |
| `goTo`                  | `dropdown, linearscale, multiple_unique`       | Array            | see [Jumps](#jumps)                         | Where to go next for an answer                                              |
| `next`                  | `color, content, date, datepoll, file, grid, long, multiple, ranking, section, short, time` | String | question correlation ID, `'submit'` | Where to go after the question or, on a section, after the section, see [Jumps](#jumps) |
| `media`                 | all                                            | Object / null    | see [Media](#media)                         | The image, video or audio item shown below the description                  |
| `hidden`                | all                                            | boolean          | `true/false`                                | Whether the submit view hides the question, see [Hidden questions](#hidden-questions) |

### Jumps

An answer can lead to a later question or to the end of the form, as in Microsoft Forms. The form stays a flat list of questions.

- `goTo` is a list of jumps per answer: `{"option": "0193ab7e-…", "target": "0193ab7f-…"}` for an option, `{"other": true, "target": "submit"}` for the answer "Other", `{"value": 4, "target": "0193ab7f-…"}` for a value of a linear scale. There is at most one jump per answer. A `value` is an integer from 0 to 10, the range of all scales. When a question is updated, or its form imported, the server removes the jumps for values outside the scale of the question; on update the response header `X-Forms-Adjusted` then holds `removed-jumps` with the id of the question.
- `next` is one target after the whole question; on a checkbox question it applies whichever options are checked.
- A question has either jumps per answer or one jump after the question, depending on its type: `goTo` only on `dropdown`, `linearscale` and `multiple_unique`, `next` only on the other types listed above. Sending `next` on a question type with `goTo`, or `goTo` on a question type with `next`, is rejected with 400 "Invalid extraSettings". An answer without a `goTo` entry leads to the following question.
- A target is the `correlationId` of a later question of the same form or `"submit"` for the end of the form, and `option` is the `correlationId` of an option of the question, both in canonical lowercase form. Database ids are rejected as invalid `extraSettings` (400), as are correlation IDs of questions that are not in the form, while those of deleted questions of the form are accepted. Updating a question removes its jumps for options that are not options of the question; the response header `X-Forms-Adjusted` then holds `removed-jumps` with the id of the question.
- Jumps never go back: the server removes jumps to the question itself or to an earlier question when a question is updated, reordered or copied, and when a form is imported; importing a form also drops `goTo` or `next` on question types without it. Updating, reordering and copying a question still succeed with their usual status, and the payload keeps its shape: a reorder adds the new `extraSettings` of the questions concerned, and a copied question is returned with its reduced `extraSettings`. The response header `X-Forms-Adjusted` lists the questions that lost jumps, e.g. `removed-jumps=(3 7)`, see [Adjustments by the server](API_v3.md#adjustments-by-the-server).
- In a form with sections, a jump also never goes into the middle of another section: it goes to a later question of its own section, to a later section or to the end of the form. The server removes other jumps in the same cases as backward jumps, and inserting or cloning a section at a position removes the jumps of other questions that would go into its middle, with the header `X-Forms-Adjusted` listing them.
- Deleting an option removes the jumps of the question for that option; the response header `X-Forms-Adjusted` then holds `removed-jumps` with the id of the question.
- Saving a question rejects jumps with an invalid structure with 400, as any invalid `extraSettings`. Copying a form keeps its jumps, as the copy keeps the correlation IDs of its questions and options, except jumps to questions that are not copied, such as deleted ones. Copying questions moves their jumps per option to the options of the copies, points jumps between copied questions at the copies, keeps the targets that are questions of the form and removes the others. Importing a form keeps the jumps whose target and option are in the imported form, and drops the others and jumps per answer with an invalid structure. The path walks ignore malformed entries.
- Only the deprecated `datetime` accepts neither `goTo` nor `next` (400).
- A jump of the answer "Other" is for `multiple_unique` questions, as dropdowns have no answer "Other", and only matches while `allowOtherAnswer` is on.
- `next` also applies when the question is left unanswered.
- `next` on a section is where respondents go after the section, as "After this section go to" in Microsoft Forms: the correlation ID of a later section or `"submit"`; other targets are removed like other disallowed jumps. It applies when the path leaves the section towards the following section or the end of the form, so a jump of an answer out of the section wins over it, while a jump within the section still ends at it.

The respondent's path starts at the first question and follows these targets. At a question that has no answer yet and a jump per answer past the following question, a jump of the answer "Other" only while `allowOtherAnswer` is on, the path leaves the section: the questions after it in its section appear once it is answered, as in Microsoft Forms, and the path goes on with the `next` target of the section, else with the following section, else it ends. If such a question is optional and left empty, the form can be submitted without the questions after it in its section, and in a form without sections without any question after it. The first value of an answer decides; an answer names an option by its id, which the path matches to the `option` of a jump through the option's correlation ID. Answers to questions the submit view does not show, such as questions without a title, do not count. A target that is not a later question of the form, for example after the target was deleted, counts as the following question, and a jump of an option that no longer exists never matches. Questions off the path are skipped: answers to them are ignored, and their required flag does not apply. Editing a submission replaces all its stored answers, so answers to questions that are skipped now are removed.

### Media

The extra setting `media` of a question of any type holds one image, video or audio item, shown below the question's description:

```json
"media": {
  "url": "https://cloud.example.com/s/Ab12Cd34",
  "alt": "Rock formation under a starry night sky",
  "type": "image"
}
```

- `url` is the `http` or `https` address of the item, `alt` its description for screen readers (images, and the players of shared videos and audio) or the text of the link to it (YouTube and Vimeo videos and other addresses). Both are strings or `null`; `media` itself may be `null` for a question without an item, such as a `content` block with only title and description.
- `type` is `image`, `video`, `audio` or `null`, and the server sets it from `url` whenever `media` is saved with a new `url`, whatever the request sent, and keeps a stored type while `url` is unchanged, detecting it again when none is stored, such as after the share was made public: `video` for a YouTube or Vimeo video, the type of the file for a public share link of this instance (or its download address) to an image, video or audio file that can be downloaded without a password, an image only in a format this instance can preview, and `null` for any other address. The server does not fetch other addresses. Like the share pages, the server counts share links of this instance that lead to no such file per requesting address, and rejects further ones with 429 once the address reaches the limit of the instance. Whenever it returns questions to be shown, the server detects the type again, without counting towards that limit, as it does for an unchanged `url` without a type, so an item whose share was deleted, protected by a password or hidden from download comes with `type` `null`, and an item whose share was made public since comes with its type. When the stored type differs from the type sent, the response header `X-Forms-Adjusted` holds `media-type` with the id of the question, see [Adjustments by the server](API_v3.md#adjustments-by-the-server).
- `editable` is only part of `media` in the form and questions sent to users who can edit the form: `true` when the share link of the shown file also allows changing, adding or deleting files, `false` otherwise. The server checks it with the current permissions of the share whenever it sends the questions, so it follows later changes of the share; everyone who can see the form can use such a link, so the editor warns about it. It is not stored, and a value sent with `media` is ignored.
- Clients show shared images from their public preview (`/apps/files_sharing/publicpreview/<token>`) and other shared files from their download address (`/s/<token>/download`) without preloading them, load YouTube (`www.youtube-nocookie.com`) and Vimeo (`player.vimeo.com`, do not track) players only after the respondent agrees, and show other addresses as a link. The pages showing a form allow these two player origins as frames.
- Other keys in `media`, values of other types and other media types are rejected with 400 "Invalid extraSettings".

An option of a `multiple` or `multiple_unique` question holds the same object in its property `media`, set with [Update option properties](API_v3.md#update-option-properties). The server sets its `type` and, for users who can edit the form, its `editable` the same way. Clients show it only when `type` is `image`, below the text of the option and in the results summary; other addresses are kept but not shown to respondents: only users who can edit the form receive the `media` of an option whose `type` is not `image`, everyone else gets `null`. Results and exports keep the text of the option. `media` on options of other question types, other keys, values of other types and other media types are rejected with 400.

### Option Types

Supported option types and their intended usage.

| Type-ID  | Description                                                                                |
| -------- | ------------------------------------------------------------------------------------------ |
| `choice` | Standard selectable option used by `dropdown`, `multiple`, `multiple_unique`, `ranking`, and `datepoll` questions. A date poll slot is a `choice` whose text is a Unix timestamp in seconds, or a date `YYYY-MM-DD` in a poll of whole days. |
| `row`    | Represents a row header when rendering options in a grid-style question.                   |
| `column` | Represents a column header when rendering options in a grid-style question.                |

`row` and `column` option types are primarily used together with `grid` question types to build a two-dimensional selection matrix. `choice` is the default for normal option lists.

### Hidden questions

The extra setting `hidden` tells clients not to show a question to respondents. Its answer comes from a [pre-filled link](Prefilled_links.md#hidden-questions) and is submitted with the others.

The setting only concerns the submit view. The API treats these questions like any other: it returns them with the form, also to respondents, accepts any valid answer, and refuses a submission without an answer to a required one on the path.

Clients should ignore the setting on `content`, `datepoll`, `file` and `section`, as a link cannot pre-fill them.

## Form file

A form file holds one form without responses, shares, ids and state, to create the same form again, also on another server. Its name ends with `.form.json`. The JSON Schema [`schema/form-1.json`](../schema/form-1.json) describes every key; keys that are not in it are invalid.

```
{
  "$schema": "https://raw.githubusercontent.com/nextcloud/forms/main/schema/form-1.json",
  "formatVersion": "1.0",
  "appVersion": "6.0.0",
  "form": {
    "title": "Pets",
    "questions": [
      {
        "correlationId": "01936b7e-0000-7000-8000-000000000001",
        "type": "dropdown",
        "text": "Which pet?",
        "name": "pet",
        "extraSettings": {},
        "options": [{ "text": "Cat" }, { "text": "Dog" }]
      }
    ]
  }
}
```

- Only `formatVersion`, the `title` of the form, its `questions`, and the `type` and `text` of a question are required, so files can be written by hand or by other programs. Everything else gets the value of a new form.
- Questions and options have the order of their lists. The slots of a date poll are sorted by time.
- `correlationId` identifies questions and options within the file: jumps (`goTo`, `next`) and `confirmationEmailQuestion` refer to it. A missing, invalid or repeated one is replaced. Jumps with an unknown target are dropped, see [Jumps](#jumps).
- An invalid, reserved or repeated technical `name` is left out, see [Technical names](#technical-names).
- `extraSettings` follow [Extra Settings](#extra-settings); invalid ones are refused, but a time zone of a date poll that this server does not know is left out. A grid without `questionType` gets `radio`.
- A file has at most 5 MB, 1000 questions and 10000 options.
- Questions of the deprecated type `datetime` are exported, but a file with one is refused by the import. Replace it in the file by a `date` and a `time` question to import the form.
- `headerImage` keeps the share link or the file name in the header image library, not the image itself. It is left out if this server cannot show it. Media keep their address, but share links of another server are only shown as a link, and not at all on options; the import reports that. If many share links of media are unknown to this server, the media looked up after them are left out.
- The confirmation email, the dates and access, and the labels are only in the file if they were chosen for the export and have content, and only applied if they are chosen for the import.

Forms are exported and imported in the app, with the [API](API_v3.md#export-a-form), or by administrators with `occ`:

```
occ forms:export <form-id> [--output=<file>] [--confirmation-mail] [--dates-and-access] [--labels]
occ forms:import <file> --user=<owner> [--confirmation-mail] [--dates-and-access] [--labels]
```

The path of the file must be absolute. Without `--output` the form file is printed. `--labels` exports the labels the owner gave the form, and imports them for the new owner.

### Templates

Form files in the Templates folder of a user, or in its subfolders, are offered as templates for new forms. They are recognised by the end of their name, `.form.json`.

### Format version

`formatVersion` is independent of the version of the app. A new minor version only adds keys: a server that does not know them imports the rest of the form and reports them. A new major version changes or removes keys and is refused by servers that do not know it.
