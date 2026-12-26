# SMS providers

**No live SMS provider has been selected.** The application has one adapter, the test adapter (`fake`), which never
contacts a network. Choosing a provider (for Ghana, for example a local aggregator or an international gateway) is a
commercial decision for the platform owner. Until a real adapter is written and configured, schools see "SMS is not
available yet: no SMS provider has been set up." and no text is written, charged or sent.

## Architecture

```
SchoolNotifier / BulkSmsService
        │  SmsDraft (number, recipient, category, text, dedupe key)
        ▼
SmsDispatcher ── checks: provider configured, subscription grants access, usable number, length
        │  writes sms_messages (status "queued", segments, credits)
        ▼
SendSmsMessage job (TenantAware, restores the school) ──► SmsSender
        │  charge wallet (locked) → "sending" → adapter->send() → "submitted" / retry / "failed" + refund
        ▼
SmsProviderManager ──► adapter (implements App\Contracts\Sms\SmsProvider), built from SmsProviderConfig
        ▲
SmsDeliveryReports ◄── POST /webhooks/sms/{provider}  (adapter verifies the signature, parses reports)
                   ◄── sms:process (asks the adapter for statuses it can report)
```

Only the adapter knows a provider's API. Sending, charging, retries, statuses, delivery reports, bulk sends and the
pages talk to the `App\Contracts\Sms\SmsProvider` interface:

| Method | Purpose |
|---|---|
| `__construct(SmsProviderConfig $config)` | Credentials (decrypted), sender ID, endpoint, timeout, delivery-report switch, webhook secret |
| `label()`, `credentialFields()` | Name and the credential fields the platform form asks for (`key => label`) |
| `segmentLimits()` | Characters per segment for GSM-7 and UCS-2 (single message, each part of a long one) |
| `send(SmsPayload)` → `SmsSubmission` | `accepted(providerId, ?status)`, `rejected(error)` or `failed(error, retryable)`; never throws for a provider answer |
| `supportsBulk()`, `sendBulk(array)` | Several messages in one call where the provider allows it |
| `supportsDeliveryReports()`, `fetchStatus(id)` | Asking for a status; `null` when the provider cannot tell |
| `verifyWebhook(Request)`, `parseWebhook(Request)` | Signature check with the provider's webhook secret; reports as `SmsDeliveryReport` objects |

`SmsPayload` carries the E.164 number, the text, the sender ID and the message's own reference (its `public_id`),
which adapters pass as the provider's client reference so a retry after a timeout can be recognised.

Response normalisation: whatever the provider returns becomes an `SmsSubmission` (accepted / rejected / failed with a
"retryable" flag) or an `SmsDeliveryReport` with one of `pending`, `delivered`, `undelivered`, `expired`, `unknown`.

## Configuration

Providers are records in `sms_providers`, managed in **Platform → SMS → Providers** by holders of
`platform.sms.manage` (SaaS Administrator and Super Admin). A provider has:

| Field | Notes |
|---|---|
| Name, driver | The driver is an adapter key from `config/sms.php` (`drivers`) |
| Credentials | The fields the adapter lists; **stored encrypted** with Laravel's encrypter (`encrypted:array` cast) |
| Webhook secret | At least 16 characters; **stored encrypted**; used only to verify delivery-report signatures |
| Sender ID | 1–11 letters, digits or spaces, or a number (3–15 digits); some networks require registered sender IDs |
| Endpoint | Optional HTTPS base URL for providers with regional endpoints |
| Timeout, attempts, back-off | Request timeout (1–60 s), attempts before a text fails (1–10), seconds between attempts (0–3600) |
| Delivery reports | Whether the provider's reports are accepted |
| Active, default | A provider can be switched on only when every credential field is set; exactly one default is used |

Rules for secrets:

- Credential and webhook-secret fields are **write-only**. Pages show only whether a value is stored and a masked hint
  (`••••0001`); a blank field on update keeps the stored value. The encrypted values are never sent to the browser.
- `SmsProviderConfig` is not serialisable and its `__debugInfo` hides credentials, so they cannot end up in queued
  job payloads, logs or dumps.
- Audit events (`platform.sms.provider_created`, `_updated`, `_activated`, `_deactivated`, `_default`) record which
  fields changed (`credentials.api_key`), never the values.
- The adapter must never log credentials, whole request headers or the message text (contract rule).
- The `fake` driver is listed in `sms.test_drivers` and is **not offered or usable in production**.

`config/sms.php` also holds the default country code for numbers written without one (`SMS_DEFAULT_COUNTRY_CODE`,
default `233`) and the defaults of the platform SMS policy. Nothing about a provider is read from `.env`.

## Adding a real provider

1. Write `app/Services/Sms/Providers/<Name>SmsProvider.php` implementing the contract (HTTP calls with Laravel's
   `Http` client, the configured timeout, the payload reference as client reference; map the provider's statuses to
   `SmsSubmission` / `SmsDeliveryReport`; verify the provider's webhook signature with `hash_equals`).
2. List it in `config/sms.php` → `drivers`.
3. Write adapter tests with `Http::fake()` against the provider's documented responses (accepted, rejected, timeout,
   5xx, rate limit, malformed), and webhook tests with its documented signature scheme.
4. In Platform → SMS → Providers, create the provider with sandbox credentials, send to a test number, check the
   delivery report arrives at `https://<platform host>/webhooks/sms/<provider public id>`, then switch it on and make it
   the default.
5. Only after a real sandbox and a real live test may the documentation say real delivery was verified.

None of these steps has been done: no provider was chosen, so no real adapter or credentials exist.
