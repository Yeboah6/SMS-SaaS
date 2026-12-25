# Database

Three additive migrations. No earlier migration was edited. Every new table is school-owned: it has `school_id` (FK to
`schools`, restrict on delete), and every table that others point at has a `UNIQUE (id, school_id)` key. References to
school-owned parents are composite foreign keys `(x_id, school_id)`, so a row can never point at another school's
record. The invoice's stream uses `(class_stream_id, school_class_id)`, so the stream always belongs to the invoice's
class. Nothing cascades on delete: school-owned parents are `restrict`, and user references (`created_by`,
`received_by`, `decided_by` and so on) are `set null`, so removing a user never removes a financial record.

Money columns are `DECIMAL(14,2)`; the item average cost, sale unit cost and movement costs are `DECIMAL(14,4)`.
Quantities are `UNSIGNED` integers, so the database refuses negative stock even if application code were bypassed.
Numbers that people see (invoice, receipt, refund, expense, purchase and sale numbers) are unique per school.

None of these tables is touched by, or touches, the Phase 7 SaaS billing tables (`invoices`, `payments`,
`payment_attempts`, `receipts`, `refunds`) or the subscription and SMS wallet tables. The only shared table is
`payment_webhook_events`, which de-duplicates provider webhooks for both.

## `2026_12_30_000001_create_fee_tables`

| Table | Purpose | Unique keys and indexes |
|---|---|---|
| `school_payment_methods` | The school's payment methods: type (`cash`, `mobile_money`, `bank_transfer`, `cheque`, `online`, `other`), name, whether a reference is required, active, order | `(school_id, name)`; `(id, school_id)` |
| `fee_categories` | Types of fee: name, code, description, status | `(school_id, name)`; `(school_id, code)`; `(id, school_id)` |
| `fee_structures` | A fee for an academic year: category, optional term, name, currency, amount, frequency (`termly`, `annual`, `one_time`), mandatory, all classes, fixed due date or due days, status (`draft`, `active`, `inactive`), activation dates | `public_id`; `(id, school_id)`; index `(school_id, academic_year_id, status)`; FKs to category, year, term |
| `fee_structure_classes` | Classes a structure applies to | `(fee_structure_id, school_class_id)`; index `(school_id, school_class_id)` |
| `student_fee_assignments` | Optional structures taken by a student | `(student_id, fee_structure_id)`; index `(school_id, fee_structure_id)` |
| `discounts` | Fixed or percentage reduction for a student or class, year or term, optional category; reason; status (`pending`, `approved`, `rejected`, `revoked`), requester, decider, note | `public_id`; `(id, school_id)`; index `(school_id, status, academic_year_id)` |
| `scholarships` | Named scholarship: sponsor, coverage (fixed or percentage) and value, optional category, description, status, creator | `public_id`; `(school_id, name)`; `(id, school_id)` |
| `student_scholarships` | An award to a student for a year or term, with a reason and approval (status, requester, decider, note) | `public_id`; `(id, school_id)`; **virtual `open_award_key`** = scholarship, student, year and term while `pending` or `approved`, else `NULL`, with a unique index: one open award per student and period |
| `fee_invoices` | A student invoice: number, kind (`fees`, `additional`, `sale`), status (`issued`, `partially_paid`, `paid`, `cancelled`), currency, subtotal, reductions total, total, amount paid, issue and due dates, year, term, class and stream at billing time, issuer, cancellation reason, who and when | `public_id`; `(school_id, number)`; `(id, school_id)`; indexes `(school_id, status, due_date)`, `(school_id, student_id)`, `(school_id, academic_term_id)`, `(school_id, issue_date)` |
| `fee_invoice_items` | Lines: kind (`fee`, `charge`, `item`, `discount`, `scholarship`), the structure, category, discount or award it comes from, the line it reduces, quantity, unit amount, signed amount, mandatory, **billing key** | `(school_id, billing_key)` (NULL for lines that are not fees and for cancelled invoices); indexes `(school_id, fee_invoice_id)`, `(school_id, kind)` |

## `2026_12_30_000002_create_fee_payment_and_expense_tables`

| Table | Purpose | Unique keys and indexes |
|---|---|---|
| `fee_payments` | Money received: receipt number, student, amount, refunded amount, currency, date, method and its type, transaction reference, payer name, source (`counter`, `online`, `sale`), status (`confirmed`, `partially_refunded`, `refunded`, `reversed`), notes, receiver, reversal reason, who and when | `public_id`; `(school_id, receipt_number)`; `fee_payments_method_reference_unique (school_id, school_payment_method_id, transaction_reference)`; `(id, school_id)`; indexes on date, student, status |
| `fee_payment_allocations` | The part of a payment applied to one invoice; refunded amount; reversed at | `(fee_payment_id, fee_invoice_id)`; index `(school_id, fee_invoice_id)` |
| `fee_refunds` | Money paid back: reference, payment, amount, currency, method, transaction reference, reason, who recorded it. Phase 11.1 added: `channel` (`school` or `provider`); `status` (`completed`, `awaiting_provider`, `cancelled`); the provider's `external_reference`; who confirmed it, when, with a note; who cancelled it, when and why. `refunded_on` is now the date the money actually went back, so it is empty while a refund awaits the provider | `public_id`; `(school_id, reference)`; `(school_id, external_reference)` (Phase 11.1); indexes `(school_id, refunded_on)`, `(school_id, status)` |
| `fee_checkouts` | An online checkout: provider, `FEE-` reference, student, amount, currency, chosen allocations (JSON), checkout URL, status (`initializing`, `pending`, `successful`, `failed`, `expired`, `review`), provider transaction id and status, the payment it became, last check, initiator | `public_id`; `reference`; `fee_payment_id`; `(provider, provider_transaction_id)`; index `(school_id, status)` |
| `suppliers` | Payees and vendors: name, contact person, phone, email, address, notes, status | `public_id`; `(school_id, name)`; `(id, school_id)` |
| `expense_categories` | Categories of spending | `(school_id, name)`; `(id, school_id)` |
| `expenses` | Money spent: reference, category, description, currency, amount, date, year, term, method, transaction reference, supplier or payee, notes, status (`pending`, `approved`, `rejected`, `void`), recorder, decider, decision date and note, who voided it, when and why | `public_id`; `(school_id, reference)`; `(id, school_id)`; indexes `(school_id, expense_date)`, `(school_id, status)` |

