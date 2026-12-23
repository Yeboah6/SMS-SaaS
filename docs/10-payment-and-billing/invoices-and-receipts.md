# Invoices and receipts

## Invoices

- Issued automatically by `BillingActionObserver` in the same transaction that creates a Phase 6 billing action
  (new subscription, reactivation, renewal, upgrade, add-on purchase). One invoice per action.
- Number `INV-YYYYMM-XXXXXXXXXX`; due on the action's due date, or `PAYMENTS_INVOICE_DUE_DAYS` (7) after issue.
- Statuses: `issued` → `pending` (a checkout is in progress) → `paid`; `overdue` once the due date passes
  (`payments:process`, which also notifies the school); `cancelled` when Phase 6 withdraws the action (re-quotes,
  cancellations, expired quotes). Amounts never change in place: Phase 6 re-quotes by cancelling and creating a new
  action, which gives a new invoice. A `draft` status is not used: invoices only exist for priced, issued requests.
- The `snapshot` keeps the issuer (`PAYMENTS_ISSUER_*`), the school's billing identity (legal name, code, address,
  digital address, email, phone, tax id) and the items as they were at issue, so later changes do not alter it.

## Receipts

- Issued only for a payment confirmed by the provider (one per payment, `payment_id` unique), including payments
  that are then flagged for review. They acknowledge money received.
- Number `RCT-YYYYMM-XXXXXXXXXX`; snapshot of issuer, payer, references, provider, method, paid date and items.
- Immutable: the model refuses updates and deletes.

## PDFs

`BillingDocuments` renders invoice and receipt PDFs from the snapshots with a small built-in PDF writer
(`App\Support\Pdf\SimplePdf`: text only, Helvetica, A4). No external PDF library or network access is needed.
Downloads are `Cache-Control: private, no-store` and authorised like the records (own school with
`subscription.view`, or platform `platform.billing.view`).
