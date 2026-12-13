<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-only
-->

# Changelog

## v5.5.0 - 2026-12-13

- **Date polls**

    Ask respondents which proposed dates or times work for them, and review their votes in the results.

- **Schedule when a form opens**

    Set an opening date so respondents can access your form only when it is ready.

- **More flexible linear scale questions**

    Create visual ratings with stars, hearts, or thumbs, or use a promoter score scale. Results now include averages, medians, ranges, and promoter scores where applicable.

- **Know when question changes affect existing answers**

    Editors and respondents are informed when a change to a question makes existing answers unavailable.

- **Improved spreadsheet exports**

    Date, time, timestamp, and number answers are exported as formatted values in XLSX and ODS files.

- **Filter your forms**

    Search your forms and forms shared with you.

- **Clearer navigation**

    Active views and sidebar tabs are easier to identify with updated icons.

## v5.4.0 - 2026-09-15

- **Custom share tokens**

    You can now customize your public share links.

- **Directly access the results views**

    With this release it's now possible to directly access the two results sub-views: simply go to `results/summary` or `results/responses`. Forms will remember your last visited sub-view per form and automatically reload it on your next visit.

- **Better sync for results files**

    We improved the handling of linked files for automatically exported results. We added a real sync so that the file will also keep the currently available responses upon deletion.

## v5.3.0 - 2026-06-08

- **New question types**

    This release brings two new question types: Ranking and Grid questions will offer new possibilities for your forms.

- **Confirmation emails for respondents**

    Form owners can enable an automatic confirmation email that is sent to the respondent after a successful submission.
    Requires an email-validated short text question in the form.

    Supported placeholders in subject/body:
    - `{formTitle}`, `{formDescription}`
    - `{<fieldName>}` (question `name` or text, sanitized)

- **Comments**

    You can now comment on the form you participated (only for logged in users).

- **Limit the number of submissions**

    Set a maximum number of submissions and your form will automatically close once the limit is reached.

- **Insert questions where you need them**

    You can now add questions anywhere you want. This is especially useful for forms with many questions. We also changed the behaviour when a question is copied: they will also be inserted below the existing one.

## v5.2.0 - 2025-09-25

- **Time: restrictions and ranges**

    The time question type got three new settings: You can ask for a time range and set a minimum/maximum time that can be chosen.

- **New question types: color and linear scale**

    You can now choose from two new question types: colors and linear/Likert scales.

- **Edit your own submissions**

    You can now edit your own submisions, if the form owner allows it.

- **Pagination of results**

    It's now easier to go through a large number of submissions in the the results view. And you can search for contents and authors.

- **Share edit permission**

    You can share the edit permission with others, making it possible to collaborate on a form.

## v5.1.0 - 2025-04-03

- **Date: restrictions and ranges**

    The date question type got three new settings: You can ask for a date range and set a minimum/maximum date that can be chosen.

## v5.0.0 - 2025-02-25

- **Re-order options**

    Options of multiple choice questions (radio/checkbox/dropdown) can now be re-ordered using a menu or drag'n'drop.

- **Unified Search integration**

    You can now use the Unified Search to search forms based on the title and the description.

- **Clone archived forms**

    You can now clone an archived form.

- **Clear a form**

    You can now clear a form and also get asked if you want to start new when the form has changed since your last visit and you didn't submit the form yet.

## v4.3.0 - 2024-10-04

- **New question type: Files**

    You can now ask for file uploads in your forms!

- **Share your forms via QR code**

    Get a QR code representation of your public share link!

- **Set limits for your checkbox questions**

    Ask for a minimum/maximum number of answers!

- **Add many options at once**

    It's now way easier to add a lot of options to your checkbox/dropdown/radio questions!

- **Deprecation of legacy links**

    Legacy share links will be removed in v5.0 of Forms. Forms with such links will show a warning in edit and submit view.
