# Modules

Services are in `app/Services/Finance` and `app/Services/Inventory`, controllers in
`app/Http/Controllers/School/Finance` and `app/Http/Controllers/School/Inventory`, models in `app/Models/Finance`
and `app/Models/Inventory`, enums in `app/Enums/Finance` and `app/Enums/Inventory`, and pages in
`resources/js/pages/school/finance`, `resources/js/pages/school/inventory` and `resources/js/pages/school/reports`
(the report viewer shared by finance and inventory). All routes are in `routes/school.php` under `/school/finance`,
`/school/inventory` and `/school/suppliers`. Every URL carries a public id (ULID) resolved through a school-scoped
model, so another school's id is a 404.

Money is `DECIMAL(14,2)` in the database and `App\Support\Money` (brick/math) in PHP; no amount is ever a float. A
school bills in one currency, its configured currency (`FinanceSettings::currency()`).

## Finance settings

`FinanceSettings` (category `finance` in the school settings) holds the numbering prefixes and digits (invoices `INV`,
receipts `RCT`, refunds `RFD`, expenses `EXP`, purchases `PUR`, sales `SAL`; at least three digits, default five), the
default number of days to pay (14) and whether credit sales are allowed (no, by default). Online collection settings
(the provider subaccounts, category `finance_online`) are set by the platform team with
`school-fees:settlement`, not by the school.

`PaymentMethodService` manages the school's payment methods. Each has a type (`cash`, `mobile_money`,
`bank_transfer`, `cheque`, `online`, `other`) that drives behaviour and a name the school chooses ("MTN MoMo",
"GCB account"). Mobile money, bank transfer, cheque and online payments need a transaction reference. The `online`
method is created by the system for verified provider payments and cannot be chosen at the counter.

Page: `finance/settings` (`finance.manage`).

## Fee set-up

- **Fee categories** (`FeeCategoryController`): name, unique code, description, active or inactive.
- **Fee structures** (`FeeStructureController`, `FeeSetupService`): category, academic year, amount, frequency
  (`termly` — every term, or only one term; `annual` — once a year; `one_time` — once per student), mandatory or
  optional, all classes or chosen classes, and a due date (fixed, or a number of days after the invoice date, or the
  school default). A structure is `draft`, `active` or `inactive`.
- **Activation** needs an active category and at least one class. Two active **mandatory** structures of the same
  category may not cover the same class for overlapping periods of the same year (a termly structure for one term
  overlaps the "every term" structure and the annual one). The check runs inside the transaction that activates.
- **Optional fees** are taken by chosen students (`student_fee_assignments`), who must be actively enrolled that year in
  a class the fee applies to. A student cannot take two optional fees of the same category for the same period.
- **After billing**, a structure's amount, period, frequency and classes are fixed; its invoices keep their own copy of
  each line. Deactivate it and create a new one to change them. Only an unbilled draft can be deleted.

Pages: `finance/fee-categories/index`, `finance/fee-structures/{index,create,edit,show}`.

## Invoices

`FeeInvoiceService`, `FeeInvoiceController`.

- **Generation** (`/finance/invoices/generate`): for a term, by class, stream or chosen students. A preview shows who
  would be billed and for what before anything is written. Each eligible student gets one invoice with every fee not
  yet billed for that period. Only students actively enrolled in the term's academic year are billed, in the class of
  that enrolment.
- **No double billing.** Every fee line has a billing key `s{student}-f{structure}-{period}` (period `t{term}`,
  `y{year}` or `once`) with a unique index. Running the generation twice, or from two screens at once, bills nobody
  twice: the second run skips the student, and a race ends in the unique key refusing the insert. Cancelling an
  invoice clears its keys so a corrected bill can be issued.
- **Additional invoices** (`/finance/invoices/create`): an explicit extra charge (lost book, trip, re-sit) with its own
  lines and a reason, by holders of `finance.invoices.manage`. It is never tied to a fee structure, so it is never a
  second bill of a fee.
- **Statuses:** `issued`, `partially_paid`, `paid`, `cancelled`. **Overdue** is not stored: an unpaid or part-paid
  invoice is overdue when its due date has passed.
