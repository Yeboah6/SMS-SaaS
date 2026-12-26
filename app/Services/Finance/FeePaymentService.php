<?php

namespace App\Services\Finance;

use App\Enums\Finance\FeePaymentSource;
use App\Enums\Finance\FeePaymentStatus;
use App\Enums\Finance\FeeRefundChannel;
use App\Enums\Finance\FeeRefundStatus;
use App\Enums\Permission;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePayment;
use App\Models\Finance\FeePaymentAllocation;
use App\Models\Finance\FeeRefund;
use App\Models\Finance\SchoolPaymentMethod;
use App\Models\People\Student;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Communication\FamilyMessages;
use App\Services\People\AuthorizesActions;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Money received for students. A payment is allocated in full to the student's open invoices — chosen by the cashier
 * or, by default, oldest due first — and no allocation may exceed an invoice's balance, so a payment can never be
 * more than the student owes. The invoices are locked while the allocation is checked and written, which keeps two
 * cashiers from over-paying the same invoice at the same moment. Confirmed payments are never edited or deleted: a
 * mistake is reversed (the whole payment, with a reason) and money given back is a refund (part or all of it). A refund
 * through the payment provider counts only once it is confirmed with the provider's reference (Phase 11.1).
 */
class FeePaymentService
{
    use AuthorizesActions;

