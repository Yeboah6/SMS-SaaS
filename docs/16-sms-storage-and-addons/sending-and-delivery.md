# Sending, charging and delivery

## When a school can send

`SmsDispatcher::unavailableReason()` must return nothing:

1. a provider is configured, switched on, set as default and its driver is allowed in this environment;
2. the school's subscription grants access (trial, active or grace).

Bulk SMS also needs the school's own switch, **Settings → Notifications → SMS** (`sms_enabled`). Automatic
notifications follow the school's channel settings as before (Phase 12), which already require that switch for SMS.

## Numbers, segments and cost

- **Numbers** come from the school's own records (guardian, staff or student record, or the account), never from the
  browser. `PhoneNumber::normalize` produces E.164: `0241234567` → `+233241234567` with the default country code;
  numbers that are too short or long are refused ("No usable mobile number").
- **Encoding and segments** (`SmsSegmenter`, mirrored in `resources/js/utils/sms.js` for the live counter): GSM-7 when
  every character is in the GSM alphabet (extension characters such as `€ [ ] { } ^ ~ \ |` count twice), UCS-2
  otherwise. A single message holds 160 GSM-7 or 70 UCS-2 characters; a longer one is split into parts of 153 or 67.
  An adapter can override the limits.
- **Credits** = segments × `credits_per_segment` (platform policy, default 1).
- **Limits** (platform policy): automatic texts are shortened to `automatic_max_segments` (default 2); bulk texts may
  have at most `bulk_max_segments` (default 6) and `bulk_max_recipients` (default 2000).

## Charging rules

| Outcome | Status | Credits |
|---|---|---|
| Not enough credits when the job runs | `skipped` ("Not enough SMS credits.") | nothing charged |
| Provider accepted it | `submitted`, delivery `pending` | charged once (included credits first) |
| Provider refused it | `failed` with the provider's reason | charged, then returned once (`refund`) |
| Provider unreachable / timeout / 5xx | back to `queued`, retried with the provider's back-off | charge kept for the retry; returned once if every attempt fails |
| Worker stopped while sending (> 30 min in `sending`) | `failed` by `sms:process` | returned |
| Accepted, later reported `undelivered` or `expired` | stays `submitted`, delivery status set | **kept**, unless the policy `refund_undelivered` is on (then returned once) |
| Provider no longer usable when the job runs | `skipped` | nothing charged |

The charge and the move to `sending` happen in one transaction with the message and the wallet locked, and only a
`queued` message can be claimed, so a duplicated job or two workers can neither send twice nor take the same credit
twice. "Submitted" means **accepted by the provider**; only a delivery report can make a text "delivered".

Texts are de-duplicated per school by `(dedupe_key, phone)` (unique index): the same notification is never texted
twice to the same number.

## Automatic notifications

`SchoolNotifier` (Phase 12) sends the SMS channel through `SmsDispatcher`: one short text (subject and body, shortened
to the automatic limit) to the member's number, linked to its `notification_deliveries` row. That row is `queued`
until the provider accepts the text (`sent` = accepted, not delivered) or `failed` / `skipped` with the reason. When
the school cannot send, SMS is counted as `sms_unavailable` and nothing is written per person, as before.

Announcements are delivered in-app and by email only. To text an announcement, its page has **Send by SMS**, which
opens bulk SMS prefilled with its title, text and audience.

## Bulk SMS

**Communication → Bulk SMS** (`sms.send`). The member chooses a category (announcements, academic, attendance, fees),
writes a title and the text, and chooses audiences (everyone, staff, teachers, parents, students) and optionally
classes or streams of the school.

1. **Preview** (server): recipients from the school's records (`AudienceResolver::contacts`), one text per number,
   members who switched SMS off for the category left out, numbers missing counted; segments, credits, the wallet
   balance, the problems (switch off, nobody to text, too many recipients, too long, not enough credits), a sample of
   eight recipients with **masked numbers**, and a token (HMAC over the school, the input, the sorted numbers and the
   cost). Nothing is written or charged.
2. **Confirm**: the input is validated and the recipients worked out again; the token must match exactly, so a change
   of recipients, text or cost since the preview is refused ("Preview it again"). Classes and streams must belong to
   the school. Any recipient list, number, cost or school sent by the browser is ignored. One bulk send per school at
   a time (the school row is locked while checking).
3. The batch (`sms_batches`) is queued. `ProcessSmsBatch` resolves the recipients again in the school, writes one
   queued text per number (dedupe key `batch:{id}`, so running it again queues nobody twice) and each text gets its own
   `SendSmsMessage` job, charged when it is sent. The adapter contract's `sendBulk()` is not used yet. The batch page
   shows progress (it reloads while sending) and every failed or skipped text with its reason. Audited
   `sms.bulk_queued` as well.

Audited as `sms.bulk_confirmed` (title, category, audiences, number of classes, recipients, segments, credits); no
numbers or text in the audit.

## SMS log and wallet pages

- **SMS** (`sms.view`): balance (included and purchased), the policy, the last 30 days, the ledger, allowances, top-up
  packs and top-up requests.
- **SMS → Log** (`sms.view`): every text with masked number, category, status, delivery status, segments, credits,
  reason; filters by status, delivery, category and recipient name. **Message texts are shown only to `sms.send`
  holders.** Texts are stored encrypted (`sms_messages.body`).

## Delivery reports

**Webhook**: `POST /webhooks/sms/{provider public id}` (outside the web middleware: no session, CSRF or tenant;
throttled at 600 per minute per IP).

1. Unknown provider → 404. Reports switched off for the provider, or the adapter's signature check fails → 401, the
   attempt is recorded as `rejected` with the IP and a warning is logged (`sms.webhook_rejected`, provider and IP
   only). A signed body that cannot be read → 400, recorded as `rejected`.
2. Each report is recorded once in `sms_delivery_events` (dedupe key: the provider's event id, or a hash of the
   report): a repeated webhook changes nothing.
3. A report is matched by **the reporting provider and its message id**; a report from another provider, or for an
   unknown id, is recorded as `unmatched` and changes nothing.
4. The message's delivery status changes only while it is not final; `delivered`, `undelivered` and `expired` are
   final and later reports are kept as `ignored`.

**Polling** (`sms:process`, every 10 minutes): accepted texts still `pending` after 15 minutes are checked with the
provider (where the adapter can tell) at most every 30 minutes; after `delivery_report_window_hours` (default 72)
without a report they are recorded as `unknown` ("not reported"), never as delivered. The same command re-queues texts
left `queued` for 15 minutes (a lost job) and fails texts left `sending` for 30 minutes, returning their credits. It
is idempotent and logs `sms.process_failed` (message id and error class) when one message cannot be handled.

The fake adapter's report format (used by the tests): header `X-Fake-Signature` = hex HMAC-SHA256 of the raw body
with the provider's webhook secret; body `{"events": [{"id", "message_id", "status", "occurred_at", "error"}]}`.
**No real provider's webhook format or signature has been implemented or tested.**
