<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-only
-->

# Forms Public API

This file contains the API-Documentation. For more information on the returned Data-Structures, please refer to the [corresponding Documentation](DataStructure.md).

## Generals

- Base URL for all calls to the forms API is `<nextcloud_base_url>/ocs/v2.php/apps/forms`
- All Requests need to provide some authentication information.
- All Requests to OCS-Endpoints require the Header `OCS-APIRequest: true`
- Unless otherwise specified, all parameters are mandatory.

- By default, the API returns data formatted as _xml_. If formatting as _json_ is desired, the request should contain the header `Accept: application/json`. For simple representation, the output presented in this document is all formatted as _json_.
- The OCS-Endpoint _always returns_ an object called `ocs`. This contains an object `meta` holding some meta-data, as well as an object `data` holding the actual data. In this document, the response-blocks only show the `data`, if not explicitely stated different.

- OpenAPI spec: a machine-readable OpenAPI description is available at `/openapi.json` in the repository root. Prefer it as source-of-truth for exact request/response shapes.
- When the server changes data beyond what a request asked for, it reports this in the response header `X-Forms-Adjusted`, see [Adjustments by the server](#adjustments-by-the-server).

```
"ocs": {
  "meta": {
    "status": "ok",
    "statuscode": 200,
    "message": "OK"
  },
  "data": <Actual data>
}
```

### Adjustments by the server

Some requests succeed with their usual status, and their payload keeps its shape, but the server changes data beyond what the request asked for. The response header `X-Forms-Adjusted` then reports this as a [structured field dictionary (RFC 8941)](https://www.rfc-editor.org/rfc/rfc8941#name-dictionaries); the header is absent when nothing was adjusted. `Access-Control-Expose-Headers` makes it readable for cross-origin clients. Clients should ignore keys they do not know, as more keys may follow.

| Key | Value | Set by | Meaning |
|-----|-------|--------|---------|
| `removed-jumps` | Inner list of question ids, e.g. `(3 7)` | Updating, reordering and copying questions; inserting a section; deleting the first section of a form; deleting options; changing the bounds of a linear scale | Jumps to the question itself, to an earlier question or into the middle of another section, jumps of the deleted option or of options that are not options of the question, or jumps for values outside the scale, were removed from the `extraSettings` of these questions, see [Jumps](DataStructure.md#jumps) |
| `media-type` | Inner list of question ids, e.g. `(4)` | Updating a question with `extraSettings.media`; updating an option with `media`; copying questions | The server set `extraSettings.media.type` of these questions, or `media.type` of the updated option of these questions, to another value than the request sent; for copies, the type detected again differs from the type of the copied question or option, see [Media](DataStructure.md#media) |
| `removed-media` | Inner list of question ids, e.g. `(5)` | Copying questions | The media of these copies or of their options was not valid, or is outside the team folder of a team form, and was removed, see [Media](DataStructure.md#media) |

```
X-Forms-Adjusted: removed-jumps=(3 7)
```

When a key concerns more than 100 questions, which only a reorder or a copy of many questions can cause, it holds no list but the boolean `true`, written as the key alone: `X-Forms-Adjusted: removed-jumps`. The responses of the reorder and of the copy hold the new `extraSettings` of these questions.

## API changes

### Deprecation info

- Starting with Forms v4.3 API v2 will be deprecated and removed with Forms v5
- Starting with API v2.2 all endpoints that update data will use PATCH/PUT as method. POST is now deprecated and will be removed in API v3

### Breaking changes on API v3

- Most routes changed from API v2 to v3. Please adjust your applications accordingly.
- Removed possibility to get a single partial form

### Breaking changes on API v2

- The `mandatory` property of questions has been removed. It is replaced by `isRequired`.
- Completely new way of handling access & shares.

### Other API changes

- `POST /api/v3/forms/{formId}/questions/copy` copies questions of forms the user can edit into a form, and cloning a question with `fromId` accepts a question of another form the user can edit (see [Copy questions](#copy-questions)).
- `GET /api/v3/forms/{formId}/export` exports a form to a [form file](DataStructure.md#form-file), and `POST /api/v3/forms/import` creates a form from one.
- `GET /api/v3/templates` lists the form templates of the user, `POST /api/v3/templates/{templateId}/forms` creates a form from one, and `POST /api/v3/forms/{formId}/template` saves a form as one.
- `GET /api/v3/forms/{formId}` lists the shares of the form only for users who may edit it. Other users get an empty `shares` list.
- `GET /api/v3/forms/{formId}/submissions` takes the optional parameters `before` and `after` to get only the submissions of a time range, and `DELETE /api/v3/forms/{formId}/submissions` takes `before` to delete only the submissions older than a given time.
- Questions can jump to a later question or to the end of the form with the extra settings `goTo` (per answer, on dropdown, radio and linear scale questions) or `next` (after the question, on the other types with jumps), never both (see [Jumps](DataStructure.md#jumps)). Jumps to questions of other forms are rejected, jumps for options that are not options of the question are removed, deleting an option removes its jumps, and narrowing a linear scale removes the jumps of the values that are gone. Submissions and submission updates ignore answers to the questions the jumps skip and do not require them, the path ends at an unanswered question with a jump per answer past the following question, and an answer "Other" needs a text where the question has a jump for "Other". Updating, reordering and copying questions removes jumps to the question itself, to an earlier question or into the middle of another section; the response header `X-Forms-Adjusted` then lists the questions concerned under `removed-jumps` (see [Adjustments by the server](#adjustments-by-the-server)). Copying or importing a form drops such jumps as well, without the header, as these create a new form.
- Link shares may have the permission `results_summary`: anyone with the link can see the summary of the responses at `/apps/forms/s/{shareHash}/summary` and through `GET /api/v3/forms/{formId}/summary/{shareHash}` (see [Get the public summary of Form Submissions](#get-the-public-summary-of-form-submissions)). Together with `results_summary`, the permission `results_responses` also shows the answers to the other questions and every response, through `GET /api/v3/forms/{formId}/responses/{shareHash}` (see [Get the public Form Submissions](#get-the-public-form-submissions)).
- Link shares can have read-only answers (`readOnlyAnswers`). `POST /api/v3/forms/{formId}/submissions` with the `shareHash` of such a link always stores these answers, whatever the request has for these questions, and gets a **Forbidden** response while one of them is not valid anymore (see [Read-only answers](Prefilled_links.md#read-only-answers)).
- `GET /api/v3/forms/{formId}/summary` returns the answer totals per question for the results summary, so clients no longer need to load every submission for it (see [Get the summary of Form Submissions](#get-the-summary-of-form-submissions)).
- Condensed forms in `GET /api/v3/forms` carry `favorite`, and `POST` and `DELETE /api/v3/forms/{formId}/favorite` mark a form as favorite of the current user or remove it (see [Favorite a form](#favorite-a-form)).
- Condensed forms in `GET /api/v3/forms` carry `labels`, the ids of the current user's labels on the form; `/api/v3/labels` lists, creates, renames, orders, collapses and deletes the user's labels and orders and collapses the built-in navigation sections, and `PUT /api/v3/forms/{formId}/labels` sets the labels of a form (see [Label Endpoints](#label-endpoints)).
- Deleting a form moves it to the trash unless an admin turned the trash off: `DELETE /api/v3/forms/{formId}` takes `permanent` to delete the form permanently, `GET /api/v3/forms?type=trashed` lists the forms in the current user's trash, and `POST /api/v3/forms/{formId}/restore` takes a form out of it. A form in the trash is not found by any other endpoint, except `GET /api/v3/forms/{formId}` for its owner and users who may edit it, and carries `deletedAt` (see [Delete a form](#delete-a-form) and [Trash](DataStructure.md#trash)). The capability `forms.trash` tells clients whether deleting moves forms to the trash (`enabled`), for how many days (`retentionDays`) and whether a form not in the trash may be deleted permanently right away (`permanentDelete`); a server without it deletes permanently.
- Forms and condensed forms carry `teamId`, and shares a read-only `createdBy`, both `null` on personal forms, and `canEdit`. The owner and admins of the team also get `createdByFormerMember` and `creatorDisplayName` with the shares in `GET /api/v3/forms/{formId}` (see [Share](DataStructure.md#share)). `POST /api/v3/forms` creates a form in a team with `teamId`, and `PATCH /api/v3/forms/{formId}` moves a form into or out of a team with it. `GET /api/v3/teams` lists the teams a form can be moved into. What members of the team may do depends on their role (see [Team forms](DataStructure.md#team-forms)). The capability `forms.teamForms` tells clients whether teams can own forms on this server; it needs Nextcloud 36 with the Teams app.
- Forms carry a read-only `color`, set by the server from the header image or the title (see [Data Structure](DataStructure.md)). Condensed forms in `GET /api/v3/forms` also carry `lastUpdated`, `headerImage` and `color`.
- `headerImage` of a form may name an image of the header image library with `library` instead of a share link with `url`, `GET /api/v3/header-images` lists the library, and admins add, replace, describe and delete images with `POST`, `PATCH` and `DELETE` (see [List the header image library](#list-the-header-image-library) and [Header image](DataStructure.md#header-image)).
- Questions and options carry a read-only `correlationId`, a UUID that form copies keep (see [Data Structure](DataStructure.md)). Sending `correlationId` in an update of a question or an option is rejected with **Status-Code Forbidden**.
- In API version 3.0 the following endpoints were introduced/changed:
    - `GET /api/v3/forms/{formId}/questions` to get all questions of a form
    - `GET /api/v3/forms/{formId}/questions/{questionId}` to get a single question
    - `POST /api/v3/forms/{formId}/questions/{questionId}/options` does now accept more options at once
    - `PATCH /api/v3/forms/{formId}/questions/{questionId}/options` to reorder the options (request body `newOrder`, optional `optionType`)
    - `POST /api/v3/forms/{formId}/submissions/files/{questionId}` to upload a file to a file question before submitting the form (response includes `uploadToken`; submissions must include it with `uploadedFileId`)
    - `GET /api/v3/forms/{formId}/submissions/{submissionId}` to get a single submission
    - `PUT /api/v3/forms/{formId}/submissions/{submissionId}` to update an existing submission
- In API version 2.5 the following endpoints were introduced:
    - `POST /api/v2.5/uploadFiles/{formId}/{questionId}` to upload files to answer before form submitting
- In API version 2.4 the following endpoints were introduced:
    - `POST /api/v2.4/form/link/{fileFormat}` to link form to a file
    - `POST /api/v2.4/form/unlink` to unlink form from a file
- In API version 2.4 the following endpoints were changed:
    - `GET /api/v2.4/submissions/export/{hash}` was extended with optional parameter `fileFormat` to export submissions in different formats
    - `GET /api/v2.4/submissions/export` was extended with optional parameter `fileFormat` to export submissions to cloud in different formats
    - `GET /api/v2.4/form/{id}` was extended with optional parameters `fileFormat`, `fileId`, `filePath` to link form to a file
- In API version 2.3 the endpoint `/api/v2.3/question/clone` was added to clone a question
- In API version 2.2 the endpoint `/api/v2.2/form/transfer` was added to transfer ownership of a form
- In API version 2.1 the endpoint `/api/v2.1/share/update` was added to update a Share

## Form Endpoints

### List owned Forms

Returns condensed objects of all Forms owned by the authenticated user, or by a team the user owns or administrates.

- Endpoint: `/api/v3/forms[?type=owned]`
- Method: `GET`
- Parameters: None
- Response: Array of condensed Form Objects, sorted as newest first.

```
"data": [
  {
    "id": 6,
    "hash": "yWeMwcwCwoqRs8T2",
    "title": "Form 2",
    "ownerId": "jonas",
    "ownerDisplayName": "Jonas",
    "shareTypes": [1, 3],
    "access": {
      "permitAllUsers": false,
      "showToAllUsers": false
    },
    "teamId": null,
    "teamName": null,
    "isOwner": true,
    "canShare": true,
    "canTrash": true,
    "expires": 0,
    "opens": 0,
    "permissions": [
      "edit",
      "results",
      "submit"
    ],
    "partial": true,
    "state": 0,
    "lockedBy": null,
    "lockedUntil": null,
    "favorite": true,
    "labels": [2],
    "lastUpdated": 1611240961,
    "headerImage": null,
    "color": "#0082c9"
  },
  {
    "id": 3,
    "hash": "em4djk8B9BpXnkYG",
    "title": "Form 1",
    "ownerId": "jonas",
    "ownerDisplayName": "Jonas",
    "shareTypes": [],
    "access": {
      "permitAllUsers": false,
      "showToAllUsers": false
    },
    "teamId": null,
    "teamName": null,
    "isOwner": true,
    "canShare": true,
    "canTrash": true,
    "expires": 0,
    "opens": 0,
    "permissions": [
      "edit",
      "results",
      "submit"
    ],
    "partial": true,
    "state": 0,
    "lockedBy": "someUser",
    "lockedUntil": 123456789,
    "favorite": false,
    "labels": []
  }
]
```

### List shared Forms

Returns condensed objects of all Forms, that are shared & shown to the authenticated user and that have not expired yet. Forms of a team are listed here for its moderators and members, also those that are closed, archived or expired.

- Endpoint: `/api/v3/forms?type=shared`
- Method: `GET`
- Parameters: None
- Response: Array of condensed Form Objects, sorted as newest first, similar to [List owned Forms](#list-owned-forms), but with an empty `shareTypes` and without `access`.

```
See above, 'List owned forms'
```

### List Forms in the trash

Returns condensed objects of the forms in the trash that the authenticated user can restore, with `deletedAt` set (see [Trash](DataStructure.md#trash)).

- Endpoint: `/api/v3/forms?type=trashed`
- Method: `GET`
- Parameters: None
- Response: Array of condensed Form Objects, most recently trashed first, similar to [List owned Forms](#list-owned-forms). Forms whose retention has run out are left out, even before the purge job deleted them.

### List Teams

Returns the teams that can own forms of the authenticated user, sorted by name: the regular teams the user is a member of. The list is empty where teams cannot own forms (see [Team forms](DataStructure.md#team-forms)).

- Endpoint: `/api/v3/teams`
- Method: `GET`
- Parameters: None
- Response: Array of teams

```
"data": [
  {
    "id": "dYcTWjrSsxjMFFQzFAywzq5J",
    "displayName": "Marketing"
  }
]
```

### Create a new Form

- Endpoint: `/api/v3/forms`
- Method: `POST`
- Parameters:
  | Parameter | Type | Optional | Description |
  |-----------|---------|----------|-------------|
  | _teamId_ | String | yes | ID of the team that shall own the form, see [Team forms](DataStructure.md#team-forms). The current user has to be a member of it |
- Response: The new form object, similar to requesting an existing form.

```
See next section, 'Request full data of a form'
```

### Request full data of a form

Returns the full-depth object of the requested form (without submissions).

- Endpoint: `/api/v3/forms/{formId}`
- Method: `GET`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form to request |
- Response: A full object of the form, including access, questions and options in full depth.
  Before the opening date (`opens`) of the form, `questions` is empty for users who can neither edit the form nor see its results.

```
"data": {
  "id": 3,
  "hash": "em4djk8B9BpXnkYG",
  "title": "Form 1",
  "description": "Description Text",
  "ownerId": "jonas",
  "teamId": null,
  "submissionMessage": "Thank **you** for submitting the form."
  "created": 1611240961,
  "access": {
    "permitAllUsers": false,
    "showToAllUsers": false
  },
  "expires": 0,
  "opens": 0,
  "fileFormat": "csv",
  "fileId": 157,
  "filePath": "foo/bar",
  "fileTechnicalKeys": false,
  "isAnonymous": false,
  "submitMultiple": true,
  "allowEditSubmissions": false,
  "showExpiration": false,
  "shuffleQuestions": false,
  "showProgressBar": false,
  "headerImage": null,
  "color": "#0082c9",
  "canSubmit": true,
  "state": 0,
  "lockedBy": null,
  "lockedUntil": null,
  "confirmationEmailEnabled": false,
  "confirmationEmailSubject": null,
  "confirmationEmailBody": null,
  "confirmationEmailQuestionId": null,
  "permissions": [
    "edit",
    "results",
    "submit"
  ],
  "questions": [
    {
      "id": 1,
      "correlationId": "0193b8e2-4c1a-7d2e-9f3b-000000000001",
      "formId": 3,
      "order": 1,
      "type": "dropdown",
      "isRequired": false,
      "text": "Question 1",
      "name": "something",
      "options": [
        {
          "id": 1,
          "correlationId": "0193b8e2-4c1a-7d2e-9f3b-000000000002",
          "questionId": 1,
          "text": "Option 1",
          "order": null
        },
        {
          "id": 2,
          "correlationId": "0193b8e2-4c1a-7d2e-9f3b-000000000003",
          "questionId": 1,
          "text": "Option 2",
          "order": null
        }
      ],
      "accept": [],
      "extraSettings": {}
    },
    {
      "id": 2,
      "correlationId": "0193b8e2-4c1a-7d2e-9f3b-000000000004",
      "formId": 3,
      "order": 2,
      "type": "file",
      "isRequired": true,
      "text": "Question 2",
      "name": "something_other",
      "options": [],
      "extraSettings": {}
      "accept": ["image/*", ".pdf"],
    }
  ],
  "shares": [
    {
      "id": 1,
      "formId": 3,
      "shareType": 0,
      "shareWith": "user1",
      "displayName": "User 1 Displayname"
    },
    {
      "id": 2,
      "formId": 3,
      "shareType": 3,
      "shareWith": "dYcTWjrSsxjMFFQzFAywzq5J",
      "displayName": ""
    }
  ],
  "submissionCount": 0,
  "submissionMessage": "",
}
```

### Clone a form

Creates a clone of a form (without submissions).

- Endpoint: `/api/v3/forms?fromId={formId}`
- Method: `POST`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form to clone |
  | _teamId_ | String | Optional ID of the team that shall own the copy, with the same conditions as for moving a form into a team (see [Update form properties](#update-form-properties)). Without it, the copy belongs to the current user, also if the form belongs to a team |
- Response: Returns the full object of the new form. See [Request full data of a Form](#request-full-data-of-a-form). The copy keeps the correlation IDs of its questions and options, so its jumps stay as they are, except jumps to questions that are not copied, such as deleted ones, which are dropped without the header `X-Forms-Adjusted` (see [Jumps](DataStructure.md#jumps)).

```
See section 'Request full data of a form'.
```

### Export a form

Exports the questions and settings of a form, without responses and shares, to a [form file](DataStructure.md#form-file). Needs the permission to edit the form.

- Endpoint: `/api/v3/forms/{formId}/export`
- Method: `GET`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form to export |
- Parameters:
  | Parameter | Type | Optional | Description |
  |-----------|---------|----------|-------------|
  | _confirmationMail_ | Boolean | yes | Whether to include the confirmation email. Defaults to `false`. |
  | _datesAndAccess_ | Boolean | yes | Whether to include `opens`, `expires` and `access`. Defaults to `false`. |
  | _labels_ | Boolean | yes | Whether to include the names of the labels the current user gave the form. Defaults to `false`. |
- Response: The form file as a download, without the OCS envelope. Requested parts without content are left out, for example `opens`, `expires` and `access` if none of them is set.

### Import a form

Creates a form from a [form file](DataStructure.md#form-file). The current user becomes its owner. A number is appended to the title if the user has a form with the same title.

- Endpoint: `/api/v3/forms/import`
- Method: `POST`
- Parameters:
  | Parameter | Type | Optional | Description |
  |-----------|---------|----------|-------------|
  | _content_ | String | no | The content of the form file, at most 5 MiB, 1000 questions and 10000 options |
  | _confirmationMail_ | Boolean | yes | Whether to apply the confirmation email in the file. Defaults to `false`. |
  | _datesAndAccess_ | Boolean | yes | Whether to apply `opens`, `expires` and `access` in the file. Defaults to `false`. |
  | _labels_ | Boolean | yes | Whether to give the form the labels in the file, creating the ones the user does not have. Defaults to `false`. |
- Response: **Status-Code CREATED** and
    - `form`: the full object of the new form, see [Request full data of a Form](#request-full-data-of-a-form)
    - `labels`: the ids of the labels the form got
    - `droppedKeys`: what was left out because it comes from a newer minor version of the format, the administrator does not allow it, or it cannot be restored, like a header image this server does not have
    - `skippedLabels`: the labels that were left out because of an invalid name or the limits for labels
- Restrictions: At most 30 imports per minute and user, further ones are rejected with **Status-Code TOO_MANY_REQUESTS**.
- Errors: **Status-Code BAD_REQUEST** with a translated message if the content is not a valid form file or comes from a newer major version of the format, **Status-Code FORBIDDEN** if the user is not allowed to create forms. No form is created then.

```
"data": {
  "form": { … },
  "labels": [3],
  "droppedKeys": ["form.access"],
  "skippedLabels": []
}
```

### List form templates

Lists the [form files](DataStructure.md#form-file) in the Templates folder of the current user and its subfolders, sorted by title. Files that are no valid form file or larger than 5 MiB are left out. At most 100 templates are listed, the first ones by file name.

- Endpoint: `/api/v3/templates`
- Method: `GET`
- Parameters:
  | Parameter | Type | Optional | Description |
  |-----------|---------|----------|-------------|
  | _limit_ | Integer | yes | Return only this many templates, from 1 to 100, the most recently changed ones first and not sorted by title |
- Response: Array of templates
    - `id`: the id of the file
    - `name`: the name of the file without `.form.json`
    - `title`, `color`, `headerImage`: as in the file; the header image may not exist on this server
    - `parts`: the optional parts with content, any of `confirmationMail`, `datesAndAccess` and `labels`
- Restrictions: At most 60 requests per minute and user, further ones are rejected with **Status-Code TOO_MANY_REQUESTS**.

```
"data": [
  {
    "id": 512,
    "name": "Event registration",
    "title": "Event registration",
    "color": "#0082c9",
    "headerImage": null,
    "parts": ["labels"]
  }
]
```

### Create a form from a template

Same as [Import a form](#import-a-form) with the content of the template.

- Endpoint: `/api/v3/templates/{templateId}/forms`
- Method: `POST`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _templateId_ | Integer | ID of the template |
- Parameters: _confirmationMail_, _datesAndAccess_ and _labels_ as in [Import a form](#import-a-form)
- Response, restrictions and errors: as in [Import a form](#import-a-form), and **Status-Code NOT_FOUND** if there is no such file in the Templates folder

### Save a form as a template

Exports the form to a file in the Templates folder of the current user. The folder is created if the user has none, and a number is appended to the file name if it is taken. Needs the permission to edit the form.

- Endpoint: `/api/v3/forms/{formId}/template`
- Method: `POST`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form |
- Parameters: _confirmationMail_, _datesAndAccess_ and _labels_ as in [Export a form](#export-a-form)
- Response: **Status-Code CREATED** and the `path` of the file in the files of the user
- Restrictions: At most 30 requests per minute and user, further ones are rejected with **Status-Code TOO_MANY_REQUESTS**.
- Errors: **Status-Code FORBIDDEN** if the user may not edit the form or the file cannot be stored

```
"data": {
  "path": "Templates/Event registration.form.json"
}
```

### Update form properties

Update a single or multiple properties of a form-object. Concerns **only** the Form-Object, properties of Questions, Options and Submissions, as well as their creation or deletion, are handled separately.

- Endpoint: `/api/v3/forms/{formId}`
- Method: `PATCH`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form to update |
- Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _keyValuePairs_ | Array | Array of key-value pairs to update |
  | _acceptFileLoss_ | Boolean | Optional, default `false`. With `true`, `teamId` also moves a form out of a team if the form loses its files |
- Restrictions:
    - Allowed keys are _title, description, access, opens, expires, isAnonymous, submitMultiple, allowEditSubmissions, showExpiration, submissionMessage, maxSubmissions, confirmationEmailEnabled, confirmationEmailSubject, confirmationEmailBody, confirmationEmailQuestionId, allowComments, shuffleQuestions, showProgressBar, headerImage, state, lockedUntil, ownerId, teamId, path, fileId, fileFormat, fileTechnicalKeys_; any other key is rejected with **Status-Code FORBIDDEN**.
    - `headerImage` is rejected with **Status-Code BAD_REQUEST** unless it is `null` or valid as described in [Header image](DataStructure.md#header-image).
    - `maxSubmissions` must be `null` (no limit) or a positive integer, and `opens` and `expires` a timestamp in seconds; `maxSubmissions` and `expires` are at most `2147483647`.
    - To transfer the ownership of a form to another user, you must only send a single _keyValuePair_ containing the key `ownerId` and the user id of the new owner. The owner of a team form cannot be changed.
    - `teamId` as the only key moves the form into the team with this id, out of the possession of its owner or of another team, or with `null` out of its team to the current user. Only the owner of a personal form, or the owner and admins of its team, can do this.
        - The current user has to be a member of the new team, and the form must not be locked by someone else or permanently.
        - A form with a file question or a linked file can only be moved into a team that has a team folder, and its images and media must not be shared from outside that folder. The error message names those that are.
        - The files of the form are moved in the background. Until this is done, the form is locked for everybody (`lockedUntil` is `0` and `lockedBy` is `null`), and nobody can remove the lock.
        - If the form has files but its previous team has no team folder any more, the files cannot be moved. The request is rejected with **Status-Code CONFLICT** then, unless _acceptFileLoss_ is `true`: the form is moved without its uploaded files, and its file for submissions is unlinked. Nothing in the former team folder is changed.
        - The form is shared with its new team, and the share with its previous team is deleted. Other shares stay.
    - To link a file for submissions, the _keyValuePairs_ need to contain the keys `path` and `fileFormat`
    - To unlink a file for submissions, the _keyValuePairs_ need to contain the keys `fileId` and `fileFormat` need to contain the value `null`
    - `fileTechnicalKeys` must be a boolean. With `true`, the linked file uses technical keys as described in [Get Submissions as csv](#get-submissions-as-csv-download). Changing it rewrites a linked file in the background; unlinking resets it to `false`.
    - `state` must be `0` (active), `1` (closed) or `2` (archived) and the only key. Only the owner can archive a form or change the state of an archived form.
    - An archived form only accepts a new `state` from its owner, `ownerId`, `teamId`, `lockedUntil`, and linking or unlinking its file for submissions, and `fileTechnicalKeys`.
    - `allowComments` can only be set to `true` while the administrator allows comments on forms.
    - `lockedUntil` as the only key locks the form permanently with `0` (owner only) or removes the lock with `null`. Only the owner can remove a permanent lock, except the one of a form whose files are being moved; a temporary lock can be removed by the owner or the user who holds it.
    - Only the owner can change `access`; other users may only send it unchanged.
    - `opens` and `expires` must be non-negative unix timestamps, `0` means not set
    - If both `opens` and `expires` are set (not `0`), `opens` must be before `expires`
- Response: **Status-Code OK**, as well as the id of the updated form.

```
"data": 3
```

### Delete a form

Moves the form to the trash, or deletes it permanently if an admin turned the trash off. Only the owner can delete a form, for a team form also those named in [Team forms](DataStructure.md#team-forms), and not while another user holds its lock. Clients read the capability `forms.trash` to tell which one happens: `enabled` is `true` if forms go to the trash, `retentionDays` the number of days they stay there, and `permanentDelete` is `false` if an admin requires forms to go through the trash before they are deleted permanently. Servers before Forms 6.0 do not have it and always delete permanently.

- Endpoint: `/api/v3/forms/{formId}`
- Method: `DELETE`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form to delete |
- Parameters:
  | Parameter | Type | Optional | Description |
  |-----------|---------|----------|-------------|
  | _permanent_ | Boolean | yes | `true` deletes the form permanently, also if it is in the trash. Without it, a form already in the trash is not found. While the trash is on and an admin turned off deleting permanently without it (capability `forms.trash.permanentDelete` is `false`), only a form in the trash can be deleted this way; for any other form the request fails with **403 Forbidden** and nothing is deleted. |
  | _trash_ | Boolean | yes | `true` only moves the form to the trash: if the trash is turned off, the form is kept and the request fails with **412 Precondition Failed**, so a client can ask for confirmation before deleting permanently. |
- Response: **Status-Code OK**, as well as the id of the deleted form.

```
"data": 3
```

### Restore a form

Takes a form out of the trash. Only the owner can restore a form, for a team form also those named in [Team forms](DataStructure.md#team-forms), and not while another user holds its lock.

- Endpoint: `/api/v3/forms/{formId}/restore`
- Method: `POST`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form to restore |
- Response: **Status-Code OK**, as well as the condensed object of the restored form, similar to [List owned Forms](#list-owned-forms). **Status-Code Bad Request** if the form is not in the trash, **Status-Code Not Found** if its time in the trash is over and it is about to be deleted permanently.

### Favorite a form

Marks a form as favorite of the authenticated user, or removes it from the user's favorites. Favorites are per user: they are listed with `favorite: true` in [List owned Forms](#list-owned-forms) and [List shared Forms](#list-shared-forms) and change nothing for other users.

- Endpoint: `/api/v3/forms/{formId}/favorite`
- Method: `POST` to add, `DELETE` to remove
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form |
- Restrictions:
    - Adding requires a form listed for the user: owned by the user, or returned by [List shared Forms](#list-shared-forms); otherwise **403** or **404**. A form permitted to all users but not shown to them can only be marked by its owner.
    - Adding a favorite twice or removing one that does not exist succeeds without a change.
    - A favorite is removed by the server when the form is deleted, or when a share is removed, "Permit all users" is switched off or the form is transferred to another owner and the user has no access left. When the form is no longer listed for the user but the user keeps access, for example when the owner stops showing it to all users, the favorite is kept and the form is left out of [List shared Forms](#list-shared-forms) until it is listed again. The same holds when the user leaves a group or team the form is shared with. A favorite is kept while a team membership cannot be determined, for example while the Teams app is disabled, and while the administrator does not allow forms permitted to all users.
- Response: **Status-Code OK**, as well as the id of the form.

```
"data": 3
```

## Header Image Library Endpoints

### List the header image library

- Endpoint: `/api/v3/header-images`
- Method: `GET`
- Url-Parameters:
  | Parameter       | Type    | Description                                                  |
  | --------------- | ------- | ------------------------------------------------------------ |
  | _includeHidden_ | Boolean | Optional: also list the images an admin hid from the picker, and the shipped images while an admin turned them all off; only for admins, ignored for other users |
- Response: Array of the images of the [Header image library](DataStructure.md#header-image-library): the uploaded images by name, then the shipped images in the order of the picker.

```
"data": [
  {
    "name": "nextcloud-event-registration.webp",
    "title": "Event registration",
    "alt": "Clipboard with a check mark and a calendar on a blue gradient",
    "shipped": true
  }
]
```

### Add an image to the header image library

Admins only.

- Endpoint: `/api/v3/header-images`
- Method: `POST`
- Body: `multipart/form-data` with the image file as `image`; its file name becomes the name of the image.
- Restrictions: see [Header image library](DataStructure.md#header-image-library); an image that does not meet them, or a file name the library already has, is rejected with **Status-Code BAD_REQUEST** and a message for the admin.
- Response: **Status-Code CREATED**, the added image.

### Replace an image of the header image library

Admins only. Replaces the file of an uploaded image and keeps its file name, title, description and hidden state, so forms that show the image show the new file from then on. Shipped images cannot be replaced.

- Endpoint: `/api/v3/header-images/{name}`
- Method: `POST`
- Body: `multipart/form-data` with the image file as `image`; its own file name is ignored.
- Restrictions: as for adding an image, and the file must be of the type the extension of `name` stands for; otherwise **Status-Code BAD_REQUEST** with a message for the admin.
- Response: The image; **Status-Code NOT_FOUND** for a name the library has no uploaded image of.

### Describe an image of the header image library

Admins only. Sets the title and the description for screen readers of an uploaded image; those of the shipped images are fixed and translated.

- Endpoint: `/api/v3/header-images/{name}`
- Method: `PATCH`
- Parameters:
  | Parameter | Type   | Description                                                                                   |
  | --------- | ------ | --------------------------------------------------------------------------------------------- |
  | _title_   | String | The title shown in the picker, at most 200 characters; empty for the file name without extension |
  | _alt_     | String | The description for screen readers that the picker prefills, at most 1024 characters; empty for none |
- Response: The image; **Status-Code BAD_REQUEST** for a too long text, **Status-Code NOT_FOUND** for a name the library has no uploaded image of.

### Count the forms showing a header image

Admins only.

- Endpoint: `/api/v3/header-images/{name}/usage`
- Method: `GET`
- Response: The number of forms, also those in the trash, that show the image as header image; **Status-Code NOT_FOUND** for a name the library does not have.

```
"data": {
  "forms": 3
}
```

### Delete an image of the header image library

Admins only. Forms that show the image show no header image from then on. Shipped images cannot be deleted (**Status-Code BAD_REQUEST**), only hidden in the Forms admin settings.

- Endpoint: `/api/v3/header-images/{name}`
- Method: `DELETE`
- Response: The file name of the deleted image; **Status-Code NOT_FOUND** for a name the library does not have.

Adding, replacing and deleting images is written to the admin audit log.

## Label Endpoints

Labels are personal: each user creates their own labels to group forms in the navigation, and gives them to forms listed for them. Other users never see them. The ids of the user's labels on a form are listed as `labels` in [List owned Forms](#list-owned-forms) and [List shared Forms](#list-shared-forms). A user has at most 100 labels and a form at most 20 labels of one user.

The label list also holds one entry for each built-in navigation section ("Favorites", "Your forms", "Shared with you"), with the `type` `favorites`, `owned` or `shared` and an empty name, so the user can order and collapse them together with their labels. The server creates them when the labels are first listed or a label is first created; they cannot be renamed, deleted or given to forms, and do not count towards the 100 labels.

Labels can only be given to a form listed for the user, in the same way as [favorites](#favorite-a-form): a form permitted to all users but not shown to them can only be labelled by its owner. Labels on a form are kept while it is not listed but the user keeps access, and removed by the server once the user loses access to the form.

### List labels

- Endpoint: `/api/v3/labels`
- Method: `GET`
- Response: Array of [Label](DataStructure.md#label) objects of the authenticated user in their order, including the built-in sections.

```
"data": [
  {
    "id": 4,
    "name": "",
    "type": "favorites",
    "collapsed": false
  },
  {
    "id": 2,
    "name": "Events",
    "type": "custom",
    "collapsed": false
  },
  {
    "id": 5,
    "name": "",
    "type": "owned",
    "collapsed": true
  },
  {
    "id": 6,
    "name": "",
    "type": "shared",
    "collapsed": false
  }
]
```

### Create a label

- Endpoint: `/api/v3/labels`
- Method: `POST`
- Parameters:
  | Parameter | Type | Description |
  |-----------|--------|-------------|
  | _name_ | String | Name of the label, trimmed; 1 to 64 characters |
- Restrictions: The name must differ from the names of the user's other labels, ignoring case, and the user must have fewer than 100 labels; otherwise **400**.
- Response: **Status-Code Created**, as well as the new label, placed after the user's last label, or after the "Favorites" section for the first one.

```
"data": {
  "id": 3,
  "name": "Surveys",
  "type": "custom",
  "collapsed": false
}
```

### Rename a label

- Endpoint: `/api/v3/labels/{labelId}`
- Method: `PATCH`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _labelId_ | Integer | ID of the label |
- Parameters:
  | Parameter | Type | Description |
  |-----------|--------|-------------|
  | _name_ | String | New name of the label, with the same rules as [Create a label](#create-a-label) |
- Restrictions: **404** if the user has no label with this id, **400** for a built-in section.
- Response: **Status-Code OK**, as well as the renamed label.

### Delete a label

Deletes the label and takes it off all forms of the user.

- Endpoint: `/api/v3/labels/{labelId}`
- Method: `DELETE`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _labelId_ | Integer | ID of the label |
- Restrictions: **404** if the user has no label with this id, **400** for a built-in section.
- Response: **Status-Code OK**, as well as the id of the deleted label.

```
"data": 3
```

### Collapse a label

Stores whether the section of a label or built-in section is collapsed in the navigation of the user.

- Endpoint: `/api/v3/labels/{labelId}/collapsed`
- Method: `PUT`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _labelId_ | Integer | ID of the label or built-in section |
- Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _collapsed_ | Boolean | Whether the section is collapsed |
- Restrictions: **404** if the user has no label with this id.
- Response: **Status-Code OK**, as well as the changed label.

### Reorder labels

- Endpoint: `/api/v3/labels/order`
- Method: `PUT`
- Parameters:
  | Parameter | Type | Description |
  |-----------|------------------|-------------|
  | _labelIds_ | Array of Integer | IDs of the user's labels and built-in sections in their new order. Unknown ids are ignored; labels left out keep their order after the listed ones. |
- Response: **Status-Code OK**, as well as all labels of the user in their new order, as in [List labels](#list-labels).

### Set the labels of a form

Replaces the labels the authenticated user gave to a form.

- Endpoint: `/api/v3/forms/{formId}/labels`
- Method: `PUT`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form |
- Parameters:
  | Parameter | Type | Description |
  |-----------|------------------|-------------|
  | _labelIds_ | Array of Integer | IDs of the user's labels the form gets; an empty array removes all. Ids that are not the user's labels are ignored. |
- Restrictions:
    - Requires a form listed for the user: owned by the user, or returned by [List shared Forms](#list-shared-forms); otherwise **403** or **404**.
    - At most 20 labels; otherwise **400**.
- Response: **Status-Code OK**, as well as the ids of the labels the form has now, in ascending order.

```
"data": [1, 3]
```

## Question Endpoints

### Get all questions of a form

Returns the questions and options of the given form (without submissions).

- Endpoint: `/api/v3/forms/{formId}/questions`
- Method: `GET`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form |
- Response: An array of all questions of the form including options.
  Before the opening date (`opens`) of the form, users who can neither edit the form nor see its results get a **Forbidden** response.

```
"data": [
  {
    "id": 1,
    "correlationId": "0193b8e2-4c1a-7d2e-9f3b-000000000007",
    "formId": 3,
    "order": 1,
    "type": "dropdown",
    "isRequired": false,
    "text": "Question 1",
    "name": "something",
    "options": [
      {
        "id": 1,
        "correlationId": "0193b8e2-4c1a-7d2e-9f3b-000000000008",
        "questionId": 1,
        "text": "Option 1",
        "order": null
      },
      {
        "id": 2,
        "correlationId": "0193b8e2-4c1a-7d2e-9f3b-000000000009",
        "questionId": 1,
        "text": "Option 2",
        "order": null
      }
    ],
    "accept": [],
    "extraSettings": {}
  },
  {
    "id": 2,
    "correlationId": "0193b8e2-4c1a-7d2e-9f3b-00000000000a",
    "formId": 3,
    "order": 2,
    "type": "file",
    "isRequired": true,
    "text": "Question 2",
    "name": "something_other",
    "options": [],
    "extraSettings": {}
    "accept": ["image/*", ".pdf"],
  }
]
```

### Create a new question

- Endpoint: `/api/v3/forms/{formId}/questions`
- Method: `POST`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form |
- Parameters:
  | Parameter | Type | Optional | Description |
  |-----------|---------|----------|-------------|
  | _type_ | [QuestionType](DataStructure.md#question-types) | | The question-type of the new question |
  | _subtype_ | String | yes | _Optional_ The sub type, stored as `extraSettings.questionType`: the cell type for `grid` (`checkbox`, `number` or `radio`), `rating` (a 1 to N scale drawn as icons) or `promoter` (a fixed 0 to 10 scale) for `linearscale`. Any other value is rejected. |
  | _text_ | String | yes | _Optional_ The text of the new question. |
  | _position_ | Integer | yes | _(optional)_ 1-based position to insert the new question. When omitted the question is appended at the end. |
- Restrictions: A `grid` question needs its cell type as _subtype_. A _subtype_ for a question type without sub types is rejected with **400 Bad Request**. In a form with sections every question is in a section (see [Sections](DataStructure.md#sections)): a question or section that would add to the questions before the first section, for example a section appended below the questions of a form without sections, is rejected with **400 Bad Request** "Every question must be in a section".
- Response: The new question object. A `section` inserted or cloned at a _position_ removes the jumps of other questions that would go into its middle (see [Jumps](DataStructure.md#jumps)), and the response header `X-Forms-Adjusted` then lists them under `removed-jumps` (see [Adjustments by the server](#adjustments-by-the-server)).

```
"data": {
  "id": 3,
  "correlationId": "0193b8e2-4c1a-7d2e-9f3b-00000000000b",
  "formId": 3,
  "order": 3,
  "type": "short",
  "isRequired": false,
  "name": "",
  "text": "",
  "options": []
  "extraSettings": {}
}
```

### Get all questions of a form

Returns the requested question and options of the given form (without submissions).

- Endpoint: `/api/v3/forms/{formId}/questions/{questionId}`
- Method: `GET`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form |
  | _questionId_ | Integer | ID of the question |
 - Response: An object of the requested question including options.
   Before the opening date (`opens`) of the form, users who can neither edit the form nor see its results get a **Forbidden** response.
   A deleted question gets a **Not Found** response.

```
"data": {
    "id": 1,
    "correlationId": "0193b8e2-4c1a-7d2e-9f3b-00000000000c",
    "formId": 3,
    "order": 1,
    "type": "dropdown",
    "isRequired": false,
    "text": "Question 1",
    "name": "something",
    "options": [
      {
        "id": 1,
        "correlationId": "0193b8e2-4c1a-7d2e-9f3b-00000000000d",
        "questionId": 1,
        "text": "Option 1",
        "order": null
      },
      {
        "id": 2,
        "correlationId": "0193b8e2-4c1a-7d2e-9f3b-00000000000e",
        "questionId": 1,
        "text": "Option 2"
        "order": null
      }
    ],
    "accept": [],
    "extraSettings": {}
}
```

### Update question properties

Update a single or multiple properties of a question-object.

- Endpoint: `/api/v3/forms/{formId}/questions/{questionId}`
- Method: `PATCH`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form to request |
  | _questionId_ | Integer | ID of the question to update |
- Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _keyValuePairs_ | Array | Array of key-value pairs to update |
- Restrictions:
    - Allowed keys are _isRequired, text, name, description, extraSettings_; any other key is rejected with **Status-Code FORBIDDEN**.
    - `name` is empty, `null` or a technical name that follows the rule and is not used by another question of the form (see [Technical names](DataStructure.md#technical-names)), otherwise `400` is returned.
    - It is **not allowed** to update one of the following key-value pairs: _id, formId, order, type_. Use [Reorder questions](#reorder-questions) to change the order.
    - The sub type `extraSettings.questionType` is fixed when the question is created. An `extraSettings` value that adds, removes or changes `questionType` is rejected with **403 Forbidden**, so send the stored `questionType` with every `extraSettings` update.
    - `extraSettings.allDay` of a `datepoll` question can only change while the question has no options, otherwise the update is rejected with **403 Forbidden**. Send the stored `allDay` with every `extraSettings` update.
    - A promoter score question (`questionType` `promoter`) keeps `optionsLowest` at `0` and `optionsHighest` at `10`; send both with every `extraSettings` update, or it is rejected with **400 Bad Request**.
    - Restrictions in `extraSettings` (`lengthMin`, `lengthMax`, `numberMin`, `numberMax`, `numberExclude`, `numberInteger`, `textContains`, `textNotContains`) that do not fit the question or each other are rejected with **400 Bad Request**: a length on a short answer with a `validationType`, a required text on a long answer or on a short answer with a `validationType`, a number setting without `validationType` `number`, a minimum above its maximum, a required text longer than `lengthMax` or containing `textNotContains`, and a range without a whole number while `numberInteger` is set. The allowed values are listed in [Extra Settings](DataStructure.md#extra-settings).
- Response: **Status-Code OK**, as well as the id of the updated question. Jumps in `extraSettings` that go to the question itself, to an earlier question or into the middle of another section, and jumps of a linear scale for values outside its bounds, are removed before saving (see [Jumps](DataStructure.md#jumps)), and the response header `X-Forms-Adjusted` then holds `removed-jumps=(<question id>)` (see [Adjustments by the server](#adjustments-by-the-server)). Jumps with an invalid structure, `goTo` or `next` on a question type without it, database ids instead of correlation IDs, and targets that are not questions of the form are rejected with **Status-Code Bad Request** "Invalid extraSettings, will not update." Jumps for options that are not options of the question are removed before saving, with the same header. The server sets `extraSettings.media.type` from `extraSettings.media.url` (see [Media](DataStructure.md#media)); when it differs from the type sent, the header holds `media-type=(<question id>)`.

```
"data": 1
```

### Reorder questions

Reorders all Questions of a single form

- Endpoint: `/api/v3/forms/{formId}/questions`
- Method: `PATCH`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form, the questions belong to |
- Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _newOrder_ | Array | Array of **all** Question-IDs, ordered in the desired order |
- Restrictions: The Array **must** contain all Question-IDs corresponding to the specified form and **must not** contain any duplicates. An order that puts more questions before the first section than before is rejected with **400 Bad Request** "Every question must be in a section" (see [Sections](DataStructure.md#sections)).
- Response: Array of questionIDs and their corresponding order. Jumps that would go to the question itself, to an earlier question or into the middle of another section are removed (see [Jumps](DataStructure.md#jumps)): the questions concerned also carry their new `extraSettings`, and the response header `X-Forms-Adjusted` then lists their ids, e.g. `X-Forms-Adjusted: removed-jumps=(3 7)`, or holds `removed-jumps` alone for more than 100 questions (see [Adjustments by the server](#adjustments-by-the-server)).
  An id of a deleted question gets a **Not Found** response.

```
"data": {
  "1": {
    "order": 1
  },
  "2": {
    "order": 3
  },
  "3": {
    "order": 2
  }
}
```

### Delete a question

- Endpoint: `/api/v3/forms/{formId}/questions/{questionId}`
- Method: `DELETE`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form containing the question |
  | _questionId_ | Integer | ID of the question to delete |
- Response: **Status-Code OK**, as well as the id of the deleted question. Deleting the first section moves the next section up to its place, so its questions stay in a section (see [Sections](DataStructure.md#sections)); jumps that become backward by this are removed, and the response header `X-Forms-Adjusted` then lists their questions, e.g. `X-Forms-Adjusted: removed-jumps=(3 7)` (see [Adjustments by the server](#adjustments-by-the-server)).

```
"data": 4
```

### Clone a question

Creates a clone of a question with all its options.

- Endpoint: `/api/v3/forms/{formId}/questions?fromId={questionId}`
- Method: `POST`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form containing the question |
  | _questionId_ | Integer | ID of the question to clone |
- Parameters:
  | Parameter | Type | Optional | Description |
  |-----------|---------|----------|-------------|
  | _position_ | Integer | yes | _(optional)_ 1-based position to insert the cloned question. When omitted the clone is appended at the end. |
  The question may belong to another form the user can edit.
- Response: Returns cloned question object with the new ID set. A clone is a copy of one question and follows the rules of [Copy questions](#copy-questions).

```
See section 'Create a new question'.
```

### Copy questions

Copies questions with all their options into a form, in the order given. The questions may belong to this form or to other forms the user can edit.

- Endpoint: `/api/v3/forms/{formId}/questions/copy`
- Method: `POST`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form to copy the questions into |
- Parameters:
  | Parameter | Type | Optional | Description |
  |-----------|---------|----------|-------------|
  | _fromIds_ | Array of Integers | | IDs of the questions to copy, in the order of the copies, at most 1000 |
  | _position_ | Integer | yes | 1-based position of the first copy. When omitted the copies are appended at the end. |
- Restrictions: Copies must not put more questions before the first section of the form, **Status-Code Bad Request** "Every question must be in a section" (see [Sections](DataStructure.md#sections)). Questions of the type `datetime` cannot be copied from another form, **Status-Code Bad Request** "Datetime question type no longer supported". A question that does not exist and a question of a form the user cannot edit both get a **Not Found** response, and the request counts as a failed attempt for brute force protection. The questions are copied all or none.
- Response: **Status-Code Created**, the copies in their order, each with its options.
  - A copy keeps the `correlationId` of the question and of its options unless the form holds the `correlationId` of the question or of one of its options already, deleted questions included; then the copy and its options get new ones.
  - A copy keeps the technical `name` of the question unless the form uses it already, deleted questions included; then the name gets the first free suffix `_2`, `_3`, …, shortened to 200 characters, also when the name breaks the rule of [Technical names](DataStructure.md#technical-names). The options of a copy keep their technical names, which only need to be unique within their question.
  - Jumps between copied questions go to the copies. Jumps to questions that are not in the form, to the copy itself, to an earlier question or into the middle of another section are removed (see [Jumps](DataStructure.md#jumps)), and the response header `X-Forms-Adjusted` then lists the copies and other questions of the form concerned under `removed-jumps` (see [Adjustments by the server](#adjustments-by-the-server)).
  - Media of the copies and of their options is checked as when it is saved (see [Media](DataStructure.md#media)): media that is not valid is removed, and so is media of a question of another form that is shared from outside the team folder when the form belongs to a team. The header lists these copies under `removed-media`; the type of the other media is detected again, and the header lists the copies whose type changed under `media-type`.

```
[
  {
    "id": 21,
    "correlationId": "0193b8e2-4c1a-7d2e-9f3b-6a2c41d0e1f5",
    "formId": 3,
    "order": 4,
    "type": "short",
    "isRequired": false,
    "text": "Your e-mail address",
    "name": "email_2",
    "description": "",
    "extraSettings": {},
    "options": [],
    "accept": []
  }
]
```

## Option Endpoints

Contains only manipulative question-endpoints. To retrieve options, request the full form data.

### Create a new Option

- Endpoint: `/api/v3/forms/{formId}/questions/{questionId}/options`
- Method: `POST`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form containing the question |
  | _questionId_ | Integer | ID of the question, the new option will belong to |
- Parameters:
  | Parameter | Type | Optional | Description |
  |-----------|---------|----------|-------------|
  | _optionTexts_ | Array | | Array of strings containing the new options |
  | _optionType_ | [Option Types](DataStructure.md#Option-Types) | yes | The option-type to assign to the new options (e.g. `row`). Defaults to `choice`. |
- Restrictions: Options can only be added to `dropdown`, `multiple`, `multiple_unique`, `ranking` and `datepoll` questions, with option type `choice`, and to `grid` questions, with option type `row` or `column`. For `datepoll`, each text must be a unique Unix timestamp in seconds, or a unique date `YYYY-MM-DD` when the question's `extraSettings.allDay` is `true`. Any other question type or option type is rejected with **400 Bad Request**.
- Response: The new array of option objects

```
"data": [
  {
    "id": 7,
    "correlationId": "0193b8e2-4c1a-7d2e-9f3b-00000000000f",
    "questionId": 1,
    "order": 1,
    "text": "test",
    "optionType": "choice",
    "media": null
  }
]
```

### Update option properties

Update a single or all properties of an option-object

- Endpoint: `/api/v3/forms/{formId}/questions/{questionId}/options/{optionId}`
- Method: `PATCH`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form containing the question and option |
  | _questionId_ | Integer | ID of the question, the new option will belong to |
  | _optionId_ | Integer | ID of the option to update |
- Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _keyValuePairs_ | Array | Array of key-value pairs to update |
- Restrictions: Allowed keys are _text, name, order, optionType, media_; any other key is rejected with **Status-Code FORBIDDEN**.
  `name` is empty, `null` or a technical name that follows the rule, is not `other` and is not used by another option, row or column of the question (see [Technical names](DataStructure.md#technical-names)), otherwise `400` is returned. Options of a `datepoll` question take no name.
  For a `datepoll` question, a new `text` must be a Unix timestamp in seconds, or a date `YYYY-MM-DD` when `extraSettings.allDay` is `true`, that is not already a slot of the question, otherwise `400` is returned. The slots are ordered by time again after the update.
  `media` is an image object or `null` (see [Media](DataStructure.md#media)) and only allowed on options of `multiple` and `multiple_unique` questions; otherwise, or with an invalid object, `400` is returned.
- Response: **Status-Code OK**, as well as the id of the updated option. The server sets `media.type` from `media.url`; when it differs from the type sent, the header `X-Forms-Adjusted` holds `media-type=(<question id>)` (see [Adjustments by the server](#adjustments-by-the-server)).

```
"data": 7
```

### Delete an option

- Endpoint: `/api/v3/forms/{formId}/questions/{questionId}/options/{optionId}`
- Method: `DELETE`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form containing the question and option |
  | _questionId_ | Integer | ID of the question, the new option will belong to |
  | _optionId_ | Integer | ID of the option to delete |
- Response: **Status-Code OK**, as well as the id of the deleted option. The jumps of the question for this option are removed (see [Jumps](DataStructure.md#jumps)), and the response header `X-Forms-Adjusted` then holds `removed-jumps=(<question id>)` (see [Adjustments by the server](#adjustments-by-the-server)).
  An option or question that does not exist, and a deleted question, get a **Not Found** response.

```
"data": 7
```

### Reorder options

- Endpoint: `/api/v3/forms/{formId}/questions/{questionId}/options`
- Method: `PATCH`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form containing the question and option |
  | _questionId_ | Integer | ID of the question, the new option will belong to |
- Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _newOrder_ | Array | Array of **all** option IDs, ordered in the desired order |
  | _optionType_ | [QuestionType](DataStructure.md#question-types) | _optional_ option type to reorder (e.g. `row`). |
- Restrictions: The Array **must** contain all option IDs corresponding to the specified question and **must not** contain any duplicates.
  The slots of a `datepoll` question are always ordered by time and cannot be reordered, the request returns `400`.
- Response: Array of optionIds and their corresponding order.

## Sharing Endpoints

### Add a new Share

- Endpoint: `/api/v3/forms/{formId}/shares`
- Method: `POST`
- Url-Parameters:
  | Parameter | Type | Description |
  |--------------|----------|-------------|
  | _formId_ | Integer | ID of the form to share |
- Parameters:
  | Parameter | Type | Description |
  |--------------|----------|-------------|
  | _shareType_ | String | NC-shareType, out of the used shareTypes. |
  | _shareWith_ | String | User/Group for the share. Not used for link-shares. |
  | _permissions_ | String[] | Permissions of the sharees as a list, see [DataStructure](DataStructure.md#Permissions). |
  | _readOnlyAnswers_ | Object | _optional_, only for link shares: the answers respondents cannot change, by question id and in the format of a submission. |
- Response: **Status-Code OK**, as well as the new share object.

```
"data": {
  "id": 3,
  "formId": 3,
  "shareType": 0,
  "shareWith": "user3",
  "permissions": ["submit"],
  "createdBy": null,
  "readOnlyAnswers": null,
  "displayName": "User 3 Displayname",
  "canEdit": true
}
```

### Update a Share

- Endpoint: `/api/v3/forms/{formId}/shares/{shareId}`
- Method: `PATCH`
- Url-Parameters:
  | Parameter | Type | Description |
  |------------------|----------|-------------|
  | _formId_ | Integer | ID of the form containing the share |
  | _shareId_ | Integer | ID of the share to update |
- Parameters:
  | Parameter | Type | Description |
  |------------------|----------|-------------|
  | _keyValuePairs_ | Array | Array of key-value pairs to update |
- Restrictions:
  - Allowed keys are _permissions_, _token_ and _readOnlyAnswers_.
  - _token_ updates are only available when the admin setting _allowCustomPublicShareTokens_ is enabled.
  - _token_ can only be updated on link shares.
  - _token_ must be unique among link shares and only contain alphanumeric characters.
  - _token_ length must be between 8 and 256 characters.
  - _permissions_ must be a list (a JSON array, not an object).
  - _permissions_ of a link share may only contain `submit`, `embed`, `results_summary` and `results_responses`; these last two are only allowed on link shares, and `results_responses` only together with `results_summary`.
  - _readOnlyAnswers_ can only be updated on link shares. It replaces all read-only answers of the link; `null` or an empty object removes them. Each question must exist and each answer must be complete and valid, also for questions that are not required. Section, content, file and date poll questions cannot have one.
- Response: **Status-Code OK**, as well as the id of the share object.

```
"data": 5
```

### Delete a Share

- Endpoint: `/api/v3/forms/{formId}/shares/{shareId}`
- Method: `DELETE`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form containing the share |
  | _shareId_ | Integer | ID of the share to delete |
- Response: **Status-Code OK**, as well as the id of the deleted share.

```
"data": 5
```

### Generate a new Share Token

Generates a new random token that can be used as a custom share link token. This endpoint is used when custom public share tokens are enabled by the admin setting _allowCustomPublicShareTokens_.

- Endpoint: `/api/v3/token`
- Method: `GET`
- Parameters: None
- Response: **Status-Code OK**, as well as the generated token string.

```
"data": {
  "token": "abcdefghijklmn1234567890"
}
```

## Submission Endpoints

### Get Form Submissions

Get all Submissions to a Form

- Endpoint: `/api/v3/forms/{formId}/submissions`
- Method: `GET`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form to get the submissions for |
- Parameters:
  | Parameter | Type | Description |
  |------------------|----------|-------------|
  | _query_ | String | Phrase for full text search |
  | _limit_ | Integer | How many items to get |
  | _offset_ | Integer | How many items to skip for a pagination |
  | _before_ | Integer | Optional Unix timestamp, only submissions older than it. A submission's `timestamp` is the time it was submitted or last edited |
  | _after_ | Integer | Optional Unix timestamp, only submissions at or after it |
- Restrictions: _before_ and _after_ are Unix timestamps in seconds between 0 and 2147483647, otherwise the request is rejected with **400 Bad Request**. They cannot be combined with _fileFormat_, which always downloads all submissions; such a request is rejected with **400 Bad Request**. _before_ and _after_ need Forms 6.0; older versions ignore them and return all submissions, so check `capabilities.forms.version` first.
- Response: An Array of all submissions, sorted as newest first, as well as an array of the corresponding questions, without content blocks and sections.
  Answers to deleted questions are left out, and the search does not match them.
  Each answer carries the correlation ID of its question, and choice, checkbox and dropdown answers that match an option that of the option; each submission carries its answers by the key of their question in `answersByKey` (see [Answer keys](DataStructure.md#answer-keys)).

```
"data": {
  "submissions": [
    {
      "id": 6,
      "formId": 3,
      "userId": "jonas",
      "timestamp": 1611274453,
      "answers": [
        {
          "id": 8,
          "submissionId": 6,
          "questionId": 1,
          "text": "Option 3"
        },
        {
          "id": 9,
          "submissionId": 6,
          "questionId": 2,
          "text": "One more."
        },
      ],
      "userDisplayName": "jonas"
    },
    {
      "id": 5,
      "formId": 3,
      "userId": "jonas",
      "timestamp": 1611274433,
      "answers": [
        {
          "id": 5,
          "submissionId": 5,
          "questionId": 1,
          "text": "Option 2"
        },
        {
          "id": 6,
          "submissionId": 5,
          "questionId": 2,
          "text": "This is an answer."
        },
      ],
      "userDisplayName": "jonas"
    }
  ],
  "questions": [
    {
      "id": 1,
      "correlationId": "0193b8e2-4c1a-7d2e-9f3b-000000000013",
      "formId": 3,
      "order": 1,
      "type": "dropdown",
      "isRequired": false,
      "text": "Question 1",
      "options": [
        {
          "id": 1,
          "correlationId": "0193b8e2-4c1a-7d2e-9f3b-000000000014",
          "questionId": 1,
          "text": "Option 1",
          "order": null
        },
        {
          "id": 27,
          "correlationId": "0193b8e2-4c1a-7d2e-9f3b-000000000015",
          "questionId": 1,
          "text": "Option 2",
          "order": null
        },
        {
          "id": 30,
          "correlationId": "0193b8e2-4c1a-7d2e-9f3b-000000000016",
          "questionId": 1,
          "text": "Option 3",
          "order": null
        }
      ],
      "extraSettings": {}
    },
    {
      "id": 2,
      "correlationId": "0193b8e2-4c1a-7d2e-9f3b-000000000017",
      "formId": 3,
      "order": 2,
      "type": "short",
      "isRequired": true,
      "text": "Question 2",
      "options": [],
      "extraSettings": {}
    }
  ],
  "filteredSubmissionsCount": 40
}
```

### Get the summary of Form Submissions

Get the answer totals per question of a form, for the results summary. Users without the `results` permission, who may see the results of their own submissions, get the totals of their own submissions.

- Endpoint: `/api/v3/forms/{formId}/summary`
- Method: `GET`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form to get the summary for |
- Response: The questions of the form as in [Get Form Submissions](#get-form-submissions), the number of submissions and one summary per question that can be answered, without answers to deleted questions. Every summary has the `questionId` and `noResponse`, the number of submissions without an answer to the question, and one of these totals:
  | Question types | Property | Content |
  |----------------|----------|---------|
  | `multiple`, `multiple_unique`, `dropdown`, `linearscale` | `counts` | Number of answers per answer text |
  | `ranking` | `ranks` | Per ranked option the number of rankings and the sum of its positions, counted from 1 |
  | `grid` | `cells` | Per answered cell the number of answers and, for number grids, the sum of the values |
  | `datepoll` | `votes` | Per submission with an answer, in the order of the submissions, newest first: its `submissionId`, `userId` and `userDisplayName` and its votes as `text`, the JSON object of option id and `yes`, `no` or `maybe` |
  | all other types | `answers` | Every answer as `text`, per submission in the order of the submissions, newest first; with `fileId` for uploaded files, and date and time ranges as one answer with an `end` |

```
"data": {
  "questions": [ … ],
  "submissionsCount": 3,
  "summaries": [
    {
      "questionId": 1,
      "noResponse": 1,
      "counts": [
        { "text": "Option 2", "count": 1 },
        { "text": "Option 3", "count": 1 }
      ]
    },
    {
      "questionId": 2,
      "noResponse": 0,
      "answers": [
        { "text": "One more." },
        { "text": "This is an answer." },
        { "text": "Last one" }
      ]
    }
  ]
}
```

### Get the public summary of Form Submissions

Get the summary of all submissions to a form through a public link share with the `results_summary` permission, without login, in the format of [Get the summary of Form Submissions](#get-the-summary-of-form-submissions). Contains the summaries of `multiple`, `multiple_unique`, `dropdown`, `linearscale`, `ranking` and `grid` questions, and with the `results_responses` permission also those of the other questions except `file`. All answers to a choice or dropdown question that match none of its options, such as "Other" answers, are counted together under the text `system-other-answer:`. Date poll votes carry an empty `userId`, and the display name "Anonymous response" for respondents who were not logged in or no longer exist. Available once the form has opened, also after it has closed.

- Endpoint: `/api/v3/forms/{formId}/summary/{shareHash}`
- Method: `GET`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form to get the summary for |
  | _shareHash_ | String | Token of the public link share |
- Response: As [Get the summary of Form Submissions](#get-the-summary-of-form-submissions). **404 Not Found** (throttled) if the form has no link share with this token that has the `results_summary` permission, **403 Forbidden** if the form is not yet open.

### Get the public Form Submissions

Get the submissions to a form through a public link share with the `results_responses` permission, without login. Available once the form has opened, also after it has closed.

- Endpoint: `/api/v3/forms/{formId}/responses/{shareHash}`
- Method: `GET`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form to get the submissions for |
  | _shareHash_ | String | Token of the public link share |
- Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _limit_ | Integer | How many items to get, from 1 to 1000, default 20 |
  | _offset_ | Integer | How many items to skip for a pagination |
- Response: As [Get Form Submissions](#get-form-submissions), newest first, with the display name of the respondent as `userDisplayName` ("Anonymous response" for anonymous submissions and those of deleted users), but without `userId` and without answers to `file` questions. `filteredSubmissionsCount` is the number of all submissions. **404 Not Found** (throttled) if the form has no link share with this token that has the `results_responses` permission, **403 Forbidden** if the form is not yet open.

### Get Submissions as csv (Download)

Returns all submissions to the form in form of a csv-file.

- Endpoint: `/api/v3/forms/{formId}/submissions?fileFormat={fileFormat}`
- Method: `GET`
- Url-Parameters:
  | Parameter | Type | Description |
  |--------------|---------|-------------|
  | _formId_ | Integer | Id of the form to get the submissions for |
  | _fileFormat_ | String | `csv|ods|xlsx` |
  | _technicalKeys_ | Boolean | Optional, default `false`. Use technical keys instead of texts |
- Response: A Data Download Response containing the headers `Content-Disposition: attachment; filename="Form 1 (responses).csv"` and `Content-Type: text/csv;charset=UTF-8`. The actual data contains all submissions to the referred form, without answers to deleted questions, formatted as comma separated and escaped csv. For file format `ods` or `xlsx` the Download Response contains an Open Document Spreadsheet or an Office Open XML Spreadsheet file.
- Columns: _Submission ID_, _User ID_, _User display name_ and _Timestamp_, then one column per question; sections have no column. Grid, ranking and date poll questions have one column per row, option or grid cell. Anonymous submissions have an empty _User ID_ and the display name `Anonymous user`. In CSV the timestamp is in ISO 8601 format; in `ods` and `xlsx` it is a date cell.
- Row 1 holds the column headers, row 2 the column IDs, hidden in `ods` and `xlsx`: `submission_id`, `user_id`, `user_display_name`, `timestamp` and `question-id-<questionId>`, followed by `-<optionId>` for a column per row or option and `-<rowId>-<columnId>` for a grid cell. The submissions follow from row 3 on, oldest first.
- A file linked to the form is synchronized by these IDs: columns whose ID and rows whose submission ID are no longer part of the export are removed, then rows 1 and 2 are written in the order of the export, existing submissions are updated in their row and new ones are appended.

```
"Submission ID","User ID","User display name","Timestamp","Question 1","Question 2"
"submission_id","user_id","user_display_name","timestamp","question-id-1","question-id-2"
"5","jonas","jonas","2021-01-22T00:45:57+00:00","Option 3","NextAnswer"
"6","jonas","jonas","2021-01-22T00:47:29+00:00","Option 2","Answer"
```

With _technicalKeys_, the column headers of questions are their keys as described in [Answer keys](DataStructure.md#answer-keys), joined with a dot to the keys of the option or grid row and column for columns per option. The answers of a `multiple`, `multiple_unique` or `dropdown` question are one JSON list in its column, the same list as in [`answersByKey`](DataStructure.md#answer-keys): option keys, `{"other": "<text>"}` and `{"deleted": "<text>"}`, for example `["red",{"other":"teal"}]`, so that a text cannot be mistaken for an option key. Grid answers are the keys of their options. The columns for submission, user and timestamp and the column IDs in row 2 stay as they are.

```
"Submission ID","User ID","User display name","Timestamp","colour","email"
"submission_id","user_id","user_display_name","timestamp","question-id-1","question-id-2"
"6","jonas","jonas","2021-01-22T00:47:29+00:00","[""option_2""]","jonas@example.com"
```

### Export Submissions to Cloud (Files-App)

Creates a csv file and stores it to the cloud, resp. Files-App.

- Endpoint: `/api/v3/forms/{formId}/submissions/export`
- Method: `POST`
- Url-Parameters:
  | Parameter | Type | Description |
  |--------------|---------|-------------|
  | _formId_ | Integer | ID of the form to get the submissions for |
- Parameters:
  | Parameter | Type | Description |
  |--------------|---------|-------------|
  | _path_ | String | Path within User-Dir, to store the file to. Without it the file linked to the form is updated, with the format and keys it is linked with |
  | _fileFormat_ | String | csv|ods|xlsx |
  | _technicalKeys_ | Boolean | Optional, default `false`. Use technical keys as with the download |
- Response: Stores the file to the given path and returns the fileName.

```
"data": "Form 2 (responses).csv"
```

### Delete Submissions

Delete all Submissions to a form, or only those older than a given time, with their answers and uploaded files. The uploaded files go to the trash bin of the form owner, those of a team form are deleted from the team folder; files moved out of the form's folder in `Forms` stay.

- Endpoint: `/api/v3/forms/{formId}/submissions`
- Method: `DELETE`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form to delete the submissions for |
- Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _before_ | Integer | Optional Unix timestamp, only submissions older than it are deleted |
- Restrictions: _before_ is a Unix timestamp in seconds and must neither be negative nor lie in the future, otherwise the request is rejected with **400 Bad Request**. _after_ is not supported here and rejected with **400 Bad Request**. _before_ needs Forms 6.0; older versions ignore it and delete all submissions, so check `capabilities.forms.version` first.
- Response: **Status-Code OK**, as well as the id of the corresponding form.

```
"data": 3
```

### Upload a file

Upload a file to a file question before form submission. Each uploaded file is stored temporarily and bound to the given `formId` and `questionId`. The response includes an `uploadToken` that must be sent back when submitting the form, together with `uploadedFileId`.

- Endpoint: `/api/v3/forms/{formId}/submissions/files/{questionId}`
- Method: `POST`
- Url-Parameters:
  | Parameter | Type | Description |
  |--------------|----------------|-------------|
  | _formId_ | Integer | ID of the form to upload the file to |
  | _questionId_ | Integer | ID of the file question to upload the file to |
- Parameters:
  | Parameter | Type | Description |
  |--------------|----------------|-------------|
  | _files_ | Array of files | Files to upload |
  | _shareHash_ | String | optional, only necessary for uploads on a public share link |
- Response: **Status-Code OK**, as well as a list of uploaded files.
  An upload for a question that is not a file question gets a **Bad Request** response, and a deleted question gets a **Not Found** response.

```
"data": [
  {
    "uploadedFileId": 42,
    "fileName": "document.pdf",
    "uploadToken": "a1b2c3d4e5f6..."
  }
]
```

When submitting the form, each file answer must include both `uploadedFileId` and `uploadToken` from this response for the same `questionId`. Uploads from other forms, questions, or sessions are rejected.

### Get a specific submission

Get a specific submission of a form. Viewing another user's submission requires the `results` permission; otherwise only the submission owner may view it.

- Endpoint: `/api/v3/forms/{formId}/submissions/{submissionId}`
- Method: `GET`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form containing the submission |
  | _submissionId_ | Integer | ID of the submission to get |
- Response: The submission (the controller appends `userDisplayName`), with the answer fields and `answersByKey` as in [Get Form Submissions](#get-form-submissions).

```
"data": {
  "id": 6,
  "formId": 3,
  "userId": "jonas",
  "timestamp": 1611274453,
  "answers": [
    {
      "id": 8,
      "submissionId": 6,
      "questionId": 1,
      "text": "Option 3"
    },
    {
      "id": 9,
      "submissionId": 6,
      "questionId": 2,
      "text": "One more."
    }
  ],
  "userDisplayName": "jonas"
}
```

### Insert a Submission

Store Submission to Database

- Endpoint: `/api/v3/forms/{formId}/submissions`
- Method: `POST`
- Url-Parameters:
  | Parameter | Type | Description |
  |--------------|----------------|-------------|
  | _formId_ | Integer | ID of the form to upload the file to |
- Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _answers_ | Array | Array of answers |
  | _shareHash_ | String | optional, only neccessary for submissions to a public share link |
- Restrictions: The array of answers has the following structure:
    - QuestionID as key
    - An **array** of values as value --> Even for short Text Answers, wrapped into Array.
    - For Question-Types with pre-defined answers (`multiple`, `multiple_unique`, `dropdown`), the array contains the corresponding option-IDs, each as a number or as a string of exactly its digits, e.g. `12` or `"12"`, but not `"012"` or `" 12"`. A `multiple` answer that contains an option or the answer "Other" more than once is rejected with **400 Bad Request**.
    - For linear scale questions (`linearscale`), the array contains one value between `optionsLowest` and `optionsHighest`, as a number or as a string of exactly its digits, e.g. `4` or `"4"`, but not `"04"` or `4.0`.
    - For `datepoll`, the value is an object of slot id to `yes`, `no`, or `maybe`, not an array. `maybe` is valid only when the question allows it. Each slot is stored as a Unix timestamp in seconds, or as a date `YYYY-MM-DD` when the question's `extraSettings.allDay` is `true`.
    - For File-Uploads, the array contains objects with `uploadedFileId` and `uploadToken` (both from the [Upload a file] endpoint for the same `questionId`).
    - Answers to questions that the [jumps](DataStructure.md#jumps) of the answers skip are ignored, and a skipped required question needs no answer. At a question that has no answer and a jump per answer past the following question, the path leaves the section towards the `next` target of the section, else the following section, else the end of the form, so the questions after an optional one left empty in its section need no answer either.
    - An answer "Other" is `system-other-answer:` followed by its text. The text must not be empty where the question has a jump for the answer "Other", as the answer decides the path there. Where the question restricts the answer length (`lengthMin`/`lengthMax` in its extra settings), a non-empty text outside the limits is rejected with **400 Bad Request**.
    - The text of a `short` or `long` answer, of an answer "Other" and of each number in a grid can have at most 4096 characters, or `lengthMax` where the question sets it. A longer one is rejected with **400 Bad Request**.
    - A `section` takes no answer: a non-empty array of values for a section on the respondent's path, even `[""]`, is rejected with **400 Bad Request** "Question "…" does not take an answer." An answer that is not an array of values gets the usual "Invalid answer for question "…".", and answers to sections the jumps skip are ignored like those to skipped questions.

```
  {
    "1":[27,32],              // dropdown or multiple
    "2":["ShortTextAnswer"],  // All Text-Based Question-Types
    "3":[                     // File-Upload
      {"uploadedFileId": 42, "uploadToken": "a1b2c3d4e5f6..."},
      {"uploadedFileId": 43, "uploadToken": "f6e5d4c3b2a1..."}
    ],
    "4":{"10":"yes","11":"no"} // datepoll: slot id to yes, no, or maybe
}
```

- Response: **Status-Code OK**.

### Update a Submission

Update an existing submission (only allowed when `allowEditSubmissions` is set on the form).

- Endpoint: `/api/v3/forms/{formId}/submissions/{submissionId}`
- Method: `PUT`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form containing the submission |
  | _submissionId_ | Integer | ID of the submission to update |
- Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _answers_ | Array | Array of answers (same structure as insert submission POST) |
- Restrictions:
    - The form must have `allowEditSubmissions` enabled.
    - Only the user who created the submission may update it.
    - Answers are validated the same way as on submit.
    - The answers replace all stored answers of the submission; answers to questions the [jumps](DataStructure.md#jumps) skip are not stored.
- Response: **Status-Code OK**, as well as the id of the updated submission.

```
"data": 5
```

### Delete a single Submission

- Endpoint: `/api/v3/forms/{formId}/submissions/{submissionId}`
- Method: `DELETE`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form containing the submission |
  | _submissionId_ | Integer | ID of the submission to delete |
- Response: **Status-Code OK**, as well as the id of the deleted submission.

```
"data": 5
```

## Error Responses

All Endpoints return one of the following Error-Responses, if the request is not properly raised. This also results in a different `ocs:meta` object.

### 400 - Bad Request

This returns in case the Request is not properly set. This can e.g. include:

- The corresponding form can not be found
- Request Parameters are wrong (including formatting or type of parameters)

```
"ocs": {
"meta": {
"status": "failure",
"statuscode": 400,
"message": ""
},
"data": []
}
```

### 403 - Forbidden

This returns in case the authenticated user is not allowed to access this resource/endpoint. This can e.g. include:

- The user has no write access to the form (only form owner is allowed to edit)
- The user is not allowed to submit to the form (access-settings, form not yet open or expired, already submitted)

```
"ocs": {
"meta": {
"status": "failure",
"statuscode": 403,
"message": ""
},
"data": []
}
```

### 412 - Precondition Failed

This Error is not produed by the Forms-API, but comes from Nextclouds OCS API. Typically this is the result when missing the Request-Header `OCS-APIRequest: true`.

```
{
"message": "CSRF check failed"
}
```