`fee_checkouts.fee_payment_id` is unique: a checkout can become at most one payment. With the row lock taken while
confirming, this is what makes repeated webhooks harmless.

## `2026_12_30_000003_create_inventory_tables`

| Table | Purpose | Unique keys and indexes |
|---|---|---|
| `inventory_categories` | Categories of books and supplies | `(school_id, name)`; `(id, school_id)` |
| `inventory_items` | Item: name, SKU, category, description, unit, purchase and selling price, `average_cost DECIMAL(14,4)`, `quantity_on_hand UNSIGNED`, minimum stock, reorder level, preferred supplier, status, image path, creator | `public_id`; `(school_id, sku)`; `(id, school_id)`; index `(school_id, status)` |
| `inventory_purchases` | A purchase: reference, supplier, date, supplier's invoice number, status (`draft`, `received`, `cancelled`), currency, total cost, notes, the expense recorded for it, who recorded and received it and when, cancellation (who, when, why) | `public_id`; `(school_id, reference)`; `(id, school_id)`; index `(school_id, purchase_date)` |
| `inventory_purchase_items` | Lines: item, quantity, unit cost, line total | `inventory_purchase_items_unique (inventory_purchase_id, inventory_item_id)` |
| `inventory_sales` | A sale: reference, student, date, currency, subtotal, discount, total, status (`completed`, `voided`), the sale invoice, the payment (`NULL` for a credit sale), notes, seller, who voided it, when and why | `public_id`; `(school_id, reference)`; `(id, school_id)`; `fee_invoice_id`; indexes on date and student |
| `inventory_sale_items` | Lines: item, quantity, unit price, **unit cost at the time** (4 dp), line total | `(inventory_sale_id, inventory_item_id)` |
| `inventory_stock_movements` | Append-only stock ledger: item, type (`purchase`, `sale`, `sale_void`, `damaged`, `lost`, `correction`, `returned`, `other`; an opening quantity is a `correction` with the reason "Opening stock"), quantity, quantities before and after, unit cost, average cost after, purchase or sale, reason, who, when | indexes `inventory_movements_item_index (school_id, inventory_item_id, occurred_at)`, `inventory_movements_type_index (school_id, type, occurred_at)` |
| `finance_attachments` | Supporting documents of an expense or a purchase, on the private school disk: title, path, original name, MIME type, size, who uploaded it | `public_id`; indexes on expense and purchase |

`inventory_sales.fee_invoice_id` is unique: each sale has exactly one invoice on the student's account.

`inventory_purchases.expense_id` is unique (Phase 11.1): an expense records at most one received purchase, so the same
spending cannot be linked twice.

`fee_refunds (school_id, external_reference)` is unique (Phase 11.1): a provider's refund can complete only one refund
record. Several refunds may have no reference yet (MySQL allows repeated NULLs in a unique index).

## Integrity rules kept by the services

The database enforces what it can (composite keys, unique numbers and keys, unsigned quantities, restrict on delete).
The services enforce the rest, inside transactions with row locks (`lockForUpdate`, always in id order to avoid
deadlocks):

- invoice balance = total − amount paid; an allocation never exceeds a balance; payments never exceed what is owed;
- `amount_paid`, invoice status and payment status are recomputed under lock when money moves;
- stock never goes below zero; each stock change writes its movement in the same transaction;
- confirmed payments, approved expenses, received purchases, completed sales and stock movements are never updated in
  place or deleted: they are reversed, refunded, voided or adjusted, with a reason and an audit entry.

## Rolling back

Each `down()` drops its own tables in reverse order. Rolling back removes the finance and inventory data of every
school, so it is for development and test databases only. The rollback and re-migration of all three migrations was
run on the test database (see [testing.md](testing.md)).

### Phase 11.1 migration

`2026_12_31_000001_add_refund_confirmation_and_purchase_expense_key` is additive:

- **Columns.** It adds the refund columns and indexes above, makes `fee_refunds.refunded_on` nullable, and adds the
  unique index on `inventory_purchases.expense_id`.
- **Existing refunds** become `channel = school`, `status = completed`. Before Phase 11.1 a refund could only be
  recorded with one of the school's own methods, and its effects were already applied.
- **Rollback** removes them. First it gives any refund without a date its recording date, so `refunded_on` can be
  required again; it keeps the rows.

Both directions were run on the test database.
