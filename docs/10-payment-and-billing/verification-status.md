# Verification status

Kept deliberately explicit, so nobody mistakes faked tests for a working live integration.

| Kind of evidence | Status |
|---|---|
| Automated tests of our logic (Pest, `tests/Feature/Payments`, 37 tests) | **Done.** Checkout, verification, fulfilment per purpose (subscription, upgrade, SMS top-up), failover, webhooks, refunds, reconciliation, documents, permissions, tenant isolation, secrets. |
| Mocked provider tests (`Http::fake` with responses shaped like the documented Paystack and Flutterwave APIs) | **Done**, inside the tests above. They prove we send and read the documented fields; they do not prove the providers answer that way today. |
| Actual sandbox transactions (Paystack or Flutterwave test mode) | **Not done.** No test credentials were available. |
| Actual webhook deliveries from a provider | **Not done.** Needs credentials and a public HTTPS URL. Signature checks are tested only against signatures we computed ourselves. |
| Live (production) payments | **Not done and not attempted.** Live keys are refused outside production. |
| Manual HTTP checks against the local server | `POST /webhooks/payments/paystack` without credentials configured answers 503 (no CSRF/session error, confirming the route is outside the web group); unknown provider 404; `/platform/billing` redirects guests to login. |
| Browser walkthrough of the new screens | **Not done** in this environment (no browser available to the agent; the `*.platform.test` hosts do not resolve locally). The pages are covered by Inertia response tests, TypeScript checks and the production build. |

## Assumptions to confirm in the sandbox

- Paystack: `POST /transaction/initialize` returns `data.authorization_url`; `GET /transaction/verify/{reference}`
  returns `data.status`, `amount` (pesewas), `currency`, `channel`, `paid_at`, `metadata`; `POST /refund` and
  `GET /refund/{id}` return `data.id` and `data.status` (`pending`, `processing`, `processed`, `failed`); refund
  webhooks carry `data.transaction_reference` and the refund `data.id`.
- Paystack webhook signing: `Paystack-Signature: t=…,v1=<key id>:<hex>`, HMAC-SHA512 over `"{t}.{body}"` with the
  `whsec_` secret (from Paystack's support article on webhook signing secrets); replay tolerance chosen as 300 s.
- Flutterwave: `POST /v3/payments` returns `data.link`; verification by id and by `tx_ref`; `payment_options`
  value `mobilemoneyghana`; refunds via `POST /v3/transactions/{id}/refund`, status via `GET /v3/refunds/{id}`;
  webhook `verif-hash` header.

Record sandbox results here (date, provider, scenario, outcome) when the test plan in
[provider-setup.md](provider-setup.md) is carried out.
