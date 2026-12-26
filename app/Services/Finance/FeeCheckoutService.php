<?php

namespace App\Services\Finance;

use App\Enums\Finance\FeeCheckoutStatus;
use App\Enums\Finance\FeePaymentSource;
use App\Enums\Payments\PaymentStatus;
use App\Enums\Permission;
use App\Exceptions\Payments\GatewayException;
use App\Models\Finance\FeeCheckout;
use App\Models\Finance\FeeInvoice;
use App\Models\People\Guardian;
use App\Models\People\Student;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Payments\Gateways\CheckoutRequest;
use App\Services\Payments\Gateways\GatewayTransaction;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Online school-fee payments through the platform's Paystack or Flutterwave integration. Only the provider layer is
 * shared with SaaS billing (checkout, server-side verification, webhook signatures and de-duplication): a fee checkout
 * has its own table and FEE- references, its money is routed to the school's own provider subaccount, and a confirmed
 * checkout becomes a fee payment for the student's invoices — it never touches subscriptions, SaaS invoices or the
 * SMS wallet. A checkout is available only when the platform has linked a subaccount for that provider to the school.
 * Confirmation happens once: the checkout row is locked and fee_payment_id is set in the same transaction, so return
 * visits, status checks and duplicate webhooks cannot record the money twice.
 */
class FeeCheckoutService
{
    use AuthorizesActions;

    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly FinanceSettings $settings,
        private readonly PaymentMethodService $methods,
        private readonly FeePaymentService $payments,
        private readonly SchoolContext $context,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Providers this school can take fees through right now (configured and enabled by the platform, supporting the
     * currency, with a subaccount linked for the school).
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function providers(): array
    {
        $currency = $this->settings->currency();

        return collect(FinanceSettings::PROVIDERS)
            ->filter(fn (string $name) => $this->gateways->isAvailable($name, $currency) && $this->settings->subaccount($name) !== null)
            ->map(fn (string $name) => ['value' => $name, 'label' => $this->gateways->get($name)->label()])
            ->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'student_id' => ['required', 'string'],
            'provider' => ['required', 'string'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*.invoice_id' => ['required', 'string', 'distinct'],
            'allocations.*.amount' => ['required', 'string', FeeSetupService::AMOUNT],
        ];
    }

    /**
     * Starts a provider-hosted checkout for chosen invoices. The payer's email goes to the provider only; no card or
     * wallet details ever reach the application.
     *
     * @param  array<string, mixed>  $data
     */
    public function start(User $actor, array $data, string $callbackUrl): FeeCheckout
    {
        $this->authorize($actor, Permission::FinancePaymentsRecord);

        $student = Student::query()->where('public_id', $data['student_id'])->first()
            ?? throw ValidationException::withMessages(['student_id' => 'Choose a student of this school.']);

        return $this->begin($actor, $student, $data, $callbackUrl);
    }

