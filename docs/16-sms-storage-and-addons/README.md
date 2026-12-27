# SMS, storage and add-ons (Phase 13)

Phase 13 makes three things that earlier phases only prepared work for real:

- **SMS**: a provider-neutral SMS layer (adapter contract, encrypted provider configuration, sending through the queue,
  charging the Phase 6 wallet, segmentation, retries, delivery reports by signed webhook or polling, reconciliation),
  SMS in the school's automatic notifications, and bulk SMS with a server-side preview and confirmation.
- **Storage**: every school upload is recorded (category, size, uploader) and checked against the school's quota (plan
  storage plus paid storage add-ons); usage pages for schools and the platform.
- **Add-ons**: the Phase 6/7 add-on purchase flow gets one open request per add-on, an optional per-request maximum,
  withdrawal of unpaid requests, and add-on pages for schools and the platform.

Everything is built on what existed: the Phase 6 SMS wallet and ledger (`SmsWalletService`, `sms_wallets`,
`sms_wallet_transactions`), the termly allowance (`SmsAllowanceService`), the add-on catalogue and purchases
(`addons`, `prices`, `subscription_addons`, `AddonPurchaseService`), Phase 7 invoices, payments and the
`PaymentOutcomeHandler`, `EntitlementService`, tenancy (`SchoolContext`, `BelongsToSchool`, `TenantAware` jobs),
`SchoolStorage`, the Phase 12 `SchoolNotifier`, `AudienceResolver`, notification settings and preferences, Spatie
permissions with teams and `AuditLogger`. No second wallet, payment engine, catalogue or storage system was created.

> **Verification status.**
>
> - **No SMS provider has been selected.** The only adapter is the test adapter (`fake`), which sends nothing. **No
>   real SMS was sent, no real delivery report was received, and no provider credentials exist.** Everything about
>   sending, charging and delivery was tested with the fake adapter.
> - Top-ups and add-on payments were tested with the Phase 7 payment flow and the **payment provider APIs mocked**
>   (`Http::fake`) or with the test outcome receiver. **No sandbox or live payment was made.**
> - Concurrency (two sends taking the last credit, two uploads filling the quota) is protected by row locks and checked
>   in tests one after another inside one PHP process; **no test ran two processes at the same time.**
> - The React pages pass ESLint and Prettier and the production build succeeds; **no page was clicked through in a real
>   browser.**

| Document | Contents |
|---|---|
| [sms-providers.md](sms-providers.md) | Adapter contract, provider configuration and credentials, adding a real provider |
| [wallet-and-allowance.md](wallet-and-allowance.md) | Ledger, included and purchased credits, term allowance, expiry policy, top-ups, adjustments, reconciliation |
| [sending-and-delivery.md](sending-and-delivery.md) | Segmentation and charging, sending, retries, statuses, notifications, bulk SMS, delivery reports and webhooks |
| [storage.md](storage.md) | Storage tracking, quotas, storage add-ons, existing files, privacy |
| [addons.md](addons.md) | Catalogue, purchase and fulfilment, capacity, storage, training and onboarding, refunds, entitlements |
| [security-and-permissions.md](security-and-permissions.md) | Permissions and role defaults, tenant isolation, audit events, the eighteen security requirements |
| [operations.md](operations.md) | Configuration, queue worker and scheduler, commands, going live with a provider |
| [database.md](database.md) | The two additive migrations |
| [testing.md](testing.md) | Test files, results, mocked versus real, what was not verified, limitations |

## Decision register (confirmed by the product owner, Phase 13.1)

The Phase 13 decisions were reviewed and confirmed. Two were changed in Phase 13.1; four were kept as built.

| # | Decision | Status | Where |
|---|---|---|---|
| 1 | **Unused included SMS credits expire at the end of each academic term.** Default policy `allowance_expiry = term_end` (Phase 13 defaulted to `carry_over`). A term has ended once the school closes it or moves to the next term, or after its end date, whichever comes first. The daily job (`subscriptions:allocate-sms`, 01:30) expires what is left once, in the wallet ledger, before the next term's allowance is given; no allowance is given for a term that has already ended. Purchased credits never expire. Monthly renewals never reset or add to a term's allowance. `carry_over` remains a platform setting. | Changed in 13.1 | [wallet-and-allowance.md](wallet-and-allowance.md) |
| 2 | **No unlimited storage.** Every plan has a configurable storage allowance; a plan with none configured (and no negotiated storage), or a school without a subscription, is *not configured*: new uploads are refused with an explanation, existing files stay available. Storage add-ons add to a configured allowance only and cannot be bought until it is set. No quantities were invented; seeded plans stay unconfigured. (Phase 13 treated a missing plan storage as no limit.) | Changed in 13.1 | [storage.md](storage.md) |
| 3 | **SMS is charged at provider hand-off.** Refused or unreachable: credits returned. Accepted but later undelivered: stays charged unless the platform switches on "return credits of undelivered texts". | Kept | [sending-and-delivery.md](sending-and-delivery.md) |
| 4 | **Publishing an announcement does not send SMS.** The separate **Send by SMS** action prefills a bulk SMS with recipients and cost shown before confirmation. | Kept | [sending-and-delivery.md](sending-and-delivery.md) |
| 5 | **Inactive subscriptions keep their purchased SMS credits** but cannot send SMS or buy add-ons until reactivated. | Kept | [wallet-and-allowance.md](wallet-and-allowance.md), [addons.md](addons.md) |
| 6 | **All prices stay configurable and unset** until the costing exercise. No prices are seeded, invented or activated; SMS packs, storage, training and onboarding add-ons are created and priced by the platform. | Kept | [addons.md](addons.md) |

## What changed in earlier phases' behaviour

- Phase 12 `SchoolNotifier` now sends SMS (it only counted them as `sms_unavailable`). It still counts
  `sms_unavailable` when the school cannot send (no provider, no active subscription).
- Phase 12 `DeliverAnnouncement` uses in-app and email only (see decision 3).
- Phase 6 `SmsWalletService` tracks included and purchased credits apart (`included_balance`, `included_credits`) and
  has refunds, expiries and audited platform adjustments; Phase 6 `SmsAllowanceService` follows the SMS policy for
  trials and expiry.
- Phase 9–11 upload services store files through `SchoolStorageUsage` (same paths and disks as before).
- Phase 5 platform dashboard and school page show recorded SMS and storage figures instead of "pending" placeholders.
- Phase 13.1: Phase 6 `SchoolEntitlements::storageQuotaMb()` is null (not configured) when the plan has no storage,
  also with storage add-ons (before: the add-on alone); Phase 6 `AddonPurchaseService::request` refuses storage add-ons
  while the plan's storage is not configured; uploads in the Phase 9–11 services are refused while storage is not
  configured. The Phase 6 rule that a plan in use cannot have its allowances lowered or removed also keeps a configured
  storage allowance from being removed again.
