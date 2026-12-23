<?php

namespace App\Observers;

use App\Enums\Subscriptions\BillingActionStatus;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Services\Payments\InvoiceService;

/**
 * Keeps invoices in step with Phase 6 billing actions. It runs inside the transaction that saves the action, so an
 * action never exists without its invoice. Amounts never change in place: Phase 6 re-quotes by cancelling and
 * creating a new action, which gives a new invoice.
 */
class BillingActionObserver
{
    public function __construct(private readonly InvoiceService $invoices) {}

    public function created(SubscriptionBillingAction $action): void
    {
        $this->invoices->issueFor($action);
    }

    public function updated(SubscriptionBillingAction $action): void
    {
        if ($action->wasChanged('status') && $action->status === BillingActionStatus::Cancelled) {
            $this->invoices->cancelFor($action);
        }
    }
}
