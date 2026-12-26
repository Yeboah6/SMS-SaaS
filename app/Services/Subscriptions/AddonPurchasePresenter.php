<?php

namespace App\Services\Subscriptions;

use App\Enums\Subscriptions\BillingActionStatus;
use App\Enums\Subscriptions\SubscriptionAddonStatus;
use App\Models\Payments\Invoice;
use App\Models\Payments\Payment;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Models\Subscriptions\SubscriptionBillingAction;
use Illuminate\Support\Collection;

/**
 * Phase 13. Add-on purchase records with their billing action, invoice and payment (Phase 6 and 7 records, read in
 * three queries for the whole list). Used by the school's add-on and SMS pages and the platform purchase list. Shows
 * only references and statuses; nothing here can change a purchase.
 */
class AddonPurchasePresenter
{
    /**
     * @param  Collection<int, SubscriptionAddon>  $purchases
     * @return array<int, array<string, mixed>>
     */
    public function rows(Collection $purchases, bool $withSchool = false): array
    {
        $actionIds = $purchases->pluck('billing_action_id')->filter()->unique()->values()->all();
        $actions = $actionIds === [] ? collect() : SubscriptionBillingAction::query()->whereIn('id', $actionIds)->get()->keyBy('id');
        $invoices = $actionIds === [] ? collect() : Invoice::query()->whereIn('subscription_billing_action_id', $actionIds)->get()->keyBy('subscription_billing_action_id');
        $payments = $actionIds === [] ? collect() : Payment::query()->whereIn('subscription_billing_action_id', $actionIds)->get()->keyBy('subscription_billing_action_id');

        return $purchases->map(function (SubscriptionAddon $p) use ($actions, $invoices, $payments, $withSchool) {
            $action = $actions[$p->billing_action_id] ?? null;
            $invoice = $invoices[$p->billing_action_id] ?? null;
            $payment = $payments[$p->billing_action_id] ?? null;

            return [
                'id' => $p->public_id,
                'name' => $p->addon_snapshot['name'] ?? '',
                'code' => $p->addon_snapshot['code'] ?? null,
                'type' => $p->type->value,
                'typeLabel' => $p->type->label(),
                'quantity' => $p->quantity,
                'units' => $p->units,
                'unitLabel' => $p->type->unitLabel(),
                'unitPrice' => (string) $p->unit_price,
                'amount' => (string) $p->amount,
                'currency' => $p->currency,
                'status' => $p->status->value,
                'fulfilmentStatus' => $p->fulfilment_status->value,
                'recurring' => $p->type->isRecurring(),
                'service' => $p->type->isService(),
                'reference' => $action?->reference,
                'actionStatus' => $action?->status->value,
                // Awaiting payment and still payable: the school can pay the invoice or withdraw the request.
                'open' => $p->status === SubscriptionAddonStatus::PendingPayment && $action?->status === BillingActionStatus::Pending,
                'invoice' => $invoice ? ['id' => $invoice->public_id, 'number' => $invoice->number, 'status' => $invoice->status->value] : null,
                'payment' => $payment ? [
                    'id' => $payment->public_id, 'reference' => $payment->reference, 'status' => $payment->status->value,
                    'provider' => $payment->provider, 'paidAt' => $payment->paid_at?->toIso8601String(),
                ] : null,
                'school' => $withSchool ? ['name' => $p->subscription?->school?->name, 'id' => $p->subscription?->school?->public_id] : null,
                'requestedAt' => $p->created_at?->toIso8601String(),
                'activatedAt' => $p->activated_at?->toIso8601String(),
                'expiresAt' => $p->expires_at?->toIso8601String(),
                'cancelledAt' => $p->cancelled_at?->toIso8601String(),
            ];
        })->values()->all();
    }
}
