# Architecture

## Tables (migrations `2026_12_24_000001`, `2026_12_24_000002`)

Both migrations are additive and have full `down()` methods. Foreign keys use `restrict` or `nullOnDelete`; no
cascading deletes were added.

| Table / column | Purpose |
|---|---|
| `users.phone` | Phone number of a self-registered administrator |
| `school_profiles.category`, `education_levels` (json), `postal_address`, `primary_color`, `secondary_color` | School type, levels and branding |
| `academic_years.code` (unique per school), `academic_terms.code` (unique per year) | Codes for the calendar |
| `school_registrations` | Pending public registrations. The payload is encrypted; the email token and password are stored only as hashes. Nothing here is a tenant record. |
| `school_onboardings` | One row per school (unique `school_id`): status, source, step progress (json), selected plan, timestamps |
| `grading_systems` | Grading scales of a school. A virtual `default_school_id` column with a unique index allows only one default per school. |
| `grading_bands` | Grades of a scale. A composite foreign key `(grading_system_id, school_id)` stops a band from pointing at another school's scale. A MySQL `CHECK` keeps `0 ≤ min ≤ max ≤ 100`. |

School settings (attendance, finance, notifications) use the existing `school_settings` key/value table. The
finance currency is the existing `schools.currency` column.

## Services

| Service | Responsibility |
|---|---|
| `Platform\SchoolRegistrationService` | The single way to create a school. `create()` is the platform path; `registerFromPublic()` is the self-registration path. Both call the private `provision()`, which sets up the school, domain, roles, profile, founder membership and onboarding record in one transaction. `inviteAdministrator()` uses the existing invitation workflow. |
| `Onboarding\PublicRegistrationService` | Step validation, duplicate-school checks, the pending registration, the email link and confirmation |
| `Onboarding\SchoolOnboardingService` | Step state, requirement checks, plan choice through `SubscriptionService`, completion, the platform summary, reminders and abandonment |
| `Onboarding\SchoolDomainService` | Subdomain format, reserved names, availability, suggestions, URLs, and changing the primary subdomain |
| `Configuration\SchoolConfigurationService` | School information, profile and branding, logo storage, and attendance, finance and notification settings |
| `Academic\AcademicCalendarService` | Academic years and terms: validation, activation and closing |
| `Academic\GradingService` | Grading systems and bands, and the default scale |

The onboarding service records progress and checks requirements. The real work is done by the configuration,
calendar, grading, domain and subscription services, and those are the same services the settings pages use.

## HTTP

| Area | Routes | Guard |
|---|---|---|
| Public registration (central hosts only) | `GET/POST /register`, `POST /register/steps/{step}`, `GET /register/subdomain`, `GET /register/sent`, `GET/POST /register/confirm/{token}`, `GET /register/welcome` | `tenant.platform`; throttled; `welcome` needs auth |
| Wizard (school host) | `/school/onboarding`, `/school/onboarding/{step}` (GET, PUT), `/school/onboarding/{step}/skip`, `/school/onboarding/plan`, `/school/onboarding/complete` | `tenant.school` + membership + `can:school.settings.manage` |
| School settings | `/school/settings`, `/profile`, `/branding` (+ `/logo`), `/domain`, `/academic-years/*`, `/academic-terms/{term}/*`, `/grading/*`, `/{attendance,finance,notifications}` | Same as the wizard |
| Platform | `POST /platform/schools/{school}/onboarding/invitation`, `POST /platform/schools/{school}/onboarding/reminder` | `tenant.platform` + `can:platform.schools.manage` + `SchoolPolicy::assistOnboarding` |

`DashboardController` (`/school`) sends people who hold `school.settings.manage` to the wizard while set-up is
unfinished. Members without that permission see the dashboard as before. Schools created before Phase 8 have no
onboarding record, so the redirect never applies to them.

## Pages (Inertia/React)

- **Public registration:** `register/index` (a five-part client wizard backed by the step endpoints), plus `register/sent`, `register/confirm` and `register/welcome`.
- **Wizard:** `school/onboarding/step`.
- **School settings:** `school/settings/index`, `profile`, `branding`, `domain` and `preferences`, plus `academic-years/{index,create,show,edit}` and `grading/{index,create,show,edit}`.
- **Platform:** the `platform/schools/create` form has new sections. The `index` page has onboarding and subscription filters and columns. The `show` page has a new Onboarding tab.

The forms are shared under `resources/js/components/school-settings/` and `components/forms/fields.jsx`, so the wizard
and the settings pages render the same fields.
