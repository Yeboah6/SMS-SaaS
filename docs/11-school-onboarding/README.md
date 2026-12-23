# School onboarding and configuration (Phase 8)

How a school comes onto the platform and gets ready to use it. There are two ways in, and both end in the same
place:

- **Self-registration.** A school registers itself at `https://<platform domain>/register`.
- **Platform-created.** A platform administrator creates the school and invites its first administrator.

Both paths create the school through `SchoolRegistrationService`, start subscriptions through the Phase 6
`SubscriptionService`, and take payment only through the Phase 7 payment flow. Afterwards the school's administrator
works through an eleven-step set-up wizard on the school's own address.

> **Verification status.** The automated Pest tests cover the behaviour described here, and the React pages type-check and build. No browser was available in development, so no page was clicked through in a real
> browser. No email was delivered: the mail driver is `log` in development and `array` in tests. Wildcard DNS and
> TLS for school subdomains have not been set up anywhere. See [testing.md](testing.md).

| Document | Contents |
|---|---|
| [architecture.md](architecture.md) | Tables, services, controllers, routes and pages, and how they connect to earlier phases |
| [lifecycle-and-states.md](lifecycle-and-states.md) | Onboarding, registration, school and subscription states, and how they relate |
| [public-registration.md](public-registration.md) | The public form, email confirmation, existing accounts, duplicates and rate limits |
| [platform-workflow.md](platform-workflow.md) | Creating a school, inviting its administrator, monitoring and helping with set-up |
| [subscription-and-payment.md](subscription-and-payment.md) | Trials, paid plans, Enterprise, retries and what onboarding never does |
| [domains-dns-ssl.md](domains-dns-ssl.md) | Subdomains, reserved names, changing the address, local development, production DNS and TLS |
| [configuration.md](configuration.md) | Profile, branding, academic calendar, grading, attendance, finance and notification settings |
| [security-and-isolation.md](security-and-isolation.md) | Tenant isolation, permissions, secrets, audit events and notifications |
| [environment.md](environment.md) | Configuration values and the scheduled job |
| [testing.md](testing.md) | Test suites, what they cover, and what was not verified |

## Out of scope

Phase 8 adds none of the following: students, parents, staff, classes, subjects, timetables, attendance
recording, exams, fee collection, expenses, books or portals. It also sends no SMS (the SMS setting is a stored
preference only) and adds no storage add-ons or analytics. Those belong to later phases.
