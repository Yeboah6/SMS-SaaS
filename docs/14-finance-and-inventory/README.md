# Financial management and inventory (Phase 11 and 11.1)

The school's own money and store: fee categories and fee structures, student invoices and accounts, payments at the
counter and online, refunds and reversals, discounts and scholarships, expenses and suppliers, finance reports and a
finance dashboard; and an inventory of books and supplies the school buys and sells to students.

This is **school finance**, not SaaS billing. KEKStudios' subscription billing (Phase 6 and 7: `invoices`,
`payments`, `receipts`, `payment_attempts`, subscriptions, SMS wallets) is untouched by anything here. A parent paying
school fees never activates, renews or changes a subscription, a platform invoice or an SMS wallet. The two share only
the provider adapters (Paystack, Flutterwave) and the webhook endpoint; see
[modules.md § Online fee payments](modules.md#online-fee-payments).

Everything runs inside the existing platform. Tenancy (`SchoolContext`, `BelongsToSchool`), authorization (Spatie
permissions with teams), auditing (`AuditLogger`), school settings (`SchoolConfigurationService`), numbering
(`SequenceGenerator`), files (`SchoolStorage`), PDFs (`SimplePdf`), money (`App\Support\Money`), students and
enrolments (Phase 9), and academic years, terms and classes (Phase 8 and 10) are reused, not rebuilt.

Phase 11.1 made two corrections. First, discounts, scholarship awards and expenses are now always approved by
someone other than the person who asked for them or changed them, whatever their role. Second, refunds through the
payment provider wait for confirmation with the provider's refund reference before they count. It also reviewed how
stock purchases and their expenses are counted. See
[security-and-permissions.md](security-and-permissions.md#independent-approval-phase-111) and
[modules.md](modules.md#payments-reversals-and-refunds).

> **Verification status.** Pest feature tests cover the behaviour described here (see [testing.md](testing.md)). The
> provider APIs are **faked** in those tests (`Http::fake`): no Paystack or Flutterwave sandbox transaction was made
> and no real webhook was delivered. The React pages pass ESLint and Prettier and the production build succeeds. No
> browser was available, so no page was clicked through in a real browser; the Inertia tests check that each page is
> rendered with the right component and data, not that its JavaScript runs.

| Document | Contents |
|---|---|
| [modules.md](modules.md) | Each module: what it does, its rules, the balance rules and the costing method, controllers, services, routes and pages |
| [database.md](database.md) | The three Phase 11 migrations and the additive Phase 11.1 one: tables, keys, unique indexes and integrity rules |
| [security-and-permissions.md](security-and-permissions.md) | New permissions, role defaults, independent approval, provider refunds, tenant isolation, audit events |
| [testing.md](testing.md) | Test files, what they cover, and what was not verified |

## Navigation

Each link appears only to holders of its permission (the routes and services check again):

- **School finance:** Finance dashboard (`finance.view`), Student accounts (`finance.invoices.view`), Invoices
  (`finance.invoices.view`), Payments (`finance.payments.view`), Fee structures (`finance.fee_structures.view`),
  Discounts (`finance.discounts.manage`), Scholarships (`finance.scholarships.manage`), Expenses
  (`finance.expenses.view`), Finance reports (`finance.reports.view`), Finance settings (`finance.manage`).
- **Inventory:** Items and stock (`inventory.view`), Sales (`inventory.sales.view`), Purchases, Stock movements and
  Suppliers (`inventory.view`), Inventory reports (`inventory.reports.view`).

The platform subscription pages (Phase 6 and 7) keep their own section and are not part of school finance.

## Commands

| Command | Purpose |
|---|---|
| `php artisan school-fees:settlement {school} {provider} {code?} {--unlink}` | Platform team: link (or unlink) the provider subaccount that receives a school's online fee payments. Without one, online fee payment is not offered. |
| `php artisan school-fees:process {--limit=200}` | Re-verify open online fee checkouts with the provider. Scheduled every 15 minutes in `routes/console.php`. |

## Lazy defaults

Nothing is seeded into existing schools by the migrations. The first time a school uses finance, the usual counter
payment methods (cash, mobile money, bank transfer, cheque) are created; the first time it opens inventory, the
default categories (exercise books, notebooks, textbooks, stationery, other) are created. A school can rename them or
add its own.

## Out of scope

Phase 11 adds none of the following: a library (nothing is lent, borrowed or returned), a parent or student portal
(parents cannot start an online payment themselves yet: staff start the checkout and open the provider's payment
page for the payer), payroll, general ledger or
double-entry accounting, tax, multi-currency invoices (a school bills in its configured currency), automatic
reminders by SMS or email, or bank-statement import. See [modules.md § Limitations](modules.md#limitations).
