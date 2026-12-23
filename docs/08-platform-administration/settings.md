# Platform settings

Stored in `system_settings` as dotted keys defined in `PlatformSettings::definitions()`; unknown keys are rejected, so nothing arbitrary can be stored.

| Section | Keys |
|---|---|
| General | platform name, description, support email and phone, logo, default timezone, default currency (GHS) |
| Regional | default country, default locale, supported currencies (the default currency must be in the list) |
| Notifications | school registration, school status and support alerts on/off, administrative notification email |
| Platform configuration | central domain, admin host, school suffix and reserved names are **read-only**: they come from `.env` (`PLATFORM_DOMAIN`, `SCHOOL_DOMAIN_SUFFIX`) because they also need DNS and certificates |

The logo accepts PNG, JPG or WebP up to 2 MB on the public disk. No payment-gateway or SMS-provider credentials are stored or shown; those arrive with Phases 7 and 13 and will use encrypted storage. The platform name and logo are shared with every page; default timezone, currency and locale are applied to schools created afterwards. Changes are audited with the keys changed, never the values.