    public function __construct(
        private readonly FinanceSettings $settings,
        private readonly PaymentMethodService $methods,
        private readonly FeeInvoiceService $invoices,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'student_id' => ['required', 'string'],
            'amount' => ['required', 'string', FeeSetupService::AMOUNT],
            'payment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'school_payment_method_id' => ['required', 'integer'],
            'transaction_reference' => ['nullable', 'string', 'max:100'],
            'payer_name' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:500'],
            'allocations' => ['array'],
            'allocations.*.invoice_id' => ['required', 'string', 'distinct'],
            'allocations.*.amount' => ['required', 'string', FeeSetupService::AMOUNT],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function record(User $actor, array $data): FeePayment
    {
        $this->authorize($actor, Permission::FinancePaymentsRecord);
        $student = Student::query()->where('public_id', $data['student_id'])->first()
            ?? throw ValidationException::withMessages(['student_id' => 'Choose a student of this school.']);
        $method = $this->methods->usable($data['school_payment_method_id'] ?? null);
        $reference = $this->reference($method, $data['transaction_reference'] ?? null);
        $amount = Money::of($data['amount'], $this->settings->currency())->round();
        $requested = collect($data['allocations'] ?? [])
            ->filter(fn ($a) => Money::of($a['amount'], $amount->currency)->isPositive())
            ->map(fn ($a) => ['invoice' => (string) $a['invoice_id'], 'amount' => Money::of($a['amount'], $amount->currency)->round()])->values()->all();

        $payment = $this->receive($actor, $student, $amount, $method, $reference, $requested, FeePaymentSource::Counter, $data['payment_date'], $data['payer_name'] ?? null, $data['notes'] ?? null);
        $this->audit->record('finance.payment.recorded', $payment, [
            'receipt' => $payment->receipt_number, 'amount' => $payment->amount, 'method' => $method->type->value, 'invoices' => $payment->allocations()->count(),
        ], null, $actor);

        return $payment;
    }

    /**
     * Records a payment and allocates it (used by staff recording, verified online checkouts and inventory sales).
     * $allocations: [['invoice' => public id or FeeInvoice id, 'amount' => Money]]; empty means oldest due first.
     *
     * @param  array<int, array{invoice: string|int, amount: Money}>  $allocations
     */
    public function receive(?User $actor, Student $student, Money $amount, SchoolPaymentMethod $method, ?string $reference, array $allocations, FeePaymentSource $source, string $date, ?string $payer = null, ?string $notes = null): FeePayment
    {
        if (! $amount->isPositive()) {
            throw ValidationException::withMessages(['amount' => 'The amount must be more than zero.']);
        }

        if ($date > CarbonImmutable::today()->toDateString()) {
            throw ValidationException::withMessages(['payment_date' => 'The payment date cannot be in the future.']);
        }

        try {
            return DB::transaction(function () use ($actor, $student, $amount, $method, $reference, $allocations, $source, $date, $payer, $notes): FeePayment {
                $open = FeeInvoice::query()->where('student_id', $student->getKey())->open()
                    ->orderBy('due_date')->orderBy('id')->lockForUpdate()->get();
                $plan = $allocations === [] ? $this->oldestFirst($open, $amount) : $this->chosen($open, $allocations, $amount);

                $payment = (new FeePayment)->forceFill([
                    'receipt_number' => $this->settings->nextNumber('fee_receipt'),
                    'student_id' => $student->getKey(),
                    'currency' => $amount->currency,
                    'amount' => $amount->amount(),
                    'refunded_amount' => '0.00',
                    'payment_date' => $date,
                    'school_payment_method_id' => $method->getKey(),
                    'method_type' => $method->type,
                    'transaction_reference' => $reference,
                    'payer_name' => $payer,
                    'source' => $source,
                    'status' => FeePaymentStatus::Confirmed,
                    'notes' => $notes,
                    'received_by' => $actor?->getKey(),
                ]);
                $payment->save();

                foreach ($plan as [$invoice, $share]) {
                    (new FeePaymentAllocation)->forceFill(['fee_payment_id' => $payment->getKey(), 'fee_invoice_id' => $invoice->getKey(), 'amount' => $share->amount()])->save();
                    $invoice->forceFill(['amount_paid' => Money::of($invoice->amount_paid, $invoice->currency)->plus($share)->amount()]);
                    $this->invoices->refreshStatus($invoice);
                }

                // Phase 12: a payment confirmation to guardians, once the payment has committed. Book sales have their own receipt.
                if ($source !== FeePaymentSource::Sale) {
                    $messages = app(FamilyMessages::class);
                    $messages->afterCommit(fn () => $messages->paymentReceived($payment));
                }

                return $payment;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['transaction_reference' => 'A payment with this method and transaction reference has already been recorded.']);
        }
    }

    /** Undoes a payment recorded in error (bounced cheque, wrong student...). The invoices it covered become due again. */
    public function reverse(User $actor, FeePayment $payment, string $reason, bool $fromSale = false): FeePayment
    {
        if (! $fromSale) {
            $this->authorize($actor, Permission::FinancePaymentsReverse);
        }

        return DB::transaction(function () use ($actor, $payment, $reason, $fromSale): FeePayment {
            $payment = FeePayment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if ($payment->source === FeePaymentSource::Sale && ! $fromSale) {
                throw ValidationException::withMessages(['reason' => 'This payment belongs to an inventory sale. Void the sale instead.']);
            }

            if ($payment->source === FeePaymentSource::Online) {
                throw ValidationException::withMessages(['reason' => 'This payment was verified with the payment provider, so it cannot be reversed here. Record a refund instead.']);
            }

            if (! in_array($payment->status, [FeePaymentStatus::Confirmed, FeePaymentStatus::PartiallyRefunded], true)) {
                throw ValidationException::withMessages(['reason' => 'Only a confirmed payment can be reversed.']);
            }

            $allocations = FeePaymentAllocation::query()->where('fee_payment_id', $payment->getKey())->whereNull('reversed_at')->orderBy('id')->get();
            $invoices = FeeInvoice::query()->whereIn('id', $allocations->pluck('fee_invoice_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($allocations as $allocation) {
                $invoice = $invoices[$allocation->fee_invoice_id];
                $invoice->forceFill(['amount_paid' => Money::of($invoice->amount_paid, $invoice->currency)->minus($allocation->effective($invoice->currency))->amount()]);
                $this->invoices->refreshStatus($invoice);
                $allocation->forceFill(['reversed_at' => now()])->save();
            }

            $payment->forceFill(['status' => FeePaymentStatus::Reversed, 'reversed_at' => now(), 'reversed_by' => $actor->getKey(), 'reversal_reason' => $reason])->save();
            $this->audit->record('finance.payment.reversed', $payment, ['receipt' => $payment->receipt_number, 'amount' => $payment->amount, 'reason' => $reason], null, $actor);

            return $payment;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public static function refundRules(): array
    {
        return [
            'amount' => ['required', 'string', FeeSetupService::AMOUNT],
            'channel' => ['nullable', Rule::in(FeeRefundChannel::values())],
            'school_payment_method_id' => ['nullable', 'integer', 'required_unless:channel,'.FeeRefundChannel::Provider->value],
            'transaction_reference' => ['nullable', 'string', 'max:100'],
            'refunded_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'required_unless:channel,'.FeeRefundChannel::Provider->value],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function confirmRefundRules(): array
    {
        return [
            // The provider's own id or reference for the refund, as shown in its dashboard: letters, digits and . _ - / :
            'external_reference' => ['required', 'string', 'min:4', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\/:-]*$/'],
            'completed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Gives back part or all of a payment, with a reason.
     *
     * Paid back by the school (cash, Mobile Money, bank transfer…, channel "school") the refund is completed at once:
     * the most recent allocations are reduced first and their invoices become due again by that amount (cancel or
     * adjust them separately if the fee is no longer owed).
     *
     * Through the payment provider (channel "provider", online payments only) the refund is only recorded: the money
     * is returned by the school in the provider's dashboard — the application never calls a provider refund API — and
     * the refund waits, changing no balance, until someone confirms it with the provider's refund reference
     * (confirmRefund) or cancels it. Its amount is held against the payment meanwhile, so the refunds of a payment can
     * never add up to more than it covers.
     *
     * @param  array<string, mixed>  $data
     */
    public function refund(User $actor, FeePayment $payment, array $data): FeeRefund
    {
        $this->authorize($actor, Permission::FinancePaymentsRefund);
        $channel = FeeRefundChannel::tryFrom((string) ($data['channel'] ?? '')) ?? FeeRefundChannel::School;
        $method = $channel === FeeRefundChannel::Provider ? null : $this->methods->usable($data['school_payment_method_id'] ?? null);
        $reference = $method !== null ? $this->reference($method, $data['transaction_reference'] ?? null) : null;

        return DB::transaction(function () use ($actor, $payment, $data, $channel, $method, $reference): FeeRefund {
            $payment = FeePayment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
            $amount = Money::of($data['amount'], $payment->currency)->round();

            if ($payment->source === FeePaymentSource::Sale) {
                throw ValidationException::withMessages(['amount' => 'This payment belongs to an inventory sale. Void the sale instead.']);
            }

            if ($channel === FeeRefundChannel::Provider && $payment->source !== FeePaymentSource::Online) {
                throw ValidationException::withMessages(['channel' => 'Only an online payment can be refunded through the payment provider.']);
            }

            if (! in_array($payment->status, [FeePaymentStatus::Confirmed, FeePaymentStatus::PartiallyRefunded], true)) {
                throw ValidationException::withMessages(['amount' => 'Only a confirmed payment can be refunded.']);
            }

            $refundable = $this->refundable($payment);

            if (! $amount->isPositive() || $amount->isGreaterThan($refundable)) {
                throw ValidationException::withMessages(['amount' => 'The refund must be more than zero and no more than '.$refundable.'.']);
            }

            if ($channel === FeeRefundChannel::School && $data['refunded_on'] < $payment->payment_date->toDateString()) {
                throw ValidationException::withMessages(['refunded_on' => 'The refund cannot be dated before the payment.']);
            }

            $refund = (new FeeRefund)->forceFill([
                'reference' => $this->settings->nextNumber('fee_refund'),
                'fee_payment_id' => $payment->getKey(),
                'currency' => $payment->currency,
                'amount' => $amount->amount(),
                'school_payment_method_id' => ($method ?? $this->methods->onlineMethod())->getKey(),
                'channel' => $channel,
                'status' => $channel === FeeRefundChannel::School ? FeeRefundStatus::Completed : FeeRefundStatus::AwaitingProvider,
                'transaction_reference' => $reference,
                'reason' => $data['reason'],
                'refunded_on' => $channel === FeeRefundChannel::School ? $data['refunded_on'] : null,
                'recorded_by' => $actor->getKey(),
            ]);

            if ($channel === FeeRefundChannel::School) {
                $this->takeBack($payment, $amount);
                $refund->save();
                $this->audit->record('finance.payment.refunded', $payment, [
                    'receipt' => $payment->receipt_number, 'refund' => $refund->reference, 'amount' => $refund->amount, 'reason' => $refund->reason,
                    'channel' => $channel->value, 'status' => FeeRefundStatus::Completed->value,
                ], null, $actor);

                return $refund;
            }

            $refund->save();
            $this->audit->record('finance.payment.refund_requested', $payment, [
                'receipt' => $payment->receipt_number, 'refund' => $refund->reference, 'amount' => $refund->amount, 'reason' => $refund->reason,
                'channel' => $channel->value, 'status' => FeeRefundStatus::AwaitingProvider->value, 'recorded_by' => $actor->getKey(),
            ], null, $actor);

            return $refund;
        });
    }

    /**
     * Confirms that the provider has returned the money of a refund awaiting it, with the provider's refund reference
     * and the date it was completed. Only now does the refund take money off the payment and its invoices. The payment
     * and the refund are locked, so a second confirmation (or a confirmation racing a cancellation) is refused, and a
     * provider reference can be recorded only once per school.
     *
     * @param  array<string, mixed>  $data
     */
    public function confirmRefund(User $actor, FeeRefund $refund, array $data): FeeRefund
    {
        $this->authorize($actor, Permission::FinancePaymentsRefund);
        $data = Validator::make(['external_reference' => trim((string) ($data['external_reference'] ?? ''))] + $data, self::confirmRefundRules(), [
            'external_reference.required' => "Enter the provider's reference for this refund.",
            'external_reference.regex' => "Enter the provider's refund reference as shown in its dashboard (letters, digits and . _ - / : only, no spaces).",
        ])->validate();
        $externalReference = $data['external_reference'];

        try {
            return DB::transaction(function () use ($actor, $refund, $data, $externalReference): FeeRefund {
                $payment = FeePayment::query()->whereKey($refund->fee_payment_id)->lockForUpdate()->firstOrFail();
                $refund = FeeRefund::query()->whereKey($refund->getKey())->lockForUpdate()->firstOrFail();

                if ($refund->status !== FeeRefundStatus::AwaitingProvider) {
                    throw ValidationException::withMessages(['external_reference' => $refund->status === FeeRefundStatus::Completed
                        ? 'This refund has already been confirmed.' : 'This refund was cancelled and cannot be confirmed.']);
                }

                if (! in_array($payment->status, [FeePaymentStatus::Confirmed, FeePaymentStatus::PartiallyRefunded], true)) {
                    throw ValidationException::withMessages(['external_reference' => 'The payment is no longer confirmed, so this refund cannot be completed.']);
                }

                $amount = Money::of((string) $refund->amount, $payment->currency);

                // The amount was held against the payment when the refund was recorded; check it still fits.
                if ($amount->isGreaterThan($payment->netAmount())) {
                    throw ValidationException::withMessages(['external_reference' => 'The payment no longer covers this refund ('.$payment->netAmount().' left).']);
                }

                if ($data['completed_on'] < $payment->payment_date->toDateString()) {
                    throw ValidationException::withMessages(['completed_on' => 'The refund cannot be completed before the payment was made.']);
                }

                $this->takeBack($payment, $amount);
                $confirmedAt = now();
                $refund->forceFill([
                    'status' => FeeRefundStatus::Completed,
                    'external_reference' => $externalReference,
                    'refunded_on' => $data['completed_on'],
                    'confirmed_by' => $actor->getKey(),
                    'confirmed_at' => $confirmedAt,
                    'confirmation_note' => $data['note'] ?? null,
                ])->save();
                $this->audit->record('finance.payment.refund_confirmed', $payment, [
                    'receipt' => $payment->receipt_number, 'refund' => $refund->reference, 'amount' => (string) $refund->amount,
                    'external_reference' => $externalReference, 'completed_on' => $data['completed_on'],
                    'recorded_by' => $refund->recorded_by !== null ? (int) $refund->recorded_by : null,
                    'confirmed_by' => $actor->getKey(), 'confirmed_at' => $confirmedAt->toIso8601String(), 'note' => $data['note'] ?? null,
                ], null, $actor);

                return $refund;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['external_reference' => 'This provider reference has already been recorded for another refund.']);
        }
    }

    /** Cancels a refund still awaiting the provider (it was never made). A completed refund cannot be cancelled. */
    public function cancelRefund(User $actor, FeeRefund $refund, string $reason): FeeRefund
    {
        $this->authorize($actor, Permission::FinancePaymentsRefund);

        return DB::transaction(function () use ($actor, $refund, $reason): FeeRefund {
            $payment = FeePayment::query()->whereKey($refund->fee_payment_id)->lockForUpdate()->firstOrFail();
            $refund = FeeRefund::query()->whereKey($refund->getKey())->lockForUpdate()->firstOrFail();

            if ($refund->status !== FeeRefundStatus::AwaitingProvider) {
                throw ValidationException::withMessages(['reason' => 'Only a refund still awaiting the provider can be cancelled.']);
            }

            $refund->forceFill(['status' => FeeRefundStatus::Cancelled, 'cancelled_by' => $actor->getKey(), 'cancelled_at' => now(), 'cancellation_reason' => $reason])->save();
            $this->audit->record('finance.payment.refund_cancelled', $payment, [
                'receipt' => $payment->receipt_number, 'refund' => $refund->reference, 'amount' => (string) $refund->amount, 'reason' => $reason,
            ], null, $actor);

            return $refund;
        });
    }

    /** What can still be refunded from a payment: what it covers, less refunds awaiting the provider. */
    public function refundable(FeePayment $payment): Money
    {
        $awaiting = FeeRefund::query()->where('fee_payment_id', $payment->getKey())->awaitingProvider()->sum('amount');

        return $payment->netAmount()->minus(Money::of(is_numeric($awaiting) ? (string) $awaiting : '0', $payment->currency));
    }

    /**
     * Takes a completed refund off the payment: the most recent allocations first, their invoices due again by that
     * amount, and the payment's refunded total and status updated. Runs inside the caller's transaction with the
     * payment locked.
     */
    private function takeBack(FeePayment $payment, Money $amount): void
    {
        $remaining = $amount;
        $allocations = FeePaymentAllocation::query()->where('fee_payment_id', $payment->getKey())->whereNull('reversed_at')->orderByDesc('id')->get();
        $invoices = FeeInvoice::query()->whereIn('id', $allocations->pluck('fee_invoice_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        foreach ($allocations as $allocation) {
            if (! $remaining->isPositive()) {
                break;
            }

            $invoice = $invoices[$allocation->fee_invoice_id];
            $take = $allocation->effective($payment->currency);
            $take = $take->isGreaterThan($remaining) ? $remaining : $take;

            if (! $take->isPositive()) {
                continue;
            }

            $allocation->forceFill(['refunded_amount' => Money::of($allocation->refunded_amount, $payment->currency)->plus($take)->amount()])->save();
            $invoice->forceFill(['amount_paid' => Money::of($invoice->amount_paid, $invoice->currency)->minus($take)->amount()]);
            $this->invoices->refreshStatus($invoice);
            $remaining = $remaining->minus($take);
        }

        $refunded = Money::of($payment->refunded_amount, $payment->currency)->plus($amount);
        $payment->forceFill([
            'refunded_amount' => $refunded->amount(),
            'status' => $refunded->equals(Money::of($payment->amount, $payment->currency)) ? FeePaymentStatus::Refunded : FeePaymentStatus::PartiallyRefunded,
        ])->save();
    }

    /**
     * Open invoices of a student, oldest due first.
     *
     * @return Collection<int, FeeInvoice>
     */
    public function outstanding(Student $student): Collection
    {
        return FeeInvoice::query()->where('student_id', $student->getKey())->open()->with('term:id,name')->orderBy('due_date')->orderBy('id')->get();
    }

    private function reference(SchoolPaymentMethod $method, ?string $reference): ?string
    {
        $reference = $reference !== null ? trim($reference) : null;

        if ($method->requires_reference && ($reference === null || $reference === '')) {
            throw ValidationException::withMessages(['transaction_reference' => "Enter the {$method->name} transaction reference."]);
        }

        return $reference === '' ? null : $reference;
    }

    /**
     * @param  Collection<int, FeeInvoice>  $open
     * @return array<int, array{0: FeeInvoice, 1: Money}>
     */
    private function oldestFirst(Collection $open, Money $amount): array
    {
        $remaining = $amount;
        $plan = [];

        foreach ($open as $invoice) {
            $balance = $invoice->balance();

            if (! $remaining->isPositive() || ! $balance->isPositive()) {
                continue;
            }

            $share = $balance->isGreaterThan($remaining) ? $remaining : $balance;
            $plan[] = [$invoice, $share];
            $remaining = $remaining->minus($share);
        }

        if ($remaining->isPositive()) {
            throw ValidationException::withMessages(['amount' => 'The payment is more than the student owes ('.$amount->minus($remaining).'). Overpayments are not accepted.']);
        }

        return $plan;
    }

    /**
     * @param  Collection<int, FeeInvoice>  $open
     * @param  array<int, array{invoice: string|int, amount: Money}>  $allocations
     * @return array<int, array{0: FeeInvoice, 1: Money}>
     */
    private function chosen(Collection $open, array $allocations, Money $amount): array
    {
        $plan = [];
        $total = Money::zero($amount->currency);
        $seen = [];

        foreach ($allocations as $i => $allocation) {
            $invoice = $open->first(fn (FeeInvoice $inv) => $inv->public_id === $allocation['invoice'] || $inv->getKey() === $allocation['invoice']);

            if ($invoice === null) {
                throw ValidationException::withMessages(["allocations.{$i}.invoice_id" => 'Choose an unpaid invoice of this student.']);
            }

            if (isset($seen[$invoice->getKey()])) {
                throw ValidationException::withMessages(["allocations.{$i}.invoice_id" => 'Each invoice can be chosen once.']);
            }

            if ($allocation['amount']->isGreaterThan($invoice->balance())) {
                throw ValidationException::withMessages(["allocations.{$i}.amount" => "More than the balance of {$invoice->number} ({$invoice->balance()})."]);
            }

            $seen[$invoice->getKey()] = true;
            $plan[] = [$invoice, $allocation['amount']];
            $total = $total->plus($allocation['amount']);
        }

        if (! $total->equals($amount)) {
            throw ValidationException::withMessages(['allocations' => "The amounts allocated ({$total}) must add up to the payment ({$amount})."]);
        }

        return $plan;
    }
}
