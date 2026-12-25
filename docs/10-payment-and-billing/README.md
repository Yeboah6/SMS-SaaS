# Payment and billing integration (Phase 7)

How schools pay for their subscription online, and how the platform team tracks, verifies, refunds and reconciles
those payments. Paystack is the primary provider and Flutterwave the alternative; both sit behind one gateway
abstraction and both use **provider-hosted checkout**, so card and Mobile Money details are never entered on, sent to
or stored by this application.

> **Verification status.** Everything here is covered by automated tests with the provider APIs **faked**
> (`Http::fake`). No transaction has been made against the Paystack or Flutterwave sandbox and no real webhook has been
> delivered, because no test credentials or public URL were available in development. See
> [verification-status.md](verification-status.md) before relying on this in production.

> **Prices are still unset.** Phase 6 left plan and add-on prices to the platform team. Until a price is configured,
> no billing action, invoice or payment can exist, so there is nothing to pay.

| Document | Contents |
|---|---|
| [architecture.md](architecture.md) | Tables, services, routes, screens and how Phase 7 connects to the Phase 6 subscription engine |
| [checkout-and-verification.md](checkout-and-verification.md) | Starting a payment, provider failover, the return page, verification and fulfilment |
| [webhooks.md](webhooks.md) | Signature checks, de-duplication, queueing, re-verification |
| [invoices-and-receipts.md](invoices-and-receipts.md) | Invoice and receipt lifecycle, numbering, snapshots, PDFs |
| [refunds-and-reconciliation.md](refunds-and-reconciliation.md) | Refunds, reviews, duplicates, manual verification, the reconciliation screen |
| [provider-setup.md](provider-setup.md) | Accounts, KYC, keys, webhook URLs, environment variables, sandbox test plan |
| [security-and-audit.md](security-and-audit.md) | Secrets, authorisation, tenant isolation, rate limits, audit and notifications |
| [verification-status.md](verification-status.md) | What was tested how, and what has not been verified |
| [deferred.md](deferred.md) | Limitations and work left for later |

## School-fee payments (Phase 11)

Phase 11 lets a school collect its **own** fees online through the same Paystack and Flutterwave adapters. This is not
SaaS billing and shares none of its records: see [school-fee payments](../14-finance-and-inventory/modules.md#online-fee-payments)
and the notes in [webhooks.md](webhooks.md#school-fee-checkouts-phase-11). In short:

- school-fee checkouts live in `fee_checkouts` with `FEE-` references, never in `payment_attempts`, `payments`,
  `invoices` or `receipts`; a confirmed checkout becomes a `fee_payments` row with its own receipt number;
- the money is routed to the school's own provider **subaccount**, linked by the platform team with
  `php artisan school-fees:settlement {school} {provider} {code}`; without a subaccount, online fee payment is not
  offered (it fails closed);
- nothing in a school-fee payment activates, renews or changes a subscription, an SMS wallet or a SaaS invoice;
- a school-fee refund through the provider is never sent to the provider API (unlike the SaaS `refunds` above). The
  school makes it in the provider's dashboard, and it counts only once confirmed with the provider's refund reference
  (Phase 11.1). It uses `fee_refunds`, never `refunds`.
