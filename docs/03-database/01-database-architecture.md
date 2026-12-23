# 01 — Database architecture

## Engine

MySQL 8 (InnoDB, `utf8mb4` / `utf8mb4_unicode_ci`). Application database: **`sms_saas`**. Tests use a separate database, **`sms_saas_testing`**
(the test base class refuses to run against any MySQL database whose name does not end in `_testing`).

## Shared-schema multi-tenancy

One database and one schema serve every school. School-owned rows carry `school_id`. The tenancy engine (resolving the school from the
subdomain and scoping queries) is **not** part of Phase 2; the schema is shaped so it can be added without restructuring.

## Ownership levels

| Level | Meaning | Rule | Count |
|---|---|---|---|
| **Platform-owned (P)** | KEKStudios' own data: plans, SaaS invoices and payments, gateway records, platform audit, support | May reference `schools.id` but is never visible to a school's own data model. | 33 |
| **School-owned (S)** | Data belonging to one school: people, classes, attendance, fees, results, inventory | Has a non-null `school_id`; all access is filtered by school. | 86 |
| **Global (G)** | Shared across schools: user accounts, permissions, system settings | No `school_id`, except package pivots that carry a team key. | 11 |

## Ownership rules

1. **Platform billing and school fees never mix.** `invoices`, `payments`, `refunds` (platform) and `fee_invoices`, `fee_payments`, `payment_receipts` (school) are separate tables with no foreign keys between them.
2. A person's login (`users`) is global. Their relationship to a school is a row in `school_memberships` (designed), so one account can belong to several schools.
3. **Tenant integrity.** A school-owned child row must not point at another school's parent. Where it matters, the parent exposes a `UNIQUE (id, school_id)` and the child uses a composite foreign key (implemented for `academic_terms`; the same pattern applies to future tables).
4. **History is protected.** Financial, academic and audit tables use `RESTRICT`, never `CASCADE`, towards schools and parents. Schools are soft-deleted; their academic history stays.
5. Public identifiers (`public_id`, ULID) are used on externally exposed records; sequential ids stay internal.
6. Money uses `DECIMAL(14,2)` with a `currency` column; `GHS` is a default of `schools.currency`, not a hard-coded value.
7. There are **no library tables**. Books are inventory and sales only.

## Current state

Six tables were added in Phase 2, one column in Phase 3, and nine tables plus three `users` columns in Phase 4 (`schools`, `school_domains`, `school_profiles`, `school_settings`, `academic_years`, `academic_terms`).
The rest of the 130-table design is documented in [03](03-table-inventory.md) and [05](05-data-dictionary.md) and is **not** in MySQL.
