# Database (Phase 13)

Two additive migrations. No existing table, column or row was removed or renamed; existing data is unchanged except
the back-fill described below.

## `2027_01_02_000001_create_sms_messaging_tables`

| Table / column | Owner | Notes |
|---|---|---|
| `sms_providers` | platform | ULID `public_id`; unique `name`; `credentials` and `webhook_secret` **encrypted** (text); sender ID, endpoint, timeout, attempts, back-off, delivery reports, active; at most one default (unique generated column `default_flag`) |
| `sms_batches` | school | ULID; category, title, **body encrypted**, audiences/targets (JSON), status, encoding, segments, counts, creator, confirmed/completed; unique `(id, school_id)` for composite keys; index `(school_id, created_at)` |
| `sms_messages` | school | ULID; batch (composite FK `(sms_batch_id, school_id)` so a message can only belong to a batch of its school), notification delivery, provider, user; recipient type/id/name; E.164 phone; category, event; **body encrypted**; encoding, segments, credits; status, delivery status, provider message id, failure reason, attempts, charged and refunded credits; dedupe key; source (morph); timestamps per state |
| — unique | | `(school_id, dedupe_key, phone)` (no duplicate texts), `(sms_provider_id, provider_message_id)` (report matching) |
| — indexes | | `(school_id, created_at)`, `(school_id, status)`, `(sms_batch_id, status)`, `(status, delivery_status, submitted_at)` |
| `sms_delivery_events` | platform | provider, unique `dedupe_key`, provider message id, message, school, reported status, status (processed, unmatched, rejected, ignored), signature valid, error, IP, occurred/processed; indexes `(status, created_at)`, `(sms_message_id, created_at)` |
| `sms_wallets.included_balance` | school | int, default 0; CHECK `0 ≤ included_balance ≤ balance` (MySQL/MariaDB) |
| `sms_wallet_transactions.included_credits` | school | int, default 0 |
| `addons.max_per_purchase` | platform | nullable unsigned int |

Back-fill: existing `allowance` ledger entries get `included_credits = credits`, and each wallet's `included_balance`
is set to the sum of its entries' `included_credits` (nothing had been consumed before Phase 13).

Foreign keys restrict deletion (no cascades): schools, batches, messages and providers with history cannot be deleted
from under their records.

## `2027_01_02_000002_create_stored_files_table`

| Column | Notes |
|---|---|
| `school_id` | FK, restrict |
| `disk`, `path`, `path_hash` | `path_hash` = SHA-256 of the path; unique `(disk, path_hash)` |
| `category`, `size_bytes` | category of `StorageCategory`; bytes |
| `owner_type`, `owner_id` | the record the file belongs to (nullable morph) |
| `uploaded_by`, `deleted_at`, `deleted_by` | users (null on delete); `deleted_at` set when the file itself is removed |
| indexes | `(school_id, deleted_at)`, `(school_id, category, deleted_at)`, `(school_id, created_at)` |

## Rollback

Both `down()` methods drop only what their `up()` created (the CHECK constraint first, then the columns, then the
tables). See [testing.md](testing.md) for the migrate / rollback / migrate run on the test database.
