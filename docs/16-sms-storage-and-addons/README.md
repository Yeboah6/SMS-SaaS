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

## Decisions to review

These were decided while building the phase and are open to change:

1. **Unused included allowance** is carried over by default (`allowance_expiry = carry_over`, the Phase 6 behaviour).
   The alternative policy `term_end` expires what is left of a term's allowance once the term is no longer active. The
   platform chooses in Platform → SMS → Settings.
2. **When credits are charged**: when the text is handed to the provider. Refused by the provider, or unreachable after
   the provider's attempts: failed, credits returned. Accepted but later reported undelivered: **stays charged** unless
   the platform switches on "return credits of undelivered texts" (most providers bill accepted messages).
3. **Publishing an announcement no longer sends SMS.** Phase 12 let announcements choose the SMS channel (it was only
   counted). Texts to many people now go through bulk SMS, which shows the recipients and cost before anyone confirms;
   a published announcement has a "Send by SMS" button that prefills a bulk SMS.
4. **Storage without a plan limit**: a plan with no storage quota means no limit. Buying a storage add-on raises a
   configured limit; it does not create one (the Phase 6 entitlement figure for such a school is the add-on alone).
5. **Credits kept while a subscription is inactive**: a school whose subscription does not grant access cannot send,
   but its wallet balance is kept.
6. **No prices were invented.** The SMS credit packs, storage, training and onboarding add-ons must be created and
   priced by the platform in the add-on catalogue; the dev database has only the Phase 6 `student-capacity-50` add-on.

## What changed in earlier phases' behaviour

- Phase 12 `SchoolNotifier` now sends SMS (it only counted them as `sms_unavailable`). It still counts
  `sms_unavailable` when the school cannot send (no provider, no active subscription).
- Phase 12 `DeliverAnnouncement` uses in-app and email only (see decision 3).
- Phase 6 `SmsWalletService` tracks included and purchased credits apart (`included_balance`, `included_credits`) and
  has refunds, expiries and audited platform adjustments; Phase 6 `SmsAllowanceService` follows the SMS policy for
  trials and expiry.
- Phase 9–11 upload services store files through `SchoolStorageUsage` (same paths and disks as before).
- Phase 5 platform dashboard and school page show recorded SMS and storage figures instead of "pending" placeholders.
