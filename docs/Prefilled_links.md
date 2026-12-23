<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-only
-->

# Pre-filled links

A link to a form can carry answers in its fragment, the part after the `#`. The form opens with these answers filled in, and people can still change them before submitting.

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
- While a question whose answers jump past the next question has no answer, the rest of its section is hidden, and the form continues with the section set to follow, else with the next one. To pre-fill questions on another path, answer the question first.

A pre-filled link always opens the first section. People go through the form as usual, and may choose another path than the one in the link.

A link written by hand can have answers for several paths, also without an answer to the question that decides about the path. The answers show up on the path a person takes, and only the answers on this path are submitted.

## Internal links need a logged-in person

The internal link only pre-fills the form for people who are already logged in to Nextcloud. For everyone else the login page comes first, and the answers of the link are lost there: after logging in, the form opens without them and without a notice. Opening the link again while logged in fills them in.

Share links and embeddable links do not need a login and are not affected.

## Good to know

- Unknown questions and values that do not fit the question are ignored. Texts and numbers outside the limits of a question, for example on the length or the range, are filled in, so people can correct them.
- Answers a person already started to give in the browser take precedence over the link.
- Changing the text of a question or an option does not break a link. Changing a technical name breaks the links that use it.
- Browsers do not send the fragment to the server, so the values do not show up in the logs of Nextcloud, the web server or a proxy. They are still readable for everyone who has the link and stay in the browser history. Do not put confidential data into a link, and do not rely on the values, for example to identify a person.
- Mail programs and browsers may limit the length of a link.
- After changing the values of a link that is already open, reload the page.
