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
| submissionMessage           | String                               | max. 2048 ch.                           | Optional custom message, with Markdown support, to be shown to users when the form is submitted (default is used if set to null) |
| confirmationEmailEnabled    | Boolean                              |                                         | If enabled, send a confirmation email to the respondent after submission                                                         |
| confirmationEmailSubject    | String                               | max. 255 ch.                            | Optional confirmation email subject template (supports placeholders)                                                             |
| confirmationEmailBody       | String                               |                                         | Optional confirmation email body template (plain text, supports placeholders)                                                    |
| confirmationEmailQuestionId | Integer                              |                                         | The id of the question belonging to the form, that holds the email address of the respondent                                     |
| resultWebhookUrl            | String                               | max. 2048 ch., http(s)                  | Optional URL called synchronously after a submission, see [Result webhook](#result-webhook). Only returned to editors            |
| resultWebhookSecret         | String                               | max. 255 ch., write-only                | Optional secret to sign result webhook requests. Never returned, see `resultWebhookSecretSet`                                    |
| resultWebhookSecretSet      | Boolean                              | read-only                               | If a result webhook secret is set. Only returned to editors                                                                      |
| created                     | unix timestamp                       |                                         | When the form has been created                                                                                                   |
| access                      | [Access-Object](#access-object)      |                                         | Describing access-settings of the form                                                                                           |
| expires                     | unix-timestamp                       |                                         | When the form should expire. Timestamp `0` indicates _never_                                                                     |
| opens                       | unix-timestamp                       |                                         | From when the form accepts responses. Timestamp `0` indicates _immediately_                                                      |
| isAnonymous                 | Boolean                              |                                         | If Answers will be stored anonymously                                                                                            |
| state                       | Integer                              | [Form state](#form-state)               | The state of the form                                                                                                            |
| lockedBy                    | String                               |                                         | The user ID for who has exclusive edit access at the moment                                                                      |
| lockedUntil                 | unix timestamp                       |                                         | When the form lock will expire                                                                                                   |
| submitMultiple              | Boolean                              |                                         | If users are allowed to submit multiple times to the form                                                                        |
| allowEditSubmissions        | Boolean                              |                                         | If users are allowed to edit or delete their response                                                                            |
| showExpiration              | Boolean                              |                                         | If the expiration date will be shown on the form                                                                                 |
| canSubmit                   | Boolean                              |                                         | If the user can Submit to the form, i.e. calculated information out of `submitMultiple` and existing submissions.                |
| permissions                 | Array of [Permissions](#permissions) | Array of permissions regarding the form |
| questions                   | Array of [Questions](#question)      |                                         | Array of questions belonging to the form                                                                                         |
| shares                      | Array of [Shares](#share)            |                                         | Array of shares of the form                                                                                                      |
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
  "submissionMessage": "string",
  "resultWebhookUrl": null,
  "resultWebhookSecretSet": false
}
```

#### Result webhook

How to set it up, and what the receiving service has to take care of (signature, replays, escaping the answers), is
described in [ResultWebhook.md](ResultWebhook.md).

If the administrator enables `allowResultWebhook` and a form has a `resultWebhookUrl`, Forms calls that URL for each new
submission and shows the Markdown it returns on the result page. The respondent sees that the response was saved right away,
with "Waiting for a response …" until the webhook answers (see [Get the result of a submission](API_v3.md#get-the-result-of-a-submission)).
If the respondent leaves before, a background job calls the webhook after 2 minutes, so it receives every submission exactly once.

Request sent by Forms:

```
POST <resultWebhookUrl>
Content-Type: application/json
User-Agent: Nextcloud-Forms/<app version>
X-Nextcloud-Forms-Event: submission.result
X-Nextcloud-Forms-Signature: sha256=<hex HMAC-SHA256 of the raw body, keyed with the secret>   (only if a secret is set)

{
  "version": 1,
  "form": { "id": 1, "hash": "em4djk8B9BpXnkYG", "title": "Receipts" },
  "submission": { "id": 42, "userId": "alice", "timestamp": 1764160000 },
  "language": "de",
  "sentAt": 1764160002,
  "answers": [
    { "questionId": 3, "text": "Amount", "type": "short", "values": ["120.50"] },
    { "questionId": 4, "text": "Receipt", "type": "file", "values": ["receipt.pdf"],
      "files": [{ "fileId": 123, "name": "receipt.pdf", "path": "/Forms/Receipts/receipt.pdf" }] }
  ]
}
```

- `answers` holds **all** questions in question order; unanswered ones have empty `values`. `values` are always texts:

  | Type | `values` |
  |---|---|
  | `short`, `long` | the text as entered |
  | `date`, `time` (and legacy `datetime`) | `2026-11-26`, `09:15`, `2026-11-26 14:30` |
  | `color` | `#ff8800` |
  | `linearscale` | the chosen number, e.g. `4` |
  | `dropdown`, `multiple_unique` (radio) | the chosen option text, e.g. `["Card"]` |
  | `multiple` (checkboxes) | all chosen option texts; an "other" answer as its text, e.g. `["Travel", "Parking fees"]` |
  | `ranking` | the option texts in ranked order, e.g. `["Quality", "Price", "Speed"]` |
  | `grid` | one readable line per answered row, e.g. `["Monday: Morning", "Tuesday: Evening"]`, plus `grid` (below) |
  | `file` | the file names, plus `files` with `fileId`, `name` and `path` (relative to the form owner's files) |

  `grid` lists every row: `{ "row": "Monday", "values": ["Lunch", "Dinner"] }` for radio and checkbox grids,
  `{ "row": "Monday", "numbers": { "Adults": "2" } }` for number grids. File contents are not sent.
- `options` lists what could be answered, next to `values` with what was answered:

  | Type | `options` |
  |---|---|
  | `dropdown`, `multiple_unique`, `multiple`, `ranking` | all option texts in form order, e.g. `["Travel", "Food", "Lodging"]` |
  | `grid` | `{ "rows": ["Monday", "Tuesday"], "columns": ["Lunch", "Dinner"] }` |
  | `linearscale` | `{ "from": 1, "to": 5, "fromLabel": "Bad", "toLabel": "Great" }` (labels `null` if not set) |
  | other types | no `options` |

  A value of a `multiple` or `multiple_unique` question that is not in `options` is an "other" answer typed by the
  respondent.
- `submission.userId` is `null` on anonymous forms and `anon-user-…` for respondents who are not logged in.
- `sentAt` is when Forms sent the request (Unix time). It is part of the signed body, so receivers can reject replays.
- `language` is the language of the respondent, so the webhook can answer in it. Forms does not translate the returned
  Markdown. When the background job sends a submission whose result was not fetched, it is the instance's default language.
- Requests sent with the "Send test request" button contain dummy answers, `"submission": { "id": 0, … }` and `"test": true`.

Expected response, `markdown` being optional in every case:

| Webhook answers | The respondent sees |
|---|---|
| `2xx` with `{ "markdown": "…" }` | the Markdown |
| `200`, `201`, `204`: empty body, `{}`, other fields or `"markdown": null` | "Your response was processed." |
| `202 Accepted` without `markdown` (the flow goes on on its own) | "Your response is being processed." |
| any other status, a body that is not a JSON object, a non-string `markdown`, a timeout | "Your response was saved, but its processing could not be confirmed." |

At most 8192 bytes of Markdown and 64 KiB in total. Raw HTML in the Markdown is shown as text. Forms does not follow redirects and waits at most the timeout set by the
administrator (default 5 s, at most 15 s). Failures are logged; the submission itself is stored in any case.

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
| formId        | Integer                           |                               | The id of the form, the question belongs to                                                                                  |
| order         | Integer                           | unique within form; _not_ `0` | The order of the question within that form. Value `0` indicates deleted questions within database (typ. not visible outside) |
| type          | [Question-Type](#question-types)  |                               | Type of the question                                                                                                         |
| isRequired    | Boolean                           |                               | If the question is required to fill the form                                                                                 |
| text          | String                            | max. 2048 ch.                 | The question-text                                                                                                            |
| name          | String                            |                               | Technical identifier of the question, e.g. used as HTML name attribute                                                       |
| options       | Array of [Options](#option)       |                               | Array of options belonging to the question. Only relevant for question-type with predefined options.                         |
| extraSettings | [Extra Settings](#extra-settings) |                               | Additional settings for the question.                                                                                        |

```
{
  "id": 1,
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

### Option

Options are predefined answer-possibilities corresponding to questions with appropriate question-type.

| Property   | Type                          | Restrictions  | Description                                   |
| ---------- | ----------------------------- | ------------- | --------------------------------------------- |
| id         | Integer                       | unique        | An instance-wide unique id of the option      |
| questionId | Integer                       |               | The id of the question, the option belongs to |
| order      | Integer                       |               | The order of the option                       |
| text       | String                        | max. 1024 ch. | The option-text                               |
| optionType | [Option Types](#option-types) |               | The visual/semantic type of the option.       |

```
{
  "id": 1,
  "questionId": 1,
  "order": 1,
  "text": "Option 1",
  "optionType": "choice"
}
```

### Share

A share-object describes a single share of the form.
| Property | Type | Restrictions | Description |
|-------------|-----------------|--------------|-------------|
| id | Integer | unique | An instance-wide unique id of the share |
| formId | Integer | | The id of the form, the share belongs to |
| shareType | NC-IShareType (Int) | `IShare::TYPE_USER = 0`, `IShare::TYPE_GROUP = 1`, `IShare::TYPE_LINK = 3` | Type of the share. Thus also describes how to interpret shareWith. |
| shareWith | String | | User/Group/Hash - depending on the shareType |
| displayName | String | | Display name of share-target. |

### Submission

A submission-object describes a single submission by a user to a form.
| Property | Type | Restrictions | Description |
|-------------|-----------------|--------------|-------------|
| id | Integer | unique | An instance-wide unique id of the submission |
| formId | Integer | | The id of the form, the submission belongs to |
| userId | String | | The nextcloud userId of the submitting user. If submission is anonymous, this contains `anon-user-<hash>` |
| timestamp | unix timestamp | | When the user submitted |
| answers | Array of [Answers](#answer) | | Array of the actual user answers, belonging to this submission.
| userDisplayName | String | | Display name of the nextcloud-user, derived from `userId`. Contains `Anonymous user` if submitted anonymously. Not stored in DB.

```
{
  "id": 5,
  "formId": 3,
  "userId": "jonas",
  "timestamp": 1611274433,
  "answers": [],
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
| text         | String  | max. 4096 ch. | The actual answer text, the user submitted           |

```json
{
	"id": 5,
	"submissionId": 5,
	"questionId": 1,
	"questionName": "preference",
	"text": "Option 2"
}
```

## Permissions

Array of permissions, the user has on the form. Permissions are named by resp. routes on frontend.
| Permission | Description |
| ---------------|-------------|
| edit | User is allowed to edit the form |
| results | User is allowed to access the form results |
| results_delete | User is allowed to delete form submissions |
| submit | User is allowed to submit to the form |
| embed | only for `shareType: IShare::TYPE_LINK = 3` (link shares): allow [embedding](Embedding.md) |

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
| _`datetime`_      | _deprecated: No longer available for new questions. Showing a dropdown calendar to select a date **and** a time._                                                                 |
| `time`            | Showing a dropdown menu to select a time.                                                                                                                                         |
| `file`            | One or multiple files. It is possible to specify which mime types are allowed                                                                                                     |
| `linearscale`     | A linear or Likert scale question where you choose an option that best fits your opinion                                                                                          |
| `color`           | A color answer, hex string representation (e. g. `#123456`)                                                                                                                       |
| `ranking`         | Using pre-defined options, the user ranks them from most to least preferred. Needs at least one option available. Answers are stored in ranked order (one answer row per option). |

## Extra Settings

Optional extra settings for some [Question Types](#question-types)

| Extra Setting           | Question Type                                  | Type             | Values                                      | Description                                                                 |
| ----------------------- | ---------------------------------------------- | ---------------- | ------------------------------------------- | --------------------------------------------------------------------------- |
| `allowOtherAnswer`      | `multiple, multiple_unique`                    | Boolean          | `true/false`                                | Allows the user to specify a custom answer                                  |
| `shuffleOptions`        | `dropdown, multiple, multiple_unique, ranking` | Boolean          | `true/false`                                | The list of options should be shuffled                                      |
| `optionsLimitMax`       | `multiple`                                     | Integer          | -                                           | Maximum number of options that can be selected                              |
| `optionsLimitMin`       | `multiple`                                     | Integer          | -                                           | Minimum number of options that must be selected                             |
| `validationType`        | `short`                                        | string           | `null, 'phone', 'email', 'regex', 'number'` | Custom validation for checking a submission                                 |
| `validationRegex`       | `short`                                        | string           | regular expression                          | if `validationType` is 'regex' this defines the regular expression to apply |
| `allowedFileTypes`      | `file`                                         | Array of strings | `'image', 'x-office/document'`              | Allowed file types for file upload                                          |
| `allowedFileExtensions` | `file`                                         | Array of strings | `'jpg', 'png'`                              | Allowed file extensions for file upload                                     |
| `maxAllowedFilesCount`  | `file`                                         | Integer          | -                                           | Maximum number of files that can be uploaded, 0 means no limit              |
| `maxFileSize`           | `file`                                         | Integer          | -                                           | Maximum file size in bytes, 0 means no limit                                |
| `dateMax`               | `date`                                         | string / Integer | -                                           | Maximum allowed date to be chosen (as `YYYY-MM-DD` string, or Unix timestamp) |
| `dateMin`               | `date`                                         | string / Integer | -                                           | Minimum allowed date to be chosen (as `YYYY-MM-DD` string, or Unix timestamp) |
| `dateRange`             | `date`                                         | Boolean          | `true/false`                                | The date picker should query a date range                                   |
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

### Option Types

Supported option types and their intended usage.

| Type-ID  | Description                                                                                |
| -------- | ------------------------------------------------------------------------------------------ |
| `choice` | Standard selectable option used by `dropdown`, `multiple`, `multiple_unique` and `ranking` questions. |
| `row`    | Represents a row header when rendering options in a grid-style question.                   |
| `column` | Represents a column header when rendering options in a grid-style question.                |

`row` and `column` option types are primarily used together with `grid` question types to build a two-dimensional selection matrix. `choice` is the default for normal option lists.
