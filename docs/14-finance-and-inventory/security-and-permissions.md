# Security and permissions

## New permissions

Phase 11 adds 24 school permissions (17 finance, 7 inventory) to the `Permission` enum. `finance.view` (open the
finance dashboard) and `finance.manage` (finance settings: payment methods, numbering, credit sales) already existed;
neither grants any of the actions below. Run `php artisan access:sync` after deploying to add them to every school's
roles.

| Permission | Allows |
|---|---|
| `finance.fee_categories.view` / `.manage` | See / create and change fee categories |
| `finance.fee_structures.view` / `.manage` | See / create, change, activate, deactivate fee structures and assign optional fees |
| `finance.invoices.view` / `.manage` | See invoices and student accounts (with `finance.payments.view`) / generate invoices, create additional invoices, change due dates, cancel |
| `finance.payments.view` | See payments, receipts and online checkouts |
| `finance.payments.record` | Record counter payments and start online checkouts |
| `finance.payments.reverse` | Reverse a payment (also needed to void a paid sale) |
| `finance.payments.refund` | Refund part or all of a payment; confirm or cancel a refund awaiting the payment provider (Phase 11.1) |
| `finance.discounts.manage` | Request discounts; give a discount on a sale |
| `finance.scholarships.manage` | Create scholarships and request awards |
| `finance.discounts.approve` | Approve, reject and revoke discounts and scholarship awards requested by someone else |
| `finance.expenses.view` / `.manage` | See expenses / record and change pending expenses, add documents, manage expense categories and suppliers |
| `finance.expenses.approve` | Approve, reject and void expenses recorded by someone else |
| `finance.reports.view` | Finance reports |
| `inventory.view` | Items, stock, purchases, movements, suppliers |
| `inventory.manage` | Items, categories, suppliers |
| `inventory.purchases.manage` | Draft, receive and cancel purchases |
| `inventory.stock.adjust` | Stock adjustments and an opening quantity on a new item |
| `inventory.sales.view` / `.manage` | See sales / sell to students and void sales |
| `inventory.reports.view` | Inventory reports |

## Role defaults

Nothing was given to every role. Changes from Phase 10.1 are additions only; nothing was removed from any role.

| Role | Finance and inventory permissions |
|---|---|
| Proprietor, Headteacher | all (they hold every school permission) |
| Accountant | `finance.view`, `finance.manage`, fee categories and structures (view, manage), invoices (view, manage), payments (view, record, reverse, refund), discounts and scholarships (manage, **not approve**), expenses (view, manage, **not approve**), finance reports, `inventory.view`, `inventory.sales.view`, `inventory.reports.view` |
| Bursar | `finance.view`, `finance.manage`, fee categories and structures (view), invoices (view, manage), payments (view, record), expenses (view, manage), finance reports, `inventory.view`, `inventory.sales.view`, `inventory.sales.manage`. **No** reversals, refunds, fee set-up, discounts, scholarships or approvals |
| Inventory Officer | all `inventory.*` (view, manage, purchases, stock adjust, sales view and manage, reports). No finance permissions: a sale records its own payment without `finance.payments.record` |
| School Administrator | `finance.view` only (unchanged) |
| Assistant Headteacher, teachers, Examination Officer, Admissions Officer, Non-teaching Staff, Parent, Student | none |

