# Entitlement engine

The backend is the only source of truth for what a school may use. The browser receives entitlements for display only; hiding a button is never the protection.

## API

| Call | Returns / does |
|---|---|
| `EntitlementService::current()` | `SchoolEntitlements` for the school in the current tenant context |
| `EntitlementService::for($school)` | Same for an explicit school; refused (tenant violation) when called inside another school's context |
| `EntitlementService::hasFeature($school, Feature::X)` | bool |
| `EntitlementService::authorize($school, ?feature)` | Throws `FeatureNotEntitledException` (HTTP 403) unless the subscription currently grants access (and has the feature) |
| `CapacityService::assertCanEnrol($school, $n)` | Throws `CapacityExceededException` (HTTP 403) when the enrolment would exceed capacity |
| Route middleware `entitled` / `entitled:<feature>` | For school routes of later modules, e.g. `->middleware('entitled:analytics.advanced')` |
| Gate `feature` | `Gate::allows('feature', 'api.access')` for the current school |

`SchoolEntitlements` exposes `grantsAccess`, `features`, `hasFeature()`, `studentCapacity()` (null = custom/unknown), `baseStudentCapacity`, `additionalStudentPlaces`, `smsAllowancePerTerm`, `storageQuotaMb()` (plan + storage add-ons), `isTrial()`, `isInGrace()` and the relevant dates.

## Rules

- Access is granted in `trial` (until `trial_ends_at`), `active` and `past_due` (until `current_period_end`) and `grace_period` (until `grace_ends_at`). The time is checked on every call, so access stops on time even if the scheduled job is late. `pending_payment`, `expired`, `cancelled` and `suspended` grant nothing.
- Features come from the subscription's plan snapshot; a plan edit does not change a running period.
- Checks are by feature key (`Feature` enum or string), never by plan name or code.
- Everything is resolved for the tenant in `SchoolContext`; one school's entitlements cannot be read from another school's request.

## What later modules must do

1. Protect paid areas with `entitled:<feature>` (route) or `EntitlementService::authorize()` (service). Re-check in services, not only routes.
2. Call `CapacityService::assertCanEnrol()` inside the same transaction that activates an enrolment, and bind a real `ActiveEnrolmentCounter`.
3. Consume SMS through `SmsWalletService::consume()`.
4. Never delete or deactivate data because a subscription ended; restrict access instead.

Phase 6 itself does not block existing Phase 1–5 screens on subscription status: there are no paid school modules yet. Wiring `entitled` onto school module routes is part of each later module.
