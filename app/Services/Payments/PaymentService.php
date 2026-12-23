<?php

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGateway;
use App\Enums\Payments\InvoiceStatus;
use App\Enums\Payments\PaymentAttemptStatus;
use App\Enums\Payments\PaymentStatus;
use App\Enums\Subscriptions\BillingActionStatus;
use App\Exceptions\Payments\GatewayException;
use App\Models\Payments\Invoice;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentAttempt;
use App\Models\Platform\School;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Payments\Gateways\CheckoutRequest;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Starts provider-hosted checkouts. The amount always comes from the invoice (and so from the Phase 6 billing action):
 * the browser only chooses a provider and, where offered, a method. No card or wallet data passes through here.
 *
 * Provider failover follows the attempt's state:
 * - provider unreachable before initialization, or initialization refused: the attempt fails, another may be started;
 * - checkout pending: the same provider and reference must be continued (or left to expire);
 * - outcome unknown: the provider is asked first; no new attempt until it answers;
 * - confirmed failed or expired: a new attempt (with any available provider) may be started.
 */
class PaymentService
{
    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly PaymentReferenceGenerator $references,
        private readonly PaymentVerificationService $verification,
        private readonly InvoiceService $invoices,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Providers and methods a school may use to pay this invoice.
     *
     * @return array<int, array{name: string, label: string, methods: array<int, string>, isDefault: bool}>
     */
    public function options(Invoice $invoice): array
    {
        $options = [];
        $first = true;

        foreach ($this->gateways->available($invoice->currency) as $gateway) {
            $options[] = ['name' => $gateway->name(), 'label' => $gateway->label(), 'methods' => $gateway->supportedMethods($invoice->currency), 'isDefault' => $first];
            $first = false;
        }

        return $options;
    }

    public function paymentsAvailable(string $currency): bool
    {
        return $this->gateways->available($currency) !== [];
    }

