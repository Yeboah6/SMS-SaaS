# Limitations and deferred work

## Not verified against real providers

- No Paystack or Flutterwave sandbox transaction has been made and no real webhook has been received. Provider
  request and response formats follow the providers' public documentation and are exercised only with faked HTTP
  responses. See [provider-setup.md](provider-setup.md) for the sandbox test plan.
- Paystack's current webhook signature scheme (`Paystack-Signature: t=…,v1=…`) was implemented from Paystack's
  support documentation; the replay tolerance (300 s) is our choice because none is published. The Paystack
  developer documentation could not be fetched from the development machine, so field names should be re-checked
  during sandbox testing.
- Flutterwave documents both `mobilemoneyghana` and `ghanamobilemoney` as payment option names; `mobilemoneyghana` is
  used and must be confirmed in the sandbox.

## Not implemented

- Saved cards, recurring authorisations and automatic charging of renewals: renewals create an invoice and the school
  pays it through a hosted checkout. Automatic charging needs provider tokenisation and a separate consent flow.
- Bank transfer, USSD and other channels (only card and Mobile Money are offered).
- Revenue reporting (MRR/ARR, cohort and churn analytics); the dashboard shows payments collected this month only.
- Tax/VAT calculation on invoices (the issuer tax id is printed if configured; no tax lines are computed).
- Credit notes. Refunds are recorded against payments; invoices are not re-issued.
- Automatic entitlement changes after refunds or reversals (deliberately left to the billing team).
- Searching refunds by school, CSV exports and accounting-system integration.
- Branded PDF layouts (the built-in writer produces plain text documents).
- An "unsupported" refund state: a provider that cannot refund simply rejects the request (`failed`).
- Refunds whose provider response timed out and returned no provider reference stay `processing` until resolved in
  the provider dashboard; there is no automatic lookup by transaction for them yet.
- Other providers, SMS sending, storage provisioning, student/teacher/parent management, onboarding and mobile apps
  are outside Phase 7.
