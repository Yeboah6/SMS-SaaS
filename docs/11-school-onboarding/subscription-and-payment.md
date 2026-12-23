# Subscription and payment boundaries

Onboarding contains no subscription or payment logic of its own. Every plan choice goes through the Phase 6 engine, and
every payment through Phase 7.

| Choice | What happens | Where |
|---|---|---|
| Free trial | `SubscriptionService::startTrial()` creates a `trial` subscription for `subscriptions.trial.days` | Phase 6 |
| Paid | `SubscriptionService::subscribe()` creates a `pending_payment` subscription and a billing action. The invoice is issued by `BillingActionObserver` with the **configured price**. The plan becomes active only when the provider confirms the payment through Phase 7 verification. | Phase 6 + 7 |
| Enterprise ("Talk to us") | Nothing is subscribed. The request is recorded on the onboarding row and the platform team is notified, then arranges custom terms from the school page. | Platform |

## Rules

- **No invented prices.** The paid option is offered only when `PriceResolver` returns a price for the plan and frequency. All plan prices are currently unset, so in practice only the trial and Enterprise are available.
- **No browser-supplied prices.** The browser sends a plan code, an option and a frequency. Amounts come from the price list.
- **Enterprise is never self-service.** `SubscriptionService` already refuses custom plans in a school context, and onboarding asks for "Talk to us" instead.
- **One trial per school.** The Phase 6 rule allows a trial only for a school with no subscription history.
- **One trial per founder.** For self-registered schools, onboarding adds one more rule: the person who registered the school must not already have trialled another school they registered. This is checked at registration and again when the trial starts.
- **Retries never duplicate.** Choosing the same paid plan and frequency again reuses the open `NewSubscription` or `Reactivation` billing action instead of creating another invoice. A link confirmed twice never starts two subscriptions.
- **Failures are kept, not hidden.** If the plan chosen at registration cannot be applied at confirmation (for example, the price was withdrawn or a trial was already used), the school is still created. The reason is stored on the plan step, the step stays open, and the welcome page and the wizard explain what to do.
- **Activation is separate.** Completing onboarding never activates, extends or changes a subscription. Entitlements and the Phase 6 subscription states apply exactly as before.
- **Paying from the wizard.** The plan step links to the existing billing pages (`/school/billing/invoices/{invoice}`). Checkout is provider-hosted (Paystack or Flutterwave), as in Phase 7. No card or Mobile Money details pass through the application.
