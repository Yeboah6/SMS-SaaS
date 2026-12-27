# Security and permissions

## Permissions

| Permission | Allows | Default roles |
|---|---|---|
| `sms.view` | SMS page (wallet, allowance, usage, ledger) and the SMS log **without message texts** | Proprietor, Headteacher, School Administrator |
| `sms.send` | Bulk SMS (preview, confirm, batches) and message texts in the log | Proprietor, Headteacher, School Administrator |
| `storage.view` | Storage page | Proprietor, Headteacher, School Administrator |
| `subscription.manage` (existing) | Buying and withdrawing add-ons, including SMS packs and storage | unchanged (Proprietor, Headteacher) |
| `subscription.view` (existing) | Add-ons page | unchanged |
| `platform.sms.view` | Platform SMS overview, providers (masked), policy, reconciliation, school wallets | Super Admin, SaaS Administrator, Billing Administrator |
| `platform.sms.manage` | Providers and credentials, the SMS policy, wallet adjustments | Super Admin, SaaS Administrator |
| `platform.subscriptions.view` (existing) | Platform storage page, add-on purchases | unchanged |

Buying SMS credits is not part of `sms.send`. School roles are synced with `php artisan access:sync`. No existing
permission was widened.

## Tenant isolation

- `sms_batches`, `sms_messages`, `stored_files` and the wallet tables are school-owned (`BelongsToSchool`): queries are
  filtered by the school of the request and fail closed without one. Routes bind by ULID inside that scope, so another
  school's batch, purchase or document is a 404.
- `sms_providers` and `sms_delivery_events` are platform-owned and reachable only on the platform host with platform
  permissions.
- Jobs (`SendSmsMessage`, `ProcessSmsBatch`) are `TenantAware`: they carry the school id and restore it on the worker,
  so a worker that starts without a school, or in another school, works in the right one.
- Webhooks name no school: a report is matched by the reporting provider and its own message id across schools, and
  then applied inside the message's school.
- Bulk confirmation tokens include the school id, so a preview of one school cannot confirm a send in another, even
  for an account that is a member of both.
- `SmsWalletService::inconsistent()`, `SchoolStorageUsage` and the wallet breakdown refuse to read another school from
  a school context.

## Audit events

| Event | Recorded data (never secrets, numbers or message texts) |
|---|---|
| `platform.sms.provider_created`, `_updated`, `_activated`, `_deactivated`, `_default` | provider name, driver, names of changed fields |
| `platform.sms.settings_updated` | changed policy values |
| `platform.sms.wallet_adjusted` | credits, bucket, reason, balance after |
| `platform.subscription.sms_allowance_allocated`, `_expired` | credits, term |
| `sms.bulk_confirmed`, `sms.bulk_queued` | title, category, audiences, counts, segments, credits |
| `subscription.addon_requested`, `subscription.addon_withdrawn` | add-on code, quantity, amount |
| `platform.subscription.addon_removed`, `_fulfilment` | reason, type, units / status |
| log `sms.webhook_rejected`, `sms.provider_exception`, `sms.process_failed` | provider, IP, message reference, error class |

## The eighteen security requirements (spec §15)

| # | Requirement | How | Tests |
|---|---|---|---|
| 1 | No school sees another school's SMS wallet | school scope; platform pages need `platform.sms.view` | `BulkSmsTest` (own wallet), `SmsSecurityTest` (two schools) |
| 2 | … another school's message history | school scope on `sms_messages`/`sms_batches` | `BulkSmsTest`, `SmsSecurityTest` |
| 3 | … another school's storage usage | school scope; service guard | `StorageQuotaTest` |
| 4 | No purchases for another school | school from the address, not the request | `AddonRequestsTest`, `WalletAndAllowanceTest` |
| 5 | A school cannot alter its wallet | no school write route; `adjust` needs `platform.sms.manage` | `WalletAndAllowanceTest` |
| 6 | A school cannot grant itself allowances | allocation by the scheduler only; no route; unused included credits expire at term end (Phase 13.1 default) | `WalletAndAllowanceTest`, `SmsAllowanceTest` |
| 7 | No bypassing storage quotas | every upload service goes through `SchoolStorageUsage::store`; storage that is not configured refuses uploads, never unlimited (Phase 13.1) | `StorageQuotaTest` |
| 8 | No access to provider credentials | encrypted, write-only, masked; platform-only pages | `SmsProvidersTest`, `SmsSecurityTest` |
| 9 | No access to another school's provider references | reports matched per provider; references never shown to other schools | `DeliveryReportsTest` |
| 10 | Duplicate webhooks credit nothing twice | event dedupe key; refunds referenced once | `DeliveryReportsTest` |
| 11 | Duplicate payment events fulfil once | Phase 7 `PaymentOutcomeHandler` once per billing action; ledger references | `WalletAndAllowanceTest`, `AddonRequestsTest` |
| 12 | Unauthorised users cannot send bulk SMS | `sms.send` on routes and in the service | `BulkSmsTest` |
| 13 | Webhook signatures validated | adapter `verifyWebhook`; 401 and a rejected event | `DeliveryReportsTest` |
| 14 | No negative balances from concurrent sends | wallet and message rows locked; CHECK constraint | `SendingAndChargingTest`, `WalletAndAllowanceTest` |
| 15 | Concurrent uploads cannot exceed the quota | check repeated under the school row lock | `StorageQuotaTest` |
| 16 | Inactive subscriptions get no new entitlements | no sending, no add-on purchases, quota falls back to the plan | `SendingAndChargingTest`, `AddonRequestsTest`, `StorageQuotaTest` |
| 17 | Tenant context kept in jobs | `TenantAware` + `RestoreSchoolContext` | `SendingAndChargingTest` |
| 18 | Multi-school accounts stay isolated | per-address context; token bound to the school | `SmsSecurityTest` |

Concurrency (14, 15) relies on database row locks; the tests check the locked re-check sequentially in one process.
