<?php

namespace App\Services\Payments;

use App\Enums\Payments\InvoiceStatus;
use App\Enums\Payments\PaymentPurpose;
use App\Enums\Subscriptions\BillingActionStatus;
use App\Enums\Subscriptions\BillingActionType;
use App\Models\Payments\Invoice;
use App\Models\Platform\School;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Support\Money;

/**
 * Invoices mirror Phase 6 billing actions one to one. They are issued automatically when a priced request is created,
 * keep a snapshot of who was billed for what (so later edits to the school or catalogue never change a past invoice),
 * and are marked paid only by PaymentFulfilmentService after a verified payment.
 */
class InvoiceService
{
    public function __construct(private readonly PaymentReferenceGenerator $references) {}

    public function issueFor(SubscriptionBillingAction $action): Invoice
    {
        $existing = Invoice::query()->forSchool($action->school_id)->where('subscription_billing_action_id', $action->getKey())->first();

        if ($existing !== null) {
            return $existing;
        }

        $school = School::query()->with('profile')->findOrFail($action->school_id);
        $purpose = $this->purpose($action);
        $issuedAt = now();
        $dueAt = $action->due_at !== null && $action->due_at->greaterThan($issuedAt)
            ? $action->due_at
            : $issuedAt->copy()->addDays((int) config('payments.invoice_due_days', 7));

        $invoice = (new Invoice)->forceFill([
            'number' => $this->references->invoice(),
            'school_id' => $action->school_id,
            'school_subscription_id' => $action->school_subscription_id,
            'subscription_billing_action_id' => $action->getKey(),
            'purpose' => $purpose,
            'description' => $action->description,
            'currency' => $action->currency,
            'amount' => $action->amount,
            'amount_paid' => '0.00',
            'status' => $action->status === BillingActionStatus::Cancelled ? InvoiceStatus::Cancelled : InvoiceStatus::Issued,
            'issued_at' => $issuedAt,
            'due_at' => $dueAt,
            'cancelled_at' => $action->status === BillingActionStatus::Cancelled ? $issuedAt : null,
            'snapshot' => [
                'issuer' => $this->issuer(),
                'billed_to' => $this->billedTo($school),
                'items' => [[
                    'description' => $action->description,
                    'purpose' => $purpose->label(),
                    'amount' => Money::of($action->amount, $action->currency)->amount(),
                ]],
                'billing_action' => $action->reference,
                'billing_action_type' => $action->type->value,
            ],
        ]);
        $invoice->save();

        return $invoice;
    }

    public function cancelFor(SubscriptionBillingAction $action): void
    {
        $invoice = Invoice::query()->forSchool($action->school_id)->where('subscription_billing_action_id', $action->getKey())->first();

        if ($invoice === null || ! $invoice->status->isPayable()) {
            return;
        }

        $invoice->forceFill(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now()])->save();
    }

    public function markPending(Invoice $invoice): void
    {
        if (in_array($invoice->status, [InvoiceStatus::Issued, InvoiceStatus::Overdue], true)) {
            $invoice->forceFill(['status' => InvoiceStatus::Pending])->save();
        }
    }

    /** Back to issued/overdue when no payment is in progress any more. */
    public function releasePending(Invoice $invoice): void
    {
        if ($invoice->status === InvoiceStatus::Pending) {
            $overdue = $invoice->due_at !== null && $invoice->due_at->isPast();
            $invoice->forceFill(['status' => $overdue ? InvoiceStatus::Overdue : InvoiceStatus::Issued])->save();
        }
    }

    public function markPaid(Invoice $invoice, Money $amount): void
    {
        if ($invoice->status === InvoiceStatus::Paid) {
            return;
        }

        $invoice->forceFill(['status' => InvoiceStatus::Paid, 'amount_paid' => $amount->amount(), 'paid_at' => now()])->save();
    }

    /**
     * Marks issued invoices whose due date has passed as overdue. Idempotent.
     *
     * @return array<int, Invoice> invoices that became overdue in this run
     */
    public function markOverdue(): array
    {
        $invoices = Invoice::query()->withoutSchoolScope()->where('status', InvoiceStatus::Issued->value)
            ->whereNotNull('due_at')->where('due_at', '<', now())->limit(500)->get();

        $changed = [];
        foreach ($invoices as $invoice) {
            $updated = Invoice::query()->withoutSchoolScope()->whereKey($invoice->getKey())->where('status', InvoiceStatus::Issued->value)
                ->update(['status' => InvoiceStatus::Overdue->value, 'overdue_notified_at' => now(), 'updated_at' => now()]);

            if ($updated === 1) {
                $changed[] = $invoice->refresh();
            }
        }

        return $changed;
    }

    public function purpose(SubscriptionBillingAction $action): PaymentPurpose
    {
        if ($action->type !== BillingActionType::AddonPurchase) {
            return PaymentPurpose::for($action->type);
        }

        $addonId = $action->payload['addon_id'] ?? null;
        $addon = $addonId !== null ? Addon::query()->find($addonId) : null;

        return PaymentPurpose::for($action->type, $addon?->type);
    }

    /**
     * @return array<string, string|null>
     */
    private function issuer(): array
    {
        return [
            'name' => (string) config('payments.issuer.name'),
            'address' => config('payments.issuer.address'),
            'email' => config('payments.issuer.email'),
            'tax_id' => config('payments.issuer.tax_id'),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function billedTo(School $school): array
    {
        $address = collect([$school->address_line, $school->city, $school->region, $school->country])->filter()->implode(', ');

        return [
            'name' => $school->profile?->legal_name ?: $school->name,
            'school_name' => $school->name,
            'code' => $school->code,
            'email' => $school->email,
            'phone' => $school->phone,
            'address' => $address !== '' ? $address : null,
            'digital_address' => $school->digital_address,
            'tax_id' => $school->profile?->tax_identification_number,
        ];
    }
}
