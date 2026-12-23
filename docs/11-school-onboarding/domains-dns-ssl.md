# Domains, DNS and TLS

## School subdomains

Each school is served on `<label>.<SCHOOL_DOMAIN_SUFFIX>`, for example `goldenstar.platform.test`.
`TenantResolver` looks up the request host in `school_domains`. The host resolves only when the domain row is active
and the school is `onboarding` or `active`.

`SchoolDomainService` applies the following rules everywhere: on the public form, in the wizard, in school settings
and in the platform form.

- **Format.** 3–63 characters of lowercase letters, digits and single hyphens. The label cannot start or end with a hyphen, and cannot contain `--`.
- **Reserved names.** Names in `config('tenancy.reserved_subdomains')` (such as `admin`, `www`, `api`, `billing`, `support` and `sms`) and every central host are refused.
- **Uniqueness.** A label is unavailable if **any** domain row belongs to another school, including that school's *previous* addresses. The unique index on `school_domains.domain` is the final guard; a race becomes a validation error.
- **Suggestions.** When a label is taken, the service offers `label-2`, `label-3`, and so on. If a label is taken between filling in the form and confirming it, the school receives the suggested free label and can change it later.

## Changing the address

Changing the address (`PUT /school/settings/domain` or the wizard's address step) requires `school.settings.manage`
and is limited to 10 changes an hour. In one transaction:

1. The current primary subdomain stops being primary and is **deactivated, but kept**, so no other school can claim it and links to it stop working instead of reaching someone else.
2. The new subdomain is created, or a previous one of the same school is reactivated, as primary.
3. The change is audited as `school.domain.changed` with the old and new hosts.

The response sends the browser to the new address. Sessions are per host, so the person signs in again there. Custom
domains (a Phase 3 domain type) are never changed by this flow.

## Local development (no DNS needed)

- `*.localhost` resolves to `127.0.0.1` in current browsers without any configuration. Set `PLATFORM_DOMAIN=localhost` and `SCHOOL_DOMAIN_SUFFIX=localhost`, then open `http://goldenstar.localhost:8000`.
- Alternatively keep `platform.test` and add hosts-file entries, one for each school subdomain: `127.0.0.1 admin.platform.test platform.test goldenstar.platform.test`.
- URLs in emails and redirects take their scheme and port from `APP_URL`, so `http://...:8000` works locally.
- `MAIL_MAILER=log` writes registration links to `storage/logs/laravel.log` instead of sending them.

## Production (not done in this phase)

None of the following has been provisioned or tested. It is an operations task for the deployment phase.

| Item | What is needed |
|---|---|
| Wildcard DNS | A `*.<suffix>` A/AAAA (or CNAME) record pointing to the load balancer, plus records for the apex and `admin.` |
| Wildcard TLS | A certificate for `*.<suffix>` and the apex. Let's Encrypt issues wildcards only through DNS-01 validation, so the DNS provider needs API access. |
| Proxy | The reverse proxy must forward every `*.<suffix>` host to the app and pass the original `Host`. `TRUSTED_PROXIES` must list the proxy; `X-Forwarded-Host` is never trusted. |
| Environment | `APP_URL=https://admin.<domain>`, `PLATFORM_DOMAIN`, `SCHOOL_DOMAIN_SUFFIX`, `SESSION_SECURE_COOKIE=true` |
| Mail | A real mail transport (SMTP or an API driver) with SPF, DKIM and DMARC for the sending domain. Without it, no registration, invitation or reminder email is delivered. |