    /**
     * Phase 12. A parent pays their own child's invoices from the parent portal. The same provider-hosted checkout and
     * verification as start(): the payment is recorded only after the provider confirms it (callback or webhook), with
     * the reference, amount and currency checked. The caller must already have established that the student is the
     * guardian's own child (PortalAccess::child); this checks the link again.
     *
     * @param  array{provider: string, email: string, allocations: array<int, array{invoice_id: string, amount: string}>}  $data
     */
    public function startForGuardian(User $guardian, Student $student, array $data, string $callbackUrl): FeeCheckout
    {
        $linked = Guardian::query()->where('user_id', $guardian->getKey())
            ->whereHas('students', fn ($q) => $q->whereKey($student->getKey()))->exists();

        if (! $linked) {
            throw new AuthorizationException('You can only pay for your own children.');
        }

        return $this->begin($guardian, $student, $data, $callbackUrl);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function begin(User $actor, Student $student, array $data, string $callbackUrl): FeeCheckout
    {
        if (! in_array($data['provider'], array_column($this->providers(), 'value'), true)) {
            throw ValidationException::withMessages(['provider' => 'Online payment with this provider is not available for this school.']);
        }

        $currency = $this->settings->currency();
        $open = FeeInvoice::query()->where('student_id', $student->getKey())->open()->get()->keyBy('public_id');
        $total = Money::zero($currency);
        $allocations = [];

        foreach ($data['allocations'] as $i => $row) {
            $invoice = $open[$row['invoice_id']] ?? null;
            $amount = Money::of($row['amount'], $currency)->round();

            if ($invoice === null) {
                throw ValidationException::withMessages(["allocations.{$i}.invoice_id" => 'Choose an unpaid invoice of this student.']);
            }

            if (! $amount->isPositive() || $amount->isGreaterThan($invoice->balance())) {
                throw ValidationException::withMessages(["allocations.{$i}.amount" => "Enter an amount up to the balance of {$invoice->number}."]);
            }

            $allocations[] = ['invoice' => $invoice->public_id, 'amount' => $amount->amount()];
            $total = $total->plus($amount);
        }

        $checkout = (new FeeCheckout)->forceFill([
            'reference' => 'FEE-'.Str::ulid()->toBase32(),
            'student_id' => $student->getKey(),
            'provider' => $data['provider'],
            'currency' => $currency,
            'amount' => $total->amount(),
            'allocations' => $allocations,
            'status' => FeeCheckoutStatus::Initializing,
            'initiated_by' => $actor->getKey(),
        ]);
        $checkout->save();

        $gateway = $this->gateways->get($checkout->provider);
        $school = $this->context->schoolOrFail();

        try {
            $session = $gateway->initialize(new CheckoutRequest(
                reference: $checkout->reference,
                amount: $total,
                email: $data['email'],
                customerName: $student->full_name,
                callbackUrl: str_replace('{checkout}', $checkout->public_id, $callbackUrl),
                description: 'School fees — '.$school->name,
                method: null,
                metadata: ['purpose' => 'school_fee', 'checkout' => $checkout->public_id],
                subaccount: $this->settings->subaccount($checkout->provider),
            ));
        } catch (GatewayException $e) {
            $checkout->forceFill(['status' => FeeCheckoutStatus::Failed, 'failure_reason' => mb_substr($e->getMessage(), 0, 250)])->save();

            throw ValidationException::withMessages(['provider' => 'The payment provider could not start the checkout. Try again shortly.']);
        }

        $checkout->forceFill(['status' => FeeCheckoutStatus::Pending, 'checkout_url' => $session->checkoutUrl])->save();
        $this->audit->record('finance.online_payment.started', $checkout, ['reference' => $checkout->reference, 'provider' => $checkout->provider, 'amount' => $checkout->amount], null, $actor);

        return $checkout;
    }

    /**
     * Asks the provider for the checkout's status and, when it succeeded with the right reference, amount and
     * currency, records the fee payment once. Runs inside the checkout's school context.
     */
    public function verify(FeeCheckout $checkout, string $source): FeeCheckout
    {
        if ($checkout->status->isFinal() && $checkout->status !== FeeCheckoutStatus::Failed) {
            return $checkout;
        }

        try {
            $transaction = $this->gateways->get($checkout->provider)->verify($checkout->reference, $checkout->provider_transaction_id);
        } catch (GatewayException) {
            $checkout->forceFill(['last_checked_at' => now()])->save();

            return $checkout;
        }

        $checkout->forceFill(['last_checked_at' => now(), 'provider_status' => $transaction->providerStatus])->save();

        if (! $transaction->found) {
            if ($checkout->created_at->lt(now()->subDay())) {
                $checkout->forceFill(['status' => FeeCheckoutStatus::Expired])->save();
            }

            return $checkout;
        }

        return match ($transaction->status) {
            PaymentStatus::Successful => $this->confirm($checkout, $transaction, $source),
            PaymentStatus::Failed, PaymentStatus::Cancelled, PaymentStatus::Expired => tap($checkout, fn () => $checkout->forceFill([
                'status' => FeeCheckoutStatus::Failed, 'failure_reason' => $transaction->message ?? 'The payment was not completed.',
            ])->save()),
            default => $checkout,
        };
    }

    private function confirm(FeeCheckout $checkout, GatewayTransaction $transaction, string $source): FeeCheckout
    {
        $expected = Money::of($checkout->amount, $checkout->currency);
        $mismatch = match (true) {
            $transaction->reference !== $checkout->reference => 'The provider transaction carries a different reference.',
            $transaction->amount === null || ! $transaction->amount->equals($expected) => 'The amount or currency paid does not match the checkout.',
            isset($transaction->metadata['checkout']) && $transaction->metadata['checkout'] !== $checkout->public_id => 'The provider transaction belongs to another checkout.',
            default => null,
        };

        return DB::transaction(function () use ($checkout, $transaction, $source, $mismatch): FeeCheckout {
            $checkout = FeeCheckout::query()->whereKey($checkout->getKey())->lockForUpdate()->firstOrFail();

            if ($checkout->fee_payment_id !== null || $checkout->status === FeeCheckoutStatus::Review) {
                return $checkout;
            }

            $checkout->forceFill(['provider_transaction_id' => $transaction->transactionId ?? $checkout->provider_transaction_id, 'verified_at' => now()]);

            if ($mismatch !== null) {
                $checkout->forceFill(['status' => FeeCheckoutStatus::Review, 'failure_reason' => $mismatch])->save();
                $this->audit->record('finance.online_payment.review', $checkout, ['reference' => $checkout->reference, 'reason' => $mismatch, 'source' => $source], null, $checkout->initiator);

                return $checkout;
            }

            $student = Student::withTrashed()->whereKey($checkout->student_id)->firstOrFail();
            $allocations = array_map(fn (array $a) => ['invoice' => $a['invoice'], 'amount' => Money::of($a['amount'], $checkout->currency)], $checkout->allocations);
            $receive = fn (array $plan) => $this->payments->receive(
                $checkout->initiator, $student, Money::of($checkout->amount, $checkout->currency), $this->methods->onlineMethod(),
                $checkout->provider_transaction_id ?? $checkout->reference, $plan, FeePaymentSource::Online,
                ($transaction->paidAt ?? now())->toDateString(), null, 'Online payment '.$checkout->reference,
            );

            try {
                try {
                    $payment = $receive($allocations);
                } catch (ValidationException) {
                    // The chosen invoices changed while the payer was at the provider: fall back to oldest due first.
                    $payment = $receive([]);
                }
            } catch (ValidationException $e) {
                $reason = 'Paid, but it could not be applied: '.collect($e->errors())->flatten()->first();
                $checkout->forceFill(['status' => FeeCheckoutStatus::Review, 'failure_reason' => mb_substr($reason, 0, 250)])->save();
                $this->audit->record('finance.online_payment.review', $checkout, ['reference' => $checkout->reference, 'reason' => $reason, 'source' => $source], null, $checkout->initiator);

                return $checkout;
            }

            $checkout->forceFill(['status' => FeeCheckoutStatus::Successful, 'fee_payment_id' => $payment->getKey(), 'failure_reason' => null])->save();
            $this->audit->record('finance.online_payment.confirmed', $payment, [
                'reference' => $checkout->reference, 'receipt' => $payment->receipt_number, 'amount' => $payment->amount, 'source' => $source,
            ], null, $checkout->initiator);

            return $checkout;
        });
    }
}
