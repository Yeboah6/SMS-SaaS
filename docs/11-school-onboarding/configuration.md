# School configuration

Every configuration area is available both in the wizard and under **Settings** (`/school/settings`). Both use the
same services, so the same validation applies and the same audit events are recorded. Every page and write requires
`school.settings.manage`, holds data for the current school only, and is never shared across schools.

## School information and branding

- **School information.** Name, type, levels, ownership, country, region, district, town, address, phone, email and website. These are validated by `SchoolConfigurationService::informationRules()` and audited as `school.profile.updated`.
- **Profile.** Motto, description and postal address.
- **Colours.** Primary and secondary colours must be `#RRGGBB` and nothing else, which makes them safe to use as inline CSS. The primary colour is shared with the school's pages through `tenant.school.primaryColor` and is used for the workspace logo badge. Audited as `school.branding.updated`.
- **Logo.**
  - **Accepted files.** PNG, JPEG or WebP, at most 1 MB, and between 64 and 1000 px on each side.
  - **Storage.** Files are stored with a random name under `schools/{id}/logos/` on `SCHOOL_LOGO_DISK` (default `public`). The logo appears on the school's public sign-in page, so it is public branding by design. Set `SCHOOL_LOGO_DISK` to a private disk if logos must not be publicly reachable.
  - **Replacement.** Replacing or removing a logo deletes the old file after checking that it is inside the school's own folder. Audited as `school.branding.logo_updated` or `school.branding.logo_removed`.

## Academic years and terms

- **Fields.** A year has a name, a code (unique within the school), start and end dates, and between 1 and 12 terms. The school decides how many terms it has. Each term has a name, a code (unique within the year), a sequence number and dates.
- **Validation.**
  - The year ends after it starts and does not overlap another year of the same school.
  - Terms fall within the year, do not overlap and do not share codes or sequence numbers.
  - Database unique indexes back these checks up.
- **Statuses.** Years and terms are `planned`, `active` or `closed`.
  - Only one year and one term can be current.
  - A term can be current only within the current year.
  - Closing a year also closes its current term.
  - Closed years cannot be edited, and only planned terms can be removed.
- **Isolation.** Route model binding runs in the school context, so another school's year or term returns 404. A term id belonging to another school is never attached to this school's year.
- **Audit events:** `academic_year.created`, `academic_year.updated`, `academic_year.activated`, `academic_year.closed`, `academic_term.activated` and `academic_term.closed`.

## Grading systems

- **Structure.** A school can have several scales. Each has grades with a code, an inclusive percentage range, a remark, a description and a pass or fail flag.
- **Validation.** Done with exact decimals, not floats. The minimum must not exceed the maximum, ranges must lie between 0 and 100 with at most two decimals, codes must be unique and ranges must not overlap. A database `CHECK` and unique indexes back these up.
- **Default scale.** The first scale becomes the default, and exactly one scale can be the default (enforced by the database).
- **No automatic scale.** Nothing is created automatically. The form offers an **example** WAEC-style scale (A1–F9) that the school loads, edits and saves itself. It is a starting template, not a platform default.
- **Audit events:** `grading.system_created`, `grading.system_updated` and `grading.default_changed`.

## Attendance, finance and notification settings

These are stored in `school_settings` with typed values. Each save is audited as `school.settings.{category}_updated`
with the names of the changed fields, never their values.

| Category | Settings | Notes |
|---|---|---|
| Attendance | Tracking on/off, school days, opening/closing time, recording window, late-after time, statuses, absence notifications | Times must be in order; *Present* and *Absent* are always included. Used by attendance registers since Phase 10; absence notifications send absence alerts to parents. |
| Finance | Currency (GHS by default, saved to `schools.currency`), payment instructions, payment reference preference, invoice and receipt prefixes, number of digits, receipt footer and logo, financial year start month | Used by school fees since Phase 11 (invoice and receipt numbers, the payment reference, what students see). This is separate from the platform subscription and its billing. |
| Notifications | In-app, email and SMS on/off; channels for parents, attendance alerts and announcements; contact email and phone | Since Phase 13, SMS notifications are sent only when a text message provider is set up, and each text uses the school's SMS credits. SMS channels can be chosen only when SMS is switched on. |
