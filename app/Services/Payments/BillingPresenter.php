<?php

namespace App\Services\Payments;

use App\Models\Payments\Invoice;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentAttempt;
use App\Models\Payments\PaymentWebhookEvent;
use App\Models\Payments\Receipt;
use App\Models\Payments\Refund;

/**
 * Shapes billing records for Inertia pages. Never includes credentials, signatures, raw provider payloads or card and
 * wallet details: only references, amounts, statuses and dates.
 */
class BillingPresenter
{
    public function __construct(private readonly PaymentGatewayManager $gateways) {}

    /**
     * @return array<string, mixed>
     */
    public function invoice(Invoice $invoice, bool $withSchool = false): array
    {
        return [
            'id' => $invoice->public_id,
            'number' => $invoice->number,
            'purpose' => $invoice->purpose->value,
            'purposeLabel' => $invoice->purpose->label(),
            'description' => $invoice->description,
            'amount' => ['amount' => $invoice->money()->amount(), 'currency' => $invoice->currency],
            'amountPaid' => $invoice->amount_paid,
            'status' => $invoice->status->value,
            'payable' => $invoice->status->isPayable(),
            'issuedAt' => $invoice->issued_at?->toIso8601String(),
            'dueAt' => $invoice->due_at?->toIso8601String(),
            'paidAt' => $invoice->paid_at?->toIso8601String(),
            'billingAction' => $invoice->snapshot['billing_action'] ?? null,
            'receiptId' => $invoice->relationLoaded('receipt') ? $invoice->receipt?->public_id : null,
            'paymentId' => $invoice->relationLoaded('payment') ? $invoice->payment?->public_id : null,
            'school' => $withSchool && $invoice->relationLoaded('school') ? ['id' => $invoice->school?->public_id, 'name' => $invoice->school?->name] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payment(Payment $payment, bool $withSchool = false): array
    {
        return [
            'id' => $payment->public_id,
            'reference' => $payment->reference,
            'purpose' => $payment->purpose->value,
            'purposeLabel' => $payment->purpose->label(),
            'description' => $payment->description,
            'amount' => ['amount' => $payment->money()->amount(), 'currency' => $payment->currency],
            'refundedAmount' => $payment->refunded_amount,
            'refundable' => $payment->refundable()->amount(),
            'status' => $payment->status->value,
            'statusLabel' => $payment->status->label(),
            'provider' => $payment->provider,
            'providerLabel' => $this->label($payment->provider),
            'method' => $payment->method,
            'providerReference' => $payment->provider_reference,
            'providerTransactionId' => $payment->provider_transaction_id,
            'reviewStatus' => $payment->review_status,
            'reviewReason' => $payment->review_reason,
            'paidAt' => $payment->paid_at?->toIso8601String(),
            'failedAt' => $payment->failed_at?->toIso8601String(),
            'fulfilledAt' => $payment->fulfilled_at?->toIso8601String(),
            'lastVerifiedAt' => $payment->last_verified_at?->toIso8601String(),
            'createdAt' => $payment->created_at?->toIso8601String(),
            'invoiceId' => $payment->relationLoaded('invoice') ? $payment->invoice?->public_id : null,
            'invoiceNumber' => $payment->relationLoaded('invoice') ? $payment->invoice?->number : null,
            'receiptId' => $payment->relationLoaded('receipt') ? $payment->receipt?->public_id : null,
            'school' => $withSchool && $payment->relationLoaded('school') ? ['id' => $payment->school?->public_id, 'name' => $payment->school?->name] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function attempt(PaymentAttempt $attempt): array
    {
        return [
            'number' => $attempt->attempt_number,
            'reference' => $attempt->reference,
            'provider' => $attempt->provider,
            'providerLabel' => $this->label($attempt->provider),
            'status' => $attempt->status->value,
            'method' => $attempt->method,
            'providerStatus' => $attempt->provider_status,
            'providerTransactionId' => $attempt->provider_transaction_id,
            'failureReason' => $attempt->failure_reason,
            'startedAt' => $attempt->started_at?->toIso8601String(),
            'completedAt' => $attempt->completed_at?->toIso8601String(),
            'lastCheckedAt' => $attempt->last_checked_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function receipt(Receipt $receipt): array
    {
        return [
            'id' => $receipt->public_id,
            'number' => $receipt->number,
            'amount' => ['amount' => $receipt->amount, 'currency' => $receipt->currency],
            'issuedAt' => $receipt->issued_at?->toIso8601String(),
            'paymentReference' => $receipt->snapshot['payment_reference'] ?? null,
            'invoiceNumber' => $receipt->snapshot['invoice_number'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function refund(Refund $refund, bool $withSchool = false): array
    {
        return [
            'id' => $refund->public_id,
            'reference' => $refund->reference,
            'provider' => $refund->provider,
            'providerLabel' => $this->label($refund->provider),
            'providerRefundReference' => $refund->provider_refund_reference,
            'amount' => ['amount' => $refund->amount, 'currency' => $refund->currency],
            'status' => $refund->status->value,
            'reason' => $refund->reason,
            'failureReason' => $refund->failure_reason,
            'requestedBy' => $refund->relationLoaded('requester') ? $refund->requester?->name : null,
            'processedAt' => $refund->processed_at?->toIso8601String(),
            'createdAt' => $refund->created_at?->toIso8601String(),
            'payment' => $refund->relationLoaded('payment') && $refund->payment ? ['id' => $refund->payment->public_id, 'reference' => $refund->payment->reference] : null,
            'school' => $withSchool && $refund->relationLoaded('payment') && $refund->payment?->relationLoaded('school')
                ? ['id' => $refund->payment->school?->public_id, 'name' => $refund->payment->school?->name] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function webhookEvent(PaymentWebhookEvent $event): array
    {
        return [
            'id' => $event->getKey(),
            'provider' => $event->provider,
            'providerLabel' => $this->label($event->provider),
            'eventType' => $event->event_type,
            'reference' => $event->reference,
            'signatureValid' => $event->signature_valid,
            'status' => $event->status->value,
            'providerStatus' => $event->summary['status'] ?? null,
            'error' => $event->error,
            'attempts' => $event->attempts,
            'receivedAt' => $event->received_at?->toIso8601String(),
            'processedAt' => $event->processed_at?->toIso8601String(),
        ];
    }

    private function label(?string $provider): ?string
    {
        if ($provider === null) {
            return null;
        }

        try {
            return $this->gateways->get($provider)->label();
        } catch (\InvalidArgumentException) {
            return $provider;
        }
    }
}