- **Changes:** only the due date and notes of an unpaid or part-paid invoice. Cancelling needs a reason and is refused
  while money is on the invoice (reverse or refund the payments first). Sale invoices are cancelled by voiding the
  sale.
- **PDF:** `/finance/invoices/{invoice}/pdf` (`FinanceDocuments`, `SimplePdf`); the page has a print view.

Pages: `finance/invoices/{index,create,generate,show,edit}`.

## Discounts and scholarships

`ReductionService`, `DiscountController`, `ScholarshipController`.

- **Discounts:** fixed amount or percentage (at most 100), for one student or one class, for a year or one term,
  optionally limited to one fee category, with a reason.
- **Scholarships:** a named scholarship (fixed or percentage, optionally limited to a category) awarded to a student for
  a year or one term. One open (pending or approved) award of a scholarship per student and period, enforced by a
  unique virtual key.
- **Approval (independent since Phase 11.1):** both start as `pending` and reduce nothing until approved.
  - The approver holds `finance.discounts.approve` and did not request or change the request ("Someone else must
    decide on a request you made.").
  - This applies to every role, the Proprietor and the Headteacher included. Nothing is approved when recorded, and
    with no other approver a request stays pending.
  - Rejecting and revoking need a note.
  - While a scholarship has pending or approved awards, what it covers (type, value, fee category) cannot change.
  - See [security-and-permissions.md](security-and-permissions.md#independent-approval-phase-111).
- **Applying:** approved reductions are applied when invoices are generated, as negative lines pointing at the fee line
  they reduce. Scholarships first, then discounts, each **capped at what is left of the line**, so a fee line never
  goes below zero and an invoice never below zero. A percentage applies to every matching line; a fixed amount is used
  once per invoice, spread over its matching lines. An invoice already issued keeps its lines; to apply a late
  discount, cancel and re-issue it.

Pages: `finance/discounts/{index,create,edit,show}`, `finance/scholarships/{index,create,edit,show}`.

## Payments, reversals and refunds

`FeePaymentService`, `FeePaymentController`.

- **Recording** (`finance.payments.record`): student, amount, date (not in the future), method, transaction reference
  (required except for cash; unique per school and method), notes. The receipt number comes from `SequenceGenerator`;
  the receiving staff member is the signed-in user.
- **Allocation:** the payment is allocated in full to the student's open invoices, oldest due first, or as the cashier
  chooses. An allocation can never exceed an invoice's balance, each invoice is chosen once, the allocations must add
  up to the payment, and a payment can never be more than the student owes (**overpayment is refused**; there is no
  credit balance). The invoices are locked (`lockForUpdate`) while the allocation is checked and written, so two
  cashiers cannot over-pay the same invoice at the same moment.
- **No edits, no deletes.** There is no update or delete route for a payment. A mistake is **reversed**
  (`finance.payments.reverse`): the whole payment, with a reason; its allocations are marked reversed and the invoices
  become due again; the payment stays on record as `reversed`. Money given back is a **refund**
  (`finance.payments.refund`): part or all of what the payment still covers, with a reason, numbered `RFD-`. A refund
  reduces the latest allocation first. Payment statuses: `confirmed`, `partially_refunded`, `refunded`, `reversed`.
- **Two kinds of refund (Phase 11.1).**
  - **Paid back by the school** (channel `school`): cash, Mobile Money, bank transfer or cheque, with the method, the
    date (not before the payment) and a reference where the method needs one. It is `completed` when recorded and
    takes the money off at once. It never names a provider transaction.
  - **Through the payment provider** (channel `provider`, online payments only): the application records it as
    `awaiting_provider` and changes **no** balance; the school makes the refund in the provider's dashboard. Then a
    holder of `finance.payments.refund` confirms it. Confirming needs:
    - the provider's refund reference (unique per school);
    - the date the provider completed it;
    - an optional note.

    Only then does it take the money off the payment and its invoices, dated on that completion date. A refund the
    provider never made is **cancelled** with a reason.
  - While a refund awaits the provider, its amount is held against the payment, so the refunds of a payment can never
    exceed what it covers.
  - Refund statuses: `completed`, `awaiting_provider`, `cancelled`. A completed refund is never cancelled or edited.
  - An online payment can also be refunded by the school itself (in cash, for example); that refund is a `school`
    one.
- **Online and sale payments:** a payment verified with a provider cannot be reversed here (record a refund instead);
  a sale payment is reversed by voiding the sale.
- **Receipts:** `/finance/payments/{payment}/receipt` (PDF).

Pages: `finance/payments/{index,create,show}`.

### Balance rules

For one invoice: `total = subtotal − reductions_total` and `balance = total − amount_paid`, where `amount_paid` is the
sum of its allocations that are not reversed, less what completed refunds took back from them. A refund awaiting the
provider takes nothing back until it is confirmed. For one student:

```
balance = Σ invoice totals (not cancelled) − Σ payments + Σ completed refunds + Σ reversed payments (net of their refunds)
```

The account page and the statement compute this independently (the statement as a running balance of dated entries:
invoices and reversals and refunds are debits; payments and cancellations are credits) and a test checks that they
agree with each other and with `Σ (total − amount_paid)` over the invoices. Same-day statement entries are ordered by
kind (invoices, payments, reversals and refunds, cancellations) and then by the time they were recorded.

## Student financial accounts

`StudentAccountService`, `StudentAccountController` (`finance.invoices.view` and `finance.payments.view`).

The account is the student's invoices, payments, refunds, discounts, scholarship awards and store purchases,
with totals (invoiced, paid, refunded, balance, overdue, open invoices) and a dated statement with opening and closing
balances (`/finance/accounts/{student}/statement`, also as PDF).

Only completed refunds are statement entries. A provider refund is dated when the provider completed it, and its
reference is shown. Refunds awaiting the provider are listed under the statement, on the page and in the PDF, as
requested but not yet made, and are left out of the balance. The account's summary shows their total. It is keyed on the student, not on the class or
enrolment, so it is unchanged when the student changes class, transfers or leaves; withdrawn and transferred students
stay listed. Nothing in finance deletes a student or an enrolment.

Pages: `finance/accounts/{index,show}`.

## Online fee payments

`FeeCheckoutService`, `FeeCheckoutController`, `WebhookProcessingService` (fallback for `FEE-` references), commands
`school-fees:settlement` and `school-fees:process`.

- **Reuse.** The Phase 7 `PaymentGatewayManager` and the Paystack and Flutterwave adapters are reused unchanged except
  for one optional field (`CheckoutRequest::$subaccount`, sent as Paystack `subaccount` or Flutterwave
  `subaccounts`). The webhook endpoint, signature check and `payment_webhook_events` de-duplication are the Phase 7
  ones.
- **Separate records.** A checkout is a `fee_checkouts` row with a `FEE-` reference. It never creates a
  `payment_attempts`, `payments`, `invoices` or `receipts` row, and never touches subscriptions or SMS wallets.
- **Settlement.** The money is routed to the school's own provider subaccount. A provider is offered only when a
  subaccount is linked for the school and the provider supports the currency; otherwise online fee payment is not
  available (fails closed). The platform team links it with
  `php artisan school-fees:settlement {school} {provider} {code}`.
- **Flow.** A staff member with `finance.payments.record` chooses the student, invoices and amount and starts the
  checkout; the provider's hosted page takes the payment (no card or Mobile Money details touch the application). The
  return page, the webhook and the scheduled `school-fees:process` all call `FeeCheckoutService::verify()`, which asks
  the provider for the transaction. A `?status=success` in the return URL is ignored.
- **Confirmation** runs in a transaction with the checkout row locked. A checkout that already has a payment is left
  alone, so duplicate webhooks and the return page together record **one** payment. The amount, currency and
  reference must match the checkout; a mismatch, or balances that changed so the allocations no longer fit, puts the
  checkout in **review** (audited) instead of recording a payment.
- A confirmed checkout becomes a `fee_payments` row (source `online`, the system `online` method, the provider
  transaction id as reference) with its own receipt number, allocated as chosen when the checkout started.
- **Refunds** of online payments are made by the school in the provider's dashboard and recorded here as awaiting the
  provider until confirmed with the provider's refund reference (see "Two kinds of refund" above). The application
  does not call a provider refund API for school fees.

Pages: `finance/online-payments/{index,create,show}`.

## Expenses and suppliers

`ExpenseService`, `SupplierService`, `FinanceAttachmentService`, `ExpenseController`, `SupplierController`.

- **Expense:** category, description, amount, date, academic year and term (taken from the date when not given),
  method, payee or supplier, notes, recorder, and supporting documents (PDF, JPEG, PNG or WebP, stored with
  `SchoolStorage`, downloaded through an authorised route). When no term is chosen, the term whose dates include the
  expense date is used.
- **Approval (independent since Phase 11.1):** always recorded as `pending`.
  - It is approved or rejected by a holder of `finance.expenses.approve` who neither recorded it nor changed it,
    whatever their role.
  - With no such approver it stays pending.
  - Only a pending expense can be changed. An approved expense is never edited or deleted: it is **voided** with a
    reason.
  - Only approved expenses count in reports and on the dashboard.
- **Filters:** category, status, academic year, term, date range, search.
- **Suppliers** are shared by expenses and inventory purchases (`/school/suppliers`); holders of
  `finance.expenses.manage` or `inventory.manage` manage them, and holders of `finance.expenses.view` or
  `inventory.view` can see them.

Pages: `finance/expenses/{index,create,edit,show}`, `finance/expense-categories/index`,
`finance/suppliers/{index,create,edit,show}`.

## Finance reports

`FinanceReports`, `FinanceReportController` (`finance.reports.view`), page `reports/{index,show}`.

| Key | Report |
|---|---|
| `fee-collection` | Billed and collected, invoice by invoice, with the collection rate |
| `outstanding` | Students who owe, with overdue amounts |
| `payment-history` | Every payment with method, reference and status (totals leave out reversed payments) |
| `daily-collection` | Money received each day, by method |
| `termly-collection`, `annual-collection` | Billing and collection per term, per year |
| `class-summary` | Billing and collection per class (the class the student was in when billed) |
| `expenses` | Approved expenses by date and category |
| `discounts` | Discount and scholarship lines applied to invoices |
| `income-expenditure` | Money collected (less refunds) against approved expenses, with the surplus or deficit |

The student statement is on the student account page. Filters: date range, academic year, term, class, status (each
report uses the ones that apply). Every figure is computed from the school's own records at request time; there is no
sample data. An unknown report key is a 404.

**Refunds in reports (Phase 11.1).** Collected totals, daily collection, income and expenditure, the dashboard and its
trend deduct **completed** refunds only, on the date the money went back. Refunds awaiting the payment provider are
shown apart:

- payment history: a "Refund awaiting provider" column and total;
- daily collection and income and expenditure: a summary line;
- the dashboard: a count linking to the payments filtered by `refund=awaiting_provider`.

**Stock purchases and their expenses (Phase 11.1 review).**

- **Counted once.** Finance totals (income and expenditure, the expenses report, the dashboard and the supplier's
  "approved expenses") count spending only through approved `expenses`. A received inventory purchase is never added
  to them. When a purchase is received with "record it as an expense", its one expense carries the spending, so it is
  counted once, and only once someone other than the receiver approves it.
- **Separate inventory views.** The inventory "Purchases received" report and the supplier's "Stock received" show
  the same purchase as stock, not as a second expense.
- **Cash basis.** Sales income is counted when paid, and stock spending when its expense is approved; the cost of
  goods sold (inventory margin report) is not deducted again.
- **No duplicate links.** The expense of a purchase keeps the purchase's amount (it cannot be edited to another
  amount), and a unique index stops one expense being linked to two purchases.
- **What is not detected.** An expense recorded by hand for a purchase that already has one is not detected
  automatically; record stock spending through the purchase.

## Finance dashboard

`FinanceDashboard`, `FinanceDashboardController` (`finance.view`), page `finance/dashboard`.

Invoiced, collected, outstanding and overdue totals with the collection rate; money received against approved
expenses (net); a collection trend; collection by method; recent payments, recent expenses, low-stock items, recent
sales and pending approvals. Each list is included only for holders of its permission (it is left out, not shown
empty). Filters: academic year, term, date range. There is no MRR, ARR or subscription revenue: that is the
platform's business, not the school's.

## Inventory

`InventoryCatalogueService`, `StockLedger`, `StockAdjustmentService`, `PurchaseService`, `SaleService`,
`InventoryReports`; controllers `InventoryItemController`, `PurchaseController`, `StockMovementController`,
`SaleController`, `InventoryReportController`. This is a store of books and supplies the school sells. It is **not a
library**: nothing is lent, borrowed or returned by a borrower.

- **Categories:** created on first use (exercise books, notebooks, textbooks, stationery, other); the school can add
  and rename its own.
- **Items:** name, SKU (unique per school), category, unit, purchase and selling prices, minimum stock, reorder level,
  preferred supplier, status, image. The quantity on hand is shown but cannot be edited: it changes only through the
  stock ledger. An opening quantity can be given when an item is created by someone holding `inventory.stock.adjust`;
  it is recorded as a movement.
- **Stock ledger** (`StockLedger`): the only code that changes `quantity_on_hand`. Each change locks the item row,
  refuses to go below zero, and writes an `inventory_stock_movements` row with the type, quantity, quantities before
  and after, unit cost, average cost after, reason, user and time. Movements are append-only: there is no update or
  delete route. The column is also `UNSIGNED`, so the database itself refuses a negative stock.
- **Purchases:** drafted (and correctable) until received; only receiving adds stock, at the purchase's unit costs,
  and can record the matching expense (for holders of `finance.expenses.manage`). A received purchase is never
  changed; mistakes are corrected with adjustments. A draft can be cancelled.
- **Adjustments** (`inventory.stock.adjust`): damaged, lost (down only), returned (up only), correction or other
  (either way), each with a reason.
- **Sales** (`inventory.sales.manage`): to a student, priced from the items (never from the browser), numbered `SAL-`.
  The items are locked while stock is checked and taken, so two sales can never sell the same last unit; overselling
  is refused ("Only 3 piece(s) of … in stock."). Every sale creates a **sale invoice** on the student's account. Paid at once, a payment
  with a receipt is allocated to it; on credit (only if the school allows credit sales) the invoice stays open and is
  paid like any other. A discount on a sale needs `finance.discounts.manage`. **Voiding** a sale puts the stock back
  (`sale_void` movements), reverses its payment (needs `finance.payments.reverse`) and cancels its invoice.

### Costing method

**Perpetual weighted average cost.** A receipt of `q` units at unit cost `c` into stock of `n` units at average `a`
moves the average to `(n × a + q × c) ÷ (n + q)`, kept to four decimals. Issues (sales, damage, loss) leave the
average unchanged and are costed at it; each sale line stores the unit cost at the time, so margins do not change
later. Stock value = quantity on hand × average cost. Example (tested): 100 units at 3.00 and then 50 at 3.60 give an
average of 3.2000 and a value of 480.00.

### Inventory reports

`InventoryReports` (`inventory.reports.view`): current stock, low stock (at or below the reorder level or minimum
stock), stock movements, purchases received, sales, damaged and lost stock at cost, item sales summary (quantity,
sales, cost, margin), student purchases, and stock valuation by category at weighted average cost.

Pages: `inventory/categories/index`, `inventory/items/{index,create,edit,show}`, `inventory/movements/{index,create}`,
`inventory/purchases/{index,create,edit,show}`, `inventory/sales/{index,create,show}`.

## Limitations

- **Provider APIs were faked.** No Paystack or Flutterwave sandbox transaction, subaccount split or real webhook was
  exercised. The subaccount fields follow the providers' documented initialize parameters and must be checked in the
  sandbox before live use.
- **Refunds of online payments** through the provider are made by the school in the provider's dashboard. The
  application does not call the provider's refund API for school fees. It records the refund as awaiting the provider
  until someone confirms it with the provider's reference, and that confirmation is a person's statement, not checked
  with the provider.
- **No parent or student portal:** staff start online checkouts. The checkout return route is inside the staff
  workspace.
- **No overpayment or credit balance:** a payment larger than what is owed is refused.
- **Late reductions** do not change invoices already issued (cancel and re-issue).
- **One currency per school.**
- **No browser verification:** the pages were not clicked through in a real browser.
- **Defaults are created on first use** (payment methods, inventory categories), not by the migrations.
