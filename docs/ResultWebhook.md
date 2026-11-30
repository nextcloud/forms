<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Result webhook

A result webhook lets a form send each new response to an external service, for example an n8n, Node-RED or
Zapier-like workflow or your own script. The respondent sees whether the service processed the response, and the Markdown
it answers with, if any:

> Thanks, your receipt was filed.
>
> Saved. **$1,800** left for Q4.

The respondent sees right away that the response was saved. Below it, "Waiting for a response …" is shown until the
webhook answers.

This page explains how to set it up and, above all, what the receiving service has to take care of. The exact request
and response format is in [DataStructure.md](DataStructure.md#result-webhook), the endpoints are in
[API_v3.md](API_v3.md#get-the-result-of-a-submission).

## For administrators

The feature is **off by default**. In _Administration settings → Forms → Result webhook_:

- **Allow result webhooks**: turns the feature on. While off, no webhook is called, even if forms still have one.
- **Allowed hosts**: host names the webhook URLs must use, e.g. `n8n.example.com`. **Set this.** Without it, form
  editors can send answers to any server on the internet (over https).
- **https only, except where you allow http**: webhooks must use `https://`. To allow plain `http://` for a service in
  your own network without a certificate, enter it as `http://host`, e.g. `http://n8n`. Over http the answers could be
  read, and the reply shown to respondents changed, by anyone on the network path. If you remove the `http://` entry
  later, existing http webhooks on that host stop working until their editors switch to https.
- **Groups allowed to configure result webhooks**: who may set up webhooks on forms they can edit. Empty means everyone
  who can edit a form.
- **Timeout**: how long a respondent waits at most (1 to 15 seconds, default 5). Each waiting submission keeps a PHP
  worker busy, so keep it short.

Webhooks are called through Nextcloud's HTTP client. The proxy settings apply, and local and private addresses
(`localhost`, `10.0.0.0/8`, …) are refused unless `allow_local_remote_servers` is enabled in `config.php`. Redirects are
not followed.

Setting, changing or removing the webhook of a form is recorded in the admin audit log
(`forms.result_webhook.updated`) with the host. The full URL is never logged, as it can contain tokens.

## For form editors

In the form's _Settings_ sidebar, turn on **Result webhook**:

- **Webhook URL**: where the answers are sent. It must use `https://`, unless the administrator allowed `http://` for
  that host.
- **Secret**: strongly recommended. Forms signs every request with it, so the receiver can tell that a request really
  comes from your form. Use a long random value (at least 32 characters, e.g. from a password manager). It cannot be
  shown again after saving. When the URL moves to another host, the secret is removed and has to be set again.
- **Send test request**: sends dummy answers (`"test": true`) and shows what the webhook returns, or why it failed.

Keep in mind:

- **Every answer leaves your Nextcloud.** Tell respondents in the form description that their answers are processed by
  an external service, and check that this is covered by your privacy policy.
- **The returned text is shown on your Nextcloud.** Only use services you trust: respondents see their answer as part
  of your Nextcloud, including any links.
- Copies of a form do not keep the webhook.

## For whoever builds the receiving service

Forms sends a `POST` with a JSON body, see [DataStructure.md](DataStructure.md#result-webhook), and expects a `2xx` answer,
optionally with `{ "markdown": "…" }`, see [What to answer](#what-to-answer).

Each answer has `values` with what was answered (always texts, for every question type) and, for questions with
choices, `options` with what could have been answered. Unanswered questions are sent with empty `values`, so the
structure is the same for every submission. A value not contained in `options` is an "other" answer.

### Compared to Nextcloud's event webhooks

Admins can also register webhooks for `OCA\Forms\Events\FormSubmittedEvent` with Nextcloud's `webhook_listeners` app.
Those are sent later by a background job and contain the form settings and the submission id, but **no answers**; a flow
then has to fetch the answers through the [API](API_v3.md) with its own credentials, and cannot show anything to the
respondent. The result webhook is meant for flows that need the answers right away and answer the respondent.

### Everything in the request is untrusted input

The answers, file names and question texts are typed by respondents and editors. Forms stores them as they were entered
and escapes them only where **Forms** displays them. Your service has to escape them wherever **it** uses them:

| Where you use an answer                        | Risk                                                                                      | What to do                                                           |
| ---------------------------------------------- | ----------------------------------------------------------------------------------------- | -------------------------------------------------------------------- |
| In the Markdown you return                     | A respondent's answer like `[Log in again](https://phishing.example)` becomes a real link | Escape Markdown, see below                                           |
| In HTML (emails, web pages, dashboards)        | Cross-site scripting                                                                      | HTML-escape, or use a template engine that escapes by default        |
| In a spreadsheet or CSV                        | Formula injection (`=HYPERLINK(…)`, `=cmd\|…`)                                            | Prefix values starting with `=`, `+`, `-`, `@`, tab or CR with `'`   |
| In SQL, shell commands, file paths, other APIs | Injection, path traversal                                                                 | Parameterized queries, no string concatenation, allowlists           |
| Numbers, dates, e-mail addresses               | Unexpected formats                                                                        | Validate and parse strictly, e.g. `parseFloat` and `Number.isFinite` |

Forms shows your Markdown with raw HTML escaped and unsafe links (`javascript:`, `data:`) removed, so your answer
cannot run scripts in Nextcloud. It can still contain misleading text and links, so never echo answers unescaped.
Escaping Markdown in JavaScript:

```js
const escapeMarkdown = (text) =>
	String(text).replace(/[\\`*_{}[\]()<>#+\-.!|~]/g, '\\$&')

const markdown = `Thanks, **${escapeMarkdown(answer)}** was saved.`
```

The answers you send back are only shown to the respondent who submitted them. If you show one respondent's data to
another (e.g. "last entry by …"), escaping is essential.

### Verify the signature

If a secret is set, `X-Nextcloud-Forms-Signature` is `sha256=` followed by the hex HMAC-SHA256 of the **raw request body**,
keyed with the secret. Compute it over the bytes you received, not over re-encoded JSON, and compare in constant time:

```php
$rawBody = file_get_contents('php://input');
$expected = 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
if (!hash_equals($expected, $_SERVER['HTTP_X_NEXTCLOUD_FORMS_SIGNATURE'] ?? '')) {
	http_response_code(401);
	exit;
}
```

```js
const expected =
	'sha256=' + crypto.createHmac('sha256', secret).update(rawBody).digest('hex')
const valid =
	signature.length === expected.length
	&& crypto.timingSafeEqual(Buffer.from(signature), Buffer.from(expected))
```

```python
expected = 'sha256=' + hmac.new(secret.encode(), raw_body, hashlib.sha256).hexdigest()
valid = hmac.compare_digest(expected, signature)
```

Reject requests without a valid signature. Keep the secret out of the URL, logs and workflow exports.

### Reject replays and duplicates

A signature proves where a request came from, not that it is new. Someone who captured a request could send it again:

- Reject requests whose `sentAt` (Unix time, part of the signed body) is too old. Allow some minutes: a submission whose
  result the respondent did not fetch is sent by a background job after 2 minutes plus your cron interval.
- Before side effects (booking an amount, sending a mail), check that you have not processed this
  `form.id` + `submission.id` before.
- Requests with `"test": true` (and `submission.id` 0) come from the "Send test request" button. Answer them, but don't
  store anything.

### Delivery

- Forms calls the webhook **at most once per submission**: when the respondent's page asks for the result, or after
  2 minutes in a background job if it never did (e.g. the page was closed). Failed calls are not retried.
- If your service fails or answers too late, the response is still saved in Forms, and the respondent sees that its processing could not be confirmed. If every response must be processed, also reconcile periodically with the responses in
  Forms ([API](API_v3.md#get-form-submissions)).
- Answer within the admin's timeout (default 5 s). Do slow work asynchronously and answer right away.
- `language` is the respondent's language, so you can answer in it.

### What to answer

The answer tells Forms whether your flow took the submission, and can optionally contain a message for the respondent:

| You answer                                                                      | The respondent sees                                                   |
| ------------------------------------------------------------------------------- | --------------------------------------------------------------------- |
| `200` with `{ "markdown": "Saved. **$1,800** left for Q4." }`                   | the Markdown                                                          |
| `200` or `204` without `markdown` (empty body, `{}` or other fields)            | "Your response was processed."                                        |
| `202 Accepted`, optionally with `markdown`                                      | "Your response is being processed.", or your Markdown                 |
| an error status, a body that isn't a JSON object, or nothing within the timeout | "Your response was saved, but its processing could not be confirmed." |

Answer with `202` if your flow keeps working after answering (e.g. n8n's "Respond immediately"), so respondents aren't told
it is done when it has only started. Keep the Markdown at most 8 KiB and the body at most 64 KiB. Raw HTML in the Markdown is
shown as text. Images from other servers are blocked by Nextcloud's content security policy. Emojis work.
