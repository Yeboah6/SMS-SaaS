# SMS wallet, allowance and top-ups

The wallet is the Phase 6 one: one `sms_wallets` row per school and an append-only ledger
(`sms_wallet_transactions`). Every change is a ledger entry written in the same transaction as the balance, with the
wallet row locked (`SELECT … FOR UPDATE`). Phase 13 extends it; it does not replace it.

## Included and purchased credits

`sms_wallets.included_balance` is the part of the balance that came from the included termly allowance, and each
ledger entry's `included_credits` is the part of its credits that moved that bucket. Purchased credits are
`balance − included_balance`. A database CHECK added in Phase 13 keeps `0 ≤ included_balance ≤ balance`, which also
means the balance itself can never be below zero in the database (the service refuses an overdraft before that).

| Ledger type | Credits | Written by |
|---|---|---|
| `allowance` | + (all included) | `SmsAllowanceService::allocate`, once per school and academic term (unique) |
| `top_up` | + (all purchased) | `PaymentOutcomeHandler` → `SubscriptionEngine::activateAddons`, after a verified payment |
| `consumption` | − (included first) | `SmsSender`, when a text is handed to the provider (reference `sms:{message}`) |
| `refund` | + (same buckets as the charge) | `SmsSender`, when a charged text failed (reference derived from the charge) |
| `expiry` | − (included only) | `SmsAllowanceService::expireDue`, under the `term_end` policy, the default (reference `expiry:{allowance}`) |
| `adjustment` | ± (bucket chosen) | `SmsWalletService::adjust`, by a platform SMS manager, with a reason (reference `adjust:{uuid}`) |

Every entry with a reference is written once: a repeated call returns the first entry (and a repeated adjustment is
not audited again). The migration back-filled `included_credits` for existing allowance entries and set
`included_balance` from them; nothing had been consumed before Phase 13.

## Term allowance

Unchanged from Phase 6 and still never tied to billing periods:

- allocated once per school and **academic term** (`subscriptions:allocate-sms`, daily at 01:30, idempotent; the
  database refuses a second allowance row for the same school and term);
- a **monthly renewal never resets or adds** to it;
- the amount is the subscription's `sms_allowance_override` or the plan's `sms_allowance_per_term`; unset means none;
- no allowance without a subscription that grants access.

Phase 13 adds two platform policy settings (Platform → SMS → Settings):

| Setting | Default | Meaning |
|---|---|---|
| `allowance_during_trial` | on (`config/subscriptions.php`) | Whether trial subscriptions receive the allowance |
| `allowance_expiry` | `term_end` (Phase 13.1; confirmed commercial policy) | `term_end`: when a term ends, what is left of its allowance expires (one `expiry` entry, audited `platform.subscription.sms_allowance_expired`) before the next allowance is allocated. `carry_over`: unused included credits stay (the Phase 6 behaviour, still selectable). Purchased credits never expire. |

### When a term ends (`term_end`)

A term has ended at the first of:

- the school closes it, or activates the next term (it is no longer the school's active term);
- its end date has passed (on the day after its last day; the application timezone, `Africa/Accra`).

`subscriptions:allocate-sms` runs every night at 01:30 (scheduler) in the platform context and first expires the
allowance of every term that has ended, school by school, in each school's own wallet; then it allocates the
allowance of each school's active term. So included credits expire in the night after a term's last day at the
latest, and before the next term's allowance arrives. Further rules:

- **Once**: the expiry entry's reference is `expiry:{allowance id}` (unique per school), checked again under the
  wallet row lock, so a repeated or overlapping run writes nothing more.
- **Only what is left** of that term's allowance is removed (included credits are spent oldest allowance first);
  purchased credits and refunds of purchased credits are never touched.
- **No allowance for a term that has already ended** (`term_ended`), even while the school still shows it as running,
  so an allowance never arrives only to expire the next night.
- A term whose dates are changed after its allowance expired does not get the expired credits back (the ledger is
  append-only); a platform SMS manager can adjust the wallet with a reason if that is agreed.
- Monthly renewals never reset, add to or expire the allowance: it belongs to the term.

## Top-ups

SMS credit packs are add-ons of type `sms_credits` with `unit_quantity` credits per unit, created and priced by the
platform in the add-on catalogue (none exist on the dev database; no prices were invented). A school buys one from
**SMS** or **Add-ons** (`subscription.manage`, active paid subscription). The purchase creates a Phase 7 billing action
and invoice; the credits are added **only** when `PaymentOutcomeHandler` receives a payment verified with the provider
(webhook or server-side verification), once per billing action. Landing on a page after checkout, a failed payment or
a cancelled checkout adds nothing.

## Adjustments and reconciliation

- **Platform → SMS → (school)** shows a school's wallet, its ledger and allowances. Holders of `platform.sms.manage`
  can add or remove credits in either bucket with a reason (5–250 characters). Each form carries a fresh UUID so a
  double submission records one entry. A correction cannot take the wallet below zero. Audited as
  `platform.sms.wallet_adjusted` with credits, bucket, reason and the balance after.
- **Schools cannot change their wallet**: no school route writes to it, and `SmsWalletService::adjust` refuses anyone
  without `platform.sms.manage`.
- **Platform → SMS → Reconciliation** lists messages stuck in `queued` (> 15 min) or `sending` (> 30 min), texts failed
  in the last 7 days, the number awaiting delivery reports, rejected and unmatched webhook events, and wallets whose
  balance or included balance differs from the sum of their ledger (`SmsWalletService::inconsistent()`, one aggregate
  query, platform context only). Differences are shown, never corrected automatically.