**Effect on role assignment.** Under the Phase 4 rule (an actor gives out only roles whose permissions they hold),
the School Administrator can no longer give out the Inventory Officer role or manage its holders, because it does not
hold the new `inventory.*` permissions. The Accountant and Bursar were already outside its reach. No exception was
added and the administrator was not given these permissions; the Proprietor and Headteacher assign these roles. One
existing test expectation (`tests/Feature/Access/RoleAssignmentPolicyTest.php`, "offers a school administrator only
the roles they may give out") was updated for this, with a comment, and now also asserts that Inventory Officer and
Accountant are **not** assignable by the administrator.

## Independent approval (Phase 11.1)

Discounts, scholarship awards and expenses are always recorded as **pending**. Nothing approves them automatically.

- **Who may decide.** Approving or rejecting needs the permission (`finance.discounts.approve` for discounts and awards,
  `finance.expenses.approve` for expenses) **and** independence from the request:
  - the person who asked for it (`requested_by`, or `recorded_by` for an expense) never decides on it;
  - neither does anyone who changed it while it was pending (found from its `.updated` entries in the audit log);
  - this applies to every role, **the Proprietor and the Headteacher included**.
- **Where it is enforced.** `IndependentApproval`, called by `ReductionService::decide()` and `ExpenseService::decide()`,
  refuses the decision. So the rule holds for HTTP requests and direct service calls alike. The pages hide the buttons
  and say why ("You asked for this…", "You changed this…").
- **With no other approver**, the request stays pending; there is no automatic approval.
- **Locking.** The decision locks the row, so two approvers deciding at the same moment cannot both succeed. A request
  that was approved or rejected cannot be decided again.
- **Scholarship cover is fixed while awards are open.** An award gives what its scholarship covers. So while a
  scholarship has pending or approved awards, its type, value and fee category cannot change. Otherwise an approved
  award would change without a new approval.
- **Audit.** Each decision records:
  - the decision;
  - the requester (`requested_by` / `recorded_by`);
  - the approver (`decided_by`, and the entry's user);
  - `decided_at`;
  - the decision note, and the request's reason.

  Recording entries name the requester. Phase 11 recorded a `self_approved` flag; it is gone, because self-approval is
  gone.
- **Roles.** Permissions and role defaults are unchanged. The Accountant can request discounts and awards but not
  approve them. The Bursar records expenses but does not approve them.

## Refunds through the payment provider (Phase 11.1)

- **Separate permissions.** Reversals and refunds are separate from recording payments, and the Bursar has neither.
- **Who confirms.** Confirming or cancelling a refund that awaits the provider needs `finance.payments.refund`; that is
  checked by the route and again by the service.
- **What a confirmation needs.** The provider's refund reference: 4–100 characters, letters, digits and `. _ - / :`,
  no spaces. It is unique per school, in the service and by a unique index. It also needs a completion date no later
  than today and no earlier than the payment.
- **Once only.** Confirmation locks the payment and the refund, so a second confirmation, or one racing a
  cancellation, is refused.
- **No provider call.** The application never calls a provider refund API for school fees.

## Where checks happen

1. **Route middleware** `can:<permission>` on every route (`routes/school.php`), after `EnsureSchoolMembership`.
2. **Services** check again for every write (`AuthorizesActions::authorize`, which throws
   `AuthorizationException`, a 403). For example `FeePaymentService::reverse` checks `finance.payments.reverse` even when
   called from code, and `SaleService::void` checks `finance.payments.reverse` before reversing a sale's payment.
3. **Controllers** that serve several permissions check them explicitly: discounts and scholarships (manage or
   approve), suppliers (`inventory.view` or `finance.expenses.view` to see, `inventory.manage` or
   `finance.expenses.manage` to change), student lookup (any finance permission that needs to find a student),
   attachment downloads (`finance.expenses.view` for an expense's documents, `inventory.view` for a purchase's).
4. **The frontend** hides what the user cannot do (`<Can>`, `useAuthorization`). This is display only.

## Tenant isolation

- Every model uses `BelongsToSchool`: queries are scoped to the school resolved from the host, and `school_id` is set
  on create. A `school_id` sent by the browser is ignored (tested).
- Route model binding uses public ids through the scoped models, so another school's invoice, payment, student,
  item, sale or attachment is a 404 (tested for each kind of record).
- Composite foreign keys make cross-school references impossible in the database.
- Ids inside request bodies (student, invoice, item, class, category, supplier, method, term) are looked up through the
  scoped models and refused when they belong to another school ("Choose a student of this school.").
- Prices, costs, balances, receipt numbers and invoice numbers are computed on the server, never taken from the browser.
- Online checkouts: the webhook path switches to the checkout's own school with `SchoolContext::runAs()` before
  touching any record.
- Files are stored per school with `SchoolStorage` and served through authorised routes; `assertOwned` refuses a path
  outside the school's directory.

## Separation from SaaS billing

School-fee code never reads or writes `invoices`, `payments`, `payment_attempts`, `receipts`, `refunds`,
`school_subscriptions`, `subscription_*` or `sms_wallet*`. The webhook fallback for `FEE-` references calls only
`FeeCheckoutService`. A test sends duplicate webhooks for a school-fee checkout and checks that the platform payment,
invoice and SMS wallet transaction counts and the subscription period are unchanged.

## Payment safety

- Provider-hosted checkout only; no card numbers, CVV, PINs or Mobile Money credentials are collected or stored.
- A payment is recorded as successful only after the server verifies the transaction with the provider; the browser's
  return parameters are ignored. Staff cannot mark an online payment as paid.
- Secrets stay in the existing Phase 7 configuration. Subaccount codes are settlement identifiers, not secrets; they
  are stored in school settings and never sent to the browser.
- Audit metadata holds references, amounts, statuses and reasons only, never secrets (tested).

## Audit events

Recorded with `AuditLogger` in `school_audit_logs` (user, action, record, metadata, IP):

- **Set-up:** `finance.settings.updated`, `finance.payment_method.created` / `.updated`, `finance.fee_category.created`
  / `.updated`, `finance.fee_structure.created` / `.updated` / `.activated` / `.deactivated` / `.deleted`,
  `finance.fee_assignment.added` / `.removed`.
- **Invoices:** `finance.invoices.generated`, `finance.invoice.created` / `.updated` / `.cancelled`.
- **Payments:**
  - `finance.payment.recorded` / `.reversed`;
  - `.refunded` for a refund the school paid out, with `channel` and `status`;
  - `.refund_requested` for a refund recorded as awaiting the provider;
  - `.refund_confirmed`, with the provider reference, the completion date, `recorded_by`, `confirmed_by` and
    `confirmed_at`;
  - `.refund_cancelled`;
  - `finance.online_payment.started` / `.confirmed` / `.review`.
- **Reductions:** `finance.discount.requested` / `.updated` / `.approved` / `.rejected` / `.revoked`,
  `finance.scholarship.created` / `.updated` / `.awarded`, `finance.scholarship_award.approved` / `.rejected` /
  `.revoked`.
- **Expenses:** `finance.expense.recorded` / `.updated` / `.approved` / `.rejected` / `.voided`,
  `finance.expense_category.created` / `.updated`, `finance.supplier.created` / `.updated`,
  `finance.attachment.added`.
- **Inventory:** `inventory.category.created` / `.updated`, `inventory.item.created` / `.updated`,
  `inventory.purchase.created` / `.updated` / `.received` / `.cancelled`, `inventory.stock.adjusted`,
  `inventory.sale.completed` / `.voided`.

Stock movements are their own audit trail (who, when, why, before and after) and are never changed.

## Rate limits

Payment recording and sales 60 a minute, invoice generation 10 a minute, PDFs 30 a minute, uploads 30 a minute,
student lookup 120 a minute, online checkout start uses the Phase 7 `payment-checkout` limiter.
