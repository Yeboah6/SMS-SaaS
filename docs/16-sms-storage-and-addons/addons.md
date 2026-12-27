# Add-ons

The catalogue, prices and purchase flow are Phase 6 and 7; Phase 13 adds purchase rules, withdrawal and the pages.

## Catalogue

**Platform → Add-ons** (`platform.subscriptions.manage` to change, `platform.subscriptions.view` to read). An add-on
has a code, name, type, unit quantity, prices (monthly, termly, one-time; versioned in `prices`), the plans it is
offered on, active/inactive and, new in Phase 13, an optional **most per request** (`max_per_purchase`, 1–1000).

| Type | Unit | Billing | What payment does |
|---|---|---|---|
| `student_capacity` | 50 places (always blocks of 50) | recurring, prorated | adds places to the capacity (`CapacityService`) |
| `storage` | MB | recurring, prorated | adds to a configured plan storage allowance while the subscription grants access; not offered and refused while the plan's storage is not configured (Phase 13.1) |
| `sms_credits` | credits | one-time | adds purchased credits to the SMS wallet (once); the purchase then ends (`expired`) |
| `training`, `onboarding` | — | one-time | records a service to deliver: fulfilment `pending` → `in_progress` → `completed` |

**No commercial prices were invented.** Only the Phase 6 `student-capacity-50` add-on exists on the dev database; SMS
packs, storage, training and onboarding add-ons must be created and priced by the platform.

## Buying

Schools buy from **Administration → Add-ons**, **SMS** (credit packs) or **Storage** (storage add-ons), with
`subscription.manage`, on an **active, paid** subscription that is not set to cancel (trials cannot buy add-ons; Phase
6 rule). The school is always the school of the address; a school id sent by the browser is ignored.

1. `AddonPurchaseService::request` (subscription row locked) checks the add-on is active and offered on the plan,
   configured, for storage that the plan's storage allowance is configured (Phase 13.1), within `max_per_purchase`,
   and that **no earlier request for the same add-on is still awaiting payment**; it prices it (prorated for recurring
   add-ons) and creates the purchase (`pending_payment`), a Phase 7 billing action and its invoice. Audited `subscription.addon_requested`.
2. The school pays the invoice through the Phase 7 checkout. Only a payment verified with the provider reaches
   `PaymentOutcomeHandler`, which activates the purchase once per billing action (a repeated webhook or verification
   changes nothing). A browser returning from checkout activates nothing.
3. **Withdraw**: an unpaid request can be withdrawn by the school (`subscription.manage`); its billing action and
   invoice are cancelled. Refused when the request is paid, or while a checkout is in progress (the invoice is
   `pending`: the payment may still succeed). Audited `subscription.addon_withdrawn`, history `addon_withdrawn`.

The school's **Add-ons** page lists available add-ons and every purchase with its payment state (invoice, payment
reference and status), fulfilment status and dates, and the resulting entitlements. **Platform → Add-ons → Purchases**
lists every school's purchases with filters by type and status.

## Entitlements and refunds

- Capacity and storage count only while the purchase is `active` and the subscription grants access
  (`EntitlementService`); when a subscription lapses, recurring add-ons end with the period (Phase 6).
- **Refunds never change entitlements automatically** (Phase 7 rule, kept): a refunded add-on stays active until a
  platform administrator removes it (`AddonPurchaseService::remove`, refused when it would put the school above its
  active students). SMS credits already added are not taken back by a refund; a platform SMS manager can adjust the
  wallet with a reason if that is agreed with the school.
- Training and onboarding: the platform sets the fulfilment status with a note (`platform.subscription.addon_fulfilment`).
