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

- In API version 3.0 the following endpoints were introduced/changed:
    - `GET /api/v3/forms/{formId}/questions` to get all questions of a form
    - `GET /api/v3/forms/{formId}/questions/{questionId}` to get a single question
    - `POST /api/v3/forms/{formId}/questions/{questionId}/options` does now accept more options at once
    - `PATCH /api/v3/forms/{formId}/questions/{questionId}/options` to reorder the options (request body `newOrder`, optional `optionType`)
    - `POST /api/v3/forms/{formId}/submissions/files/{questionId}` to upload a file to a file question before submitting the form (response includes `uploadToken`; submissions must include it with `uploadedFileId`)
    - `GET /api/v3/forms/{formId}/submissions/{submissionId}` to get a single submission
    - `PUT /api/v3/forms/{formId}/submissions/{submissionId}` to update an existing submission
    - `POST /api/v3/forms/{formId}/submissions` returns the `submissionId` and, for forms with a [result webhook](DataStructure.md#result-webhook), a `resultToken`
    - `POST /api/v3/forms/{formId}/submissions/{submissionId}/result` to get the result of the form's result webhook for a new submission
    - `POST /api/v3/forms/{formId}/result-webhook/test` to send a test request to the result webhook of a form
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

Returns condensed objects of all Forms beeing owned by the authenticated user.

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
    "lockedUntil": null
  },
  {
    "id": 3,
    "hash": "em4djk8B9BpXnkYG",
    "title": "Form 1",
    "expires": 0,
    "opens": 0,
    "permissions": [
      "edit",
      "results",
      "submit"
    ],
    "partial": true,
    "state": 0,
    "lockedBy": "someUser"
    "lockedUntil": 123456789
  }
]
```

### List shared Forms

Returns condensed objects of all Forms, that are shared & shown to the authenticated user and that have not expired yet.

- Endpoint: `/api/v3/forms?type=shared`
- Method: `GET`
- Parameters: None
- Response: Array of condensed Form Objects, sorted as newest first, similar to [List owned Forms](#list-owned-forms).

```
See above, 'List owned forms'
```

### Create a new Form

- Endpoint: `/api/v3/forms`
- Method: `POST`
- Parameters: None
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
  "isAnonymous": false,
  "submitMultiple": true,
  "allowEditSubmissions": false,
  "showExpiration": false,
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
      "formId": 3,
      "order": 1,
      "type": "dropdown",
      "isRequired": false,
      "text": "Question 1",
      "name": "something",
      "options": [
        {
          "id": 1,
          "questionId": 1,
          "text": "Option 1",
          "order": null
        },
        {
          "id": 2,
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
- Response: Returns the full object of the new form. See [Request full data of a Form](#request-full-data-of-a-form)

```
See section 'Request full data of a form'.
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
- Restrictions:
    - It is **not allowed** to update one of the following key-value pairs: _id, hash, ownerId, created_
    - To transfer the ownership of a form to another user, you must only send a single _keyValuePair_ containing the key `ownerId` and the user id of the new owner.
    - To link a file for submissions, the _keyValuePairs_ need to contain the keys `path` and `fileFormat`
    - To unlink a file for submissions, the _keyValuePairs_ need to contain the keys `fileId` and `fileFormat` need to contain the value `null`
    - `opens` and `expires` must be non-negative unix timestamps, `0` means not set
    - If both `opens` and `expires` are set (not `0`), `opens` must be before `expires`
    - `resultWebhookUrl` and `resultWebhookSecret` can only be set if the administrator allows the result webhook for the current user.
      The URL must use `https` (or `http` for hosts the administrator allowed as `http://host`), contain no credentials
      and match the administrator's allowed hosts, if any.
      An empty string or `null` removes the value. `resultWebhookSecretSet` can not be updated.
- Response: **Status-Code OK**, as well as the id of the updated form.

```
"data": 3
```

### Delete a form

- Endpoint: `/api/v3/forms/{formId}`
- Method: `DELETE`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form to delete |
- Response: **Status-Code OK**, as well as the id of the deleted form.

