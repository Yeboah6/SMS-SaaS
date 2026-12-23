# Public registration

`/register` is served on the central platform hosts only (it returns 404 on a school host). It collects five parts:
school, administrator, plan, address and review. The browser sends each part to `POST /register/steps/{step}`, where
the server validates it and stores it in the session draft, so a refreshed page resumes where it left off. The
password is never kept in the draft. The final `POST /register` validates everything again from scratch.

## What is collected

- **School.** Name, type (Basic, Kindergarten, Primary, JHS, SHS, Technical/Vocational, Other), one or more education levels, ownership (public, private, faith-based, international), country, region (one of Ghana's 16 regions when the country is GH), district, town/city, address, phone, email and optional website.
- **Administrator.** First and last name, phone, role (Proprietor or Headteacher; these roles hold every school permission, including subscription management), email, and password with confirmation (`Password::defaults()`).
- **Plan.** A plan with the free trial, a paid subscription with a billing frequency (offered only when the platform has set a price), or "Talk to us" for Enterprise. See [subscription-and-payment.md](subscription-and-payment.md).
- **Address.** The subdomain, with a live availability check and a suggestion when the name is taken.

The browser never supplies a school id, role id, price, amount or status, and any such fields are ignored. The role
is one of two fixed names, and the price comes from the Phase 6 price list.

## Email confirmation: nothing exists until the link is opened

1. `POST /register` stores a `school_registrations` row. The payload is encrypted, the password is a bcrypt hash and the link token is a SHA-256 hash; the plain token exists only in the email. It then emails a link valid for `ONBOARDING_LINK_TTL_HOURS` (48).
2. **No user, school, domain or subscription is created at this point.**
3. Opening the link shows what is being confirmed. Pressing *Confirm* (`POST /register/confirm/{token}`) locks the row and re-checks duplicates. It then:
   - creates the account, marked as email-verified because the link proves control of the inbox;
   - creates the school through `SchoolRegistrationService::registerFromPublic()` and applies the plan choice;
   - marks the registration `completed` and erases the password hash;
   - signs the person in and shows the welcome page with the school's address.
4. Using the link again returns the same school to the same signed-in person and never creates a second school.

A signed-in person whose email address is already verified skips the email step, because their address is already
proven. Their school is created at once.

## Existing accounts: no disclosure, no takeover

- The registration form responds identically whether or not an account uses the email address. The difference appears only in the email, which only the owner of the inbox can read.
- When the address belongs to an existing account, confirmation requires being **signed in as that account**. The confirmation page asks the person to sign in and brings them back afterwards. The password typed on the form is discarded; the account keeps its own.
- No membership is granted to anyone except the confirmed founder of the new school.

## Duplicates, retries and limits

- **Duplicate schools.** Registration is refused when a school with the same official email address, or the same name in the same town (case-insensitive), already exists. The message points to the existing school's administrator or to support.
- **Repeated submissions.** Submitting the same school again cancels the earlier pending registration. Each email address keeps at most `ONBOARDING_MAX_PENDING_PER_EMAIL` (3) pending registrations.
- **Rate limits.**
  - `school-registration`: 10 an hour per IP and 3 an hour per email address.
  - `registration-steps`: 60 a minute per IP, for step checks and subdomain checks.
  - Confirmation: 10 a minute.
- **CSRF.** The routes are in the `web` group, so the normal CSRF protection applies.
- **Expiry.** Unconfirmed registrations expire. `onboarding:process` marks them `expired` and erases their password hash.

## After registration

The welcome page links to `https://<subdomain>.<suffix>/school/onboarding`. Sessions are per host (`SESSION_DOMAIN`
is empty), so the administrator signs in again on the school's address. The wizard opens at the first unfinished step,
usually *Plan* or *Academic year*.
