<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-only
-->

# Pre-filled links

A link to a form can carry answers in its fragment, the part after the `#`. The form opens with these answers filled in, and people can still change them before submitting, except those of [hidden questions](#hidden-questions) and [read-only answers](#read-only-answers).

## Getting a pre-filled link

1. Open the _sharing sidebar_ of the form and choose _Get pre-filled link_ in the menu of a share link, an embeddable link or the internal link.
2. Fill in the answers the link should contain. Nothing is submitted.
3. Choose _Copy pre-filled link_.

To send personal links, for example with a mail merge, replace the values in the copied link. Values must be URL-encoded.

## Format

```
https://SERVER_DOMAIN/apps/forms/s/SHARE_HASH#QUESTION=VALUE&QUESTION=VALUE
```

It works the same for embeddable links (`/apps/forms/embed/SHARE_HASH`) and for the internal link (`/apps/forms/FORM_HASH`). Parameters after a `?` are ignored.

Questions, options, grid rows and grid columns are addressed by their technical name or their `correlationId`. _Copy pre-filled link_ uses the technical name if there is one that follows the [rules](./DataStructure.md#technical-names). The [API](./API_v3.md) returns the correlation IDs with the form.

- Technical names of questions are unique within a form; a duplicated question gets the name with the first free suffix `_2`, `_3`, …, so links keep addressing the original.
- Technical names of options, rows and columns are unique within their question. A grid row is therefore written with its question, joined by a dot: `QUESTION.ROW`.

For example, a short answer `full_name`, checkboxes `topics` and a grid `rating` with the row `service` and the column `good`:

```
https://example.org/apps/forms/s/Xk3mPq9TzRw7LbNc4HsY2dFj#full_name=Alice+Miller&topics=design&topics=testing&rating.service=good
```

| Question type           | Value                                                            |
| ----------------------- | ---------------------------------------------------------------- |
| Short answer, long text | The text                                                         |
| Radio buttons, dropdown | The option                                                       |
| Checkboxes              | The option, one parameter per checked option                     |
| Answer "Other"          | `other:` followed by the text                                    |
| Ranking                 | The option, one parameter per option in the order of the ranking |
| Linear scale            | The number                                                       |
| Date                    | `2026-12-08`                                                     |
| Time                    | `14:30`                                                          |
| Datetime                | `2026-12-08T14:30`                                               |
| Date range, time range  | Two parameters, first the start and then the end                 |
| Color                   | `#0082c9`, encoded as `%230082c9`                                |
| Grid, radio buttons     | `QUESTION.ROW=COLUMN`                                            |
| Grid, checkboxes        | `QUESTION.ROW=COLUMN`, one parameter per checked cell            |
| Grid, numbers           | `QUESTION.ROW=COLUMN:NUMBER`, one parameter per cell             |

File uploads and date polls cannot be pre-filled.

## Sections and jumps

Building a link works like filling in the form: one section at a time, and jumps follow the answers. Required questions can stay empty.

- _Copy pre-filled link_ is available in every section and copies the answers of all sections on the current path.
- After changing an answer that leads to another path, the answers that are no longer on the path are left out of the link. They are back after changing the answer again.
- While a question whose answers jump past the next question has no answer, the rest of its section is hidden, and the form continues with the section set to follow, else with the next one. To pre-fill questions on another path, answer the question first. An optional [hidden question](#hidden-questions) without an answer leads to the next question instead, as it does for respondents.

A pre-filled link always opens the first section. People go through the form as usual, and may choose another path than the one in the link.

A link written by hand can have answers for several paths, also without an answer to the question that decides about the path. The answers show up on the path a person takes, and only the answers on this path are submitted.

## Hidden questions

With _Hidden_ in the menu of a question, the form does not show it to respondents. The answer of the link is submitted with the others, for example the number of a course or the name of a campaign, and jumps follow it. This way one link can be used with a different value each time:

```
https://example.org/apps/forms/s/Xk3mPq9TzRw7LbNc4HsY2dFj#course_id=4711
https://example.org/apps/forms/s/Xk3mPq9TzRw7LbNc4HsY2dFj#course_id=4712
```

The setting is available for all questions a link can pre-fill. When building a link, hidden questions are shown and can be answered like any other. In the results, their answers look like any other answer.

- The answer always comes from the link, also when a person already started a draft. _Clear form_ keeps it.
- If the question is required and the link has no valid answer for it, the form shows a message instead of the questions. This also happens with a link without answers, such as the one from _Copy to clipboard_, and with an internal link opened before logging in. _Copy pre-filled link_ copies such a link as well, so that the answer can be added to it later, and says which answer is missing. If the question is not required, the response is saved without the answer, and the form continues with the next question.
- An answer that breaks a limit of the question, for example on its length or the number of checked options, counts as missing.
- When a response is edited that lacks the answer to a required hidden question, or has an answer the question no longer accepts, the form shows this question.
- On a form with anonymous responses, a note says that the link adds information the form does not show.
- Put a hidden question into the first section, before any jump. Answers to questions a jump skips are not saved, hidden or not.
- If a person takes a path with a required hidden question that was not on the path of the link, and the link has no answer for it, they get a message when submitting.
- A section with only hidden questions is skipped.

Hidden does not mean secret or protected: whoever has the link can read and change the answer there. With a dropdown or radio buttons instead of a text question, only existing options are accepted. If the value is the same for everyone who uses the link, make it [read-only](#read-only-answers) to protect it from changes. Use share links to people or groups and the account of the respondent for anything you have to rely on.

## Read-only answers

When building a link from a share link or an embeddable link, the owner of the form can set each answer to _Read-only_. Such an answer is not part of the address: it is stored on the server with the link, and the server saves it with every response submitted through this link, whatever was sent. The form shows the question with a lock and its answer, but nobody can change it.

|                       | Hidden                                                   | Read-only                                   |
| --------------------- | -------------------------------------------------------- | ------------------------------------------- |
| Set for               | The question, in all links of the form                   | One link                                    |
| Answer                | In the address, can be different each time               | Stored with the link, the same for everyone |
| Can people change it? | The form does not offer it, but they can change the link | No                                          |

Both can be combined: a hidden question with a read-only answer is not shown, and its answer cannot be changed.

- The question needs a valid answer first, whether it is required or not.
- Read-only answers can be changed or removed later without sending a new link. As this affects everyone who has the link, Forms asks whether to change the link or to create a new one.
- A read-only answer takes precedence over a value in the address and over a draft.
- The address still carries the answers that are not read-only.
- If a read-only answer is not valid anymore, for example because its option was deleted, the link takes no more responses until the answer is changed. The editor warns when a change to a question has this effect, and the sharing sidebar shows which question is concerned. When building the link again, this question is shown even if a jump skips it. If the question was deleted, its answer is ignored.
- Read-only answers only apply to their link. A person who can open the form in another way, for example with another link, can answer freely there, also when editing a response.
- Read-only answers are not secret, also not for a hidden question: the browser of the respondent gets them with the form.

## Internal links need a logged-in person

The internal link only pre-fills the form for people who are already logged in to Nextcloud. For everyone else the login page comes first, and the answers of the link are lost there: after logging in, the form opens without them and without a notice. Opening the link again while logged in fills them in.

Share links and embeddable links do not need a login and are not affected.

## Good to know

- Unknown questions and values that do not fit the question are ignored. Texts and numbers outside the limits of a question, for example on the length or the range, are filled in, so people can correct them.
- Answers a person already started to give in the browser take precedence over the link, except for hidden questions and read-only answers.
- Changing the text of a question or an option does not break a link. Changing a technical name breaks the links that use it.
- Browsers do not send the fragment to the server, so the values do not show up in the logs of Nextcloud, the web server or a proxy. They are still readable for everyone who has the link and stay in the browser history. Do not put confidential data into a link, and do not rely on the values, for example to identify a person.
- Mail programs and browsers may limit the length of a link.
- Opening another link to the same form in the same tab loads the form again with the answers of the new link.