```
"data": 3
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
    "formId": 3,
    "order": 1,
    "type": "dropdown",
    "isRequired": false,
    "text": "Question 1",
    "name": "something",
    "options": [
      {
        "id": 1,
        "questionId": 1,
        "text": "Option 1",
        "order": null
      },
      {
        "id": 2,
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
- Restrictions: A `grid` question needs its cell type as _subtype_. A _subtype_ for a question type without sub types is rejected with **400 Bad Request**.
- Response: The new question object.

```
"data": {
  "id": 3,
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
    "formId": 3,
    "order": 1,
    "type": "dropdown",
    "isRequired": false,
    "text": "Question 1",
    "name": "something",
    "options": [
      {
        "id": 1,
        "questionId": 1,
        "text": "Option 1",
        "order": null
      },
      {
        "id": 2,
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
    - It is **not allowed** to update one of the following key-value pairs: _id, formId, order, type_.
    - The sub type `extraSettings.questionType` is fixed when the question is created. An `extraSettings` value that adds, removes or changes `questionType` is rejected with **403 Forbidden**, so send the stored `questionType` with every `extraSettings` update.
    - A promoter score question (`questionType` `promoter`) keeps `optionsLowest` at `0` and `optionsHighest` at `10`; send both with every `extraSettings` update, or it is rejected with **400 Bad Request**.
- Response: **Status-Code OK**, as well as the id of the updated question.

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
- Restrictions: The Array **must** contain all Question-IDs corresponding to the specified form and **must not** contain any duplicates.
- Response: Array of questionIDs and their corresponding order.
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
- Response: **Status-Code OK**, as well as the id of the deleted question.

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
- Response: Returns cloned question object with the new ID set.

```
See section 'Create a new question'.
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
- Restrictions: Options can only be added to `dropdown`, `multiple`, `multiple_unique` and `ranking` questions, with option type `choice`, and to `grid` questions, with option type `row` or `column`. Any other question type or option type is rejected with **400 Bad Request**.
- Response: The new array of option objects

```
"data": [
  {
    "id": 7,
    "questionId": 1,
    "order": 1,
    "text": "test",
    "optionType": "choice"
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
- Restrictions: It is **not allowed** to update one of the following key-value pairs: _id, questionId_.
- Response: **Status-Code OK**, as well as the id of the updated option.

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
- Response: **Status-Code OK**, as well as the id of the deleted option.
  An option or question that does not exist, and a deleted question, get a **Not Found** response.

```
"data": 7
```

### Reorder options

- Endpoint: `/api/v3/forms/{formId}/questions/{questionId}/options`
- Method: `PATCH`
- Url-Parameter:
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
  | _permissions_ | String[] | Permissions of the sharees, see [DataStructure](DataStructure.md#Permissions). |
- Response: **Status-Code OK**, as well as the new share object.

```
"data": {
  "id": 3,
  "formId": 3,
  "shareType": 0,
  "shareWith": "user3",
  "permissions": ["submit"],
  "displayName": "User 3 Displayname"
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
  - Allowed keys are _permissions_ and _token_.
  - _token_ updates are only available when the admin setting _allowCustomPublicShareTokens_ is enabled.
  - _token_ can only be updated on link shares.
  - _token_ must be unique among link shares and only contain alphanumeric characters.
  - _token_ length must be between 8 and 256 characters.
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
- Response: An Array of all submissions, sorted as newest first, as well as an array of the corresponding questions.
  Answers to deleted questions are left out, and the search does not match them.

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
      "formId": 3,
      "order": 1,
      "type": "dropdown",
      "isRequired": false,
      "text": "Question 1",
      "options": [
        {
          "id": 1,
          "questionId": 1,
          "text": "Option 1",
          "order": null
        },
        {
          "id": 27,
          "questionId": 1,
          "text": "Option 2",
          "order": null
        },
        {
          "id": 30,
          "questionId": 1,
          "text": "Option 3",
          "order": null
        }
      ],
      "extraSettings": {}
    },
    {
      "id": 2,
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

### Get Submissions as csv (Download)

Returns all submissions to the form in form of a csv-file.

- Endpoint: `/api/v3/forms/{formId}/submissions?fileFormat={fileFormat}`
- Method: `GET`
- Url-Parameters:
  | Parameter | Type | Description |
  |--------------|---------|-------------|
  | _formId_ | Integer | Id of the form to get the submissions for |
  | _fileFormat_ | String | `csv|ods|xlsx` |
- Response: A Data Download Response containing the headers `Content-Disposition: attachment; filename="Form 1 (responses).csv"` and `Content-Type: text/csv;charset=UTF-8`. The actual data contains all submissions to the referred form, without answers to deleted questions, formatted as comma separated and escaped csv. For file format `ods` or `xlsx` the Download Response contains an Open Document Spreadsheet or an Office Open XML Spreadsheet file.

```
"User display name","Timestamp","Question 1","Question 2"
"jonas","Friday, January 22, 2021 at 12:47:29 AM GMT+0:00","Option 2","Answer"
"jonas","Friday, January 22, 2021 at 12:45:57 AM GMT+0:00","Option 3","NextAnswer"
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
  | _path_ | String | Path within User-Dir, to store the file to |
  | _fileFormat_ | String | csv|ods|xlsx |
- Response: Stores the file to the given path and returns the fileName.

```
"data": "Form 2 (responses).csv"
```

### Delete Submissions

Delete all Submissions to a form

- Endpoint: `/api/v3/forms/{formId}/submissions`
- Method: `DELETE`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form to delete the submissions for |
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
- Response: The submission (the controller appends `userDisplayName`).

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
    - For Question-Types with pre-defined answers (`multiple`, `multiple_unique`, `dropdown`), the array contains the corresponding option-IDs, each as a number or as a string of exactly its digits, e.g. `12` or `"12"`, but not `"012"` or `" 12"`.
    - For linear scale questions (`linearscale`), the array contains one value between `optionsLowest` and `optionsHighest`, as a number or as a string of exactly its digits, e.g. `4` or `"4"`, but not `"04"` or `4.0`.
    - For File-Uploads, the array contains objects with `uploadedFileId` and `uploadToken` (both from the [Upload a file] endpoint for the same `questionId`).

```
  {
    "1":[27,32],              // dropdown or multiple
    "2":["ShortTextAnswer"],  // All Text-Based Question-Types
    "3":[                     // File-Upload
      {"uploadedFileId": 42, "uploadToken": "a1b2c3d4e5f6..."},
      {"uploadedFileId": 43, "uploadToken": "f6e5d4c3b2a1..."}
  ],
}
```

- Response: **Status-Code Created** with the id of the new submission. If the form has an active
  [result webhook](DataStructure.md#result-webhook), `resultToken` can be used once to [get its result](#get-the-result-of-a-submission),
  otherwise it is `null`.

```
"data": {
  "submissionId": 42,
  "resultToken": "x8Gq2…"
}
```

### Get the result of a submission

Call the [result webhook](ResultWebhook.md) of the form for a new submission and return the Markdown it answered with.
This is what the submit page does right after submitting, while it shows "Waiting for a response …".

- Endpoint: `/api/v3/forms/{formId}/submissions/{submissionId}/result`
- Method: `POST`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form |
  | _submissionId_ | Integer | `submissionId` returned by [Insert a Submission](#insert-a-submission) |
- Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _resultToken_ | String | `resultToken` returned by [Insert a Submission](#insert-a-submission) |
- Restrictions: The webhook is called once per submission. The token is valid for 2 minutes after submitting; if it is not
  used in time, Forms calls the webhook in a background job instead and discards the answer, so the webhook receives every
  submission exactly once. While the token is valid, the same request can be repeated (e.g. after a dropped connection) and
  returns the same result without calling the webhook again, if the server has a memory cache (APCu or Redis).
- Response:
    - **Status-Code OK**: `resultStatus` is `processed` (the webhook answered with 2xx), `started` (it answered with 202 and goes
      on processing on its own) or `failed`. `resultMessage` is the Markdown the webhook returned, or `null` if it sent none.
    - **Status-Code Accepted**: `resultStatus` is `pending`; an earlier request with this token is still waiting for the webhook,
      repeat the request shortly.
    - **Status-Code Forbidden**: the form or submission does not exist, the token is invalid or expired, or it was used and its
      result is not available anymore (no memory cache). Failed attempts are brute-force throttled.

```
"data": {
  "resultStatus": "processed",
  "resultMessage": "Saved. **$1,800** left for Q4."
}
```

### Test the result webhook

Send a request with dummy answers to the [result webhook](DataStructure.md#result-webhook) of a form. Requires edit permission
on the form and the administrator allowing the result webhook for the current user.

- Endpoint: `/api/v3/forms/{formId}/result-webhook/test`
- Method: `POST`
- Url-Parameters:
  | Parameter | Type | Description |
  |-----------|---------|-------------|
  | _formId_ | Integer | ID of the form |
- Response: **Status-Code OK** with `resultStatus` (`processed` or `started`) and the returned Markdown, if any. If the webhook
  failed, **Status-Code Bad Request** with the reason as message.

```
"data": {
  "resultMessage": "**Mock result** for submission `0` - 3 answers received."
}
```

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