    /**
     * Starts (or continues) a hosted checkout for the invoice. Returns the attempt whose checkout_url the customer must
     * be sent to.
     */
    public function checkout(User $actor, Invoice $invoice, string $provider, ?string $method): PaymentAttempt
    {
        Gate::forUser($actor)->authorize('pay', $invoice);

        $lock = Cache::lock('payments:invoice:'.$invoice->getKey(), 60);

        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['payment' => 'A payment for this invoice is already being started. Wait a moment and try again.']);
        }

        try {
            return $this->checkoutLocked($actor, $invoice, $provider, $method);
        } finally {
            $lock->release();
        }
    }

    private function checkoutLocked(User $actor, Invoice $invoice, string $provider, ?string $method): PaymentAttempt
    {
        $invoice->refresh();
        $action = SubscriptionBillingAction::query()->forSchool($invoice->school_id)->findOrFail($invoice->subscription_billing_action_id);
        $this->assertPayable($invoice, $action);

        $payment = $this->paymentFor($invoice, $actor);

        if ($payment->status->isPaid()) {
            throw ValidationException::withMessages(['payment' => 'This invoice has already been paid.']);
        }

        if ($payment->needsReview()) {
            throw ValidationException::withMessages(['payment' => 'This payment is being reviewed by our billing team. Contact support before paying again.']);
        }

        // Ask the provider about any attempt that is still open before deciding what may happen next.
        $open = $payment->attempts()->whereIn('status', [PaymentAttemptStatus::Initializing->value, PaymentAttemptStatus::Pending->value, PaymentAttemptStatus::Unknown->value])->get();

        foreach ($open as $attempt) {
            $this->verification->verifyAttempt($attempt, 'checkout');
        }

        $payment->refresh();

        if ($payment->status->isPaid()) {
            throw ValidationException::withMessages(['payment' => 'This invoice has already been paid.']);
        }

        $stillOpen = $payment->attempts()->whereIn('status', [PaymentAttemptStatus::Initializing->value, PaymentAttemptStatus::Pending->value, PaymentAttemptStatus::Unknown->value])->get();

        foreach ($stillOpen as $attempt) {
            if ($attempt->status === PaymentAttemptStatus::Pending && $attempt->checkout_url !== null) {
                if ($attempt->provider === $provider) {
                    return $attempt;
                }

                throw ValidationException::withMessages(['provider' => 'A payment with '.$this->gateways->get($attempt->provider)->label().' is still in progress. Continue it, or wait until it expires before choosing another provider.']);
            }

            throw ValidationException::withMessages(['payment' => 'We are still confirming the result of your previous payment attempt with the provider. Try again in a few minutes.']);
        }

        $gateway = $this->availableGateway($provider, $invoice->currency, $method);

        $attempt = DB::transaction(function () use ($payment, $gateway, $method, $actor) {
            $payment = Payment::query()->forSchool($payment->school_id)->lockForUpdate()->findOrFail($payment->getKey());
            $number = (int) $payment->attempts()->max('attempt_number') + 1;

            $attempt = (new PaymentAttempt)->forceFill([
                'school_id' => $payment->school_id,
                'payment_id' => $payment->getKey(),
                'attempt_number' => $number,
                'provider' => $gateway->name(),
                'reference' => $this->references->attempt($payment, $number),
                'status' => PaymentAttemptStatus::Initializing,
                'method' => $method,
                'initiated_by' => $actor->getKey(),
                'started_at' => now(),
            ]);
            $attempt->save();

            $payment->forceFill(['status' => PaymentStatus::Pending, 'provider' => $gateway->name(), 'method' => $method, 'failed_at' => null])->save();

            return $attempt;
        });

        $school = School::query()->findOrFail($invoice->school_id);

        try {
            $session = $gateway->initialize(new CheckoutRequest(
                reference: $attempt->reference,
                amount: $invoice->money(),
                email: (string) ($actor->email ?: $school->email),
                customerName: $school->name,
                callbackUrl: url('/school/billing/payments/'.$payment->public_id.'/return'),
                description: $invoice->description,
                method: $method,
                metadata: [
                    'payment_reference' => $payment->reference,
                    'invoice_number' => $invoice->number,
                    'school_code' => (string) $school->code,
                    'purpose' => $invoice->purpose->value,
                ],
            ));
        } catch (GatewayException $e) {
            $this->recordInitializationFailure($payment, $attempt, $e);

            throw ValidationException::withMessages(['provider' => match ($e->kind) {
                GatewayException::UNAVAILABLE => $gateway->label().' could not be reached. Try again, or choose another payment provider.',
                GatewayException::UNCERTAIN => $gateway->label().' did not answer in time. We will check with them before you can try again.',
                GatewayException::NOT_CONFIGURED => 'This payment provider is not available.',
                default => $gateway->label().' could not start the payment: '.$e->getMessage(),
            }]);
        }

        DB::transaction(function () use ($payment, $attempt, $session, $invoice) {
            $attempt->forceFill([
                'status' => PaymentAttemptStatus::Pending,
                'checkout_url' => $session->checkoutUrl,
                'provider_transaction_id' => $session->providerTransactionId,
            ])->save();
            $payment->forceFill(['provider_reference' => $attempt->reference, 'checkout_url' => $session->checkoutUrl])->save();
            $this->invoices->markPending($invoice);
        });

        $this->audit->record('subscription.payment_initiated', $payment, [
            'payment' => $payment->reference, 'attempt' => $attempt->reference, 'provider' => $attempt->provider, 'method' => $method,
            'amount' => $payment->amount, 'currency' => $payment->currency, 'invoice' => $invoice->number,
        ], $school, $actor);

        return $attempt->refresh();
    }

    /** The payment obligation for an invoice: exactly one per invoice. */
    public function paymentFor(Invoice $invoice, ?User $actor = null): Payment
    {
        $existing = Payment::query()->forSchool($invoice->school_id)->where('invoice_id', $invoice->getKey())->first();

        if ($existing !== null) {
            return $existing;
        }

        $payment = (new Payment)->forceFill([
            'reference' => $this->references->payment(),
            'school_id' => $invoice->school_id,
            'school_subscription_id' => $invoice->school_subscription_id,
            'subscription_billing_action_id' => $invoice->subscription_billing_action_id,
            'invoice_id' => $invoice->getKey(),
            'purpose' => $invoice->purpose,
            'description' => $invoice->description,
            'currency' => $invoice->currency,
            'amount' => $invoice->amount,
            'refunded_amount' => '0.00',
            'status' => PaymentStatus::Pending,
            'initiated_by' => $actor?->getKey(),
        ]);
        $payment->save();

        return $payment;
    }

    private function assertPayable(Invoice $invoice, SubscriptionBillingAction $action): void
    {
        if ($invoice->status === InvoiceStatus::Paid || $action->status === BillingActionStatus::Paid) {
            throw ValidationException::withMessages(['payment' => 'This invoice has already been paid.']);
        }

        if (! $invoice->status->isPayable() || $action->status !== BillingActionStatus::Pending) {
            throw ValidationException::withMessages(['payment' => 'This invoice can no longer be paid.']);
        }

        if ($action->expires_at !== null && $action->expires_at->isPast()) {
            throw ValidationException::withMessages(['payment' => 'This quote has expired. Request the change again to get a new quote.']);
        }

        if (! $invoice->money()->isPositive() || ! $invoice->money()->equals($action->money())) {
            throw ValidationException::withMessages(['payment' => 'This invoice cannot be paid online. Contact support.']);
        }
    }

    private function availableGateway(string $provider, string $currency, ?string $method): PaymentGateway
    {
        $available = $this->gateways->available($currency);

        if (! isset($available[$provider])) {
            throw ValidationException::withMessages(['provider' => 'This payment provider is not available.']);
        }

        $gateway = $available[$provider];

        if ($method !== null && ! in_array($method, $gateway->supportedMethods($currency), true)) {
            throw ValidationException::withMessages(['method' => 'This payment method is not available with '.$gateway->label().'.']);
        }

        return $gateway;
    }

    private function recordInitializationFailure(Payment $payment, PaymentAttempt $attempt, GatewayException $e): void
    {
        DB::transaction(function () use ($payment, $attempt, $e) {
            if ($e->kind === GatewayException::UNCERTAIN) {
                // The provider may have created the transaction: keep the attempt open until it is verified.
                $attempt->forceFill(['status' => PaymentAttemptStatus::Unknown, 'failure_reason' => $e->getMessage()])->save();

                return;
            }

            $attempt->forceFill(['status' => PaymentAttemptStatus::Failed, 'failure_reason' => $e->getMessage(), 'completed_at' => now()])->save();

            $open = $payment->attempts()->whereKeyNot($attempt->getKey())
                ->whereIn('status', [PaymentAttemptStatus::Initializing->value, PaymentAttemptStatus::Pending->value, PaymentAttemptStatus::Unknown->value])->exists();

            if (! $open) {
                $payment->forceFill(['status' => PaymentStatus::Failed, 'failed_at' => now()])->save();
            }
        });

        Log::warning('payments.initialization_failed', ['attempt' => $attempt->reference, 'provider' => $attempt->provider, 'kind' => $e->kind]);
    }
}
