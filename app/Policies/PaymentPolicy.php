<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Payments\Invoice;
use App\Models\Payments\Payment;
use App\Models\Payments\Receipt;
use App\Models\User;
use App\Services\Tenancy\SchoolContext;

/**
 * Billing records. Inside a school request only that school's own records and school permissions count; on the
 * platform only platform billing permissions count. Nothing here lets anyone mark a payment as paid: only a
 * provider-verified transaction does that.
 */
class PaymentPolicy
{
    public function __construct(private readonly SchoolContext $context) {}

    public function viewAny(User $user): bool
    {
        if ($this->context->hasSchool()) {
            return $user->hasPermissionTo(Permission::SubscriptionView->value);
        }

        return $this->context->isPlatform() && $user->hasPermissionTo(Permission::PlatformBillingView->value);
    }

    public function view(User $user, Invoice|Payment|Receipt $record): bool
    {
        if ($this->context->hasSchool()) {
            return $this->context->id() === (int) $record->school_id && $user->hasPermissionTo(Permission::SubscriptionView->value);
        }

        return $this->context->isPlatform() && $user->hasPermissionTo(Permission::PlatformBillingView->value);
    }

    /** Start or continue a hosted checkout: school users only, for their own school. */
    public function pay(User $user, Invoice $invoice): bool
    {
        return $this->context->hasSchool()
            && $this->context->id() === (int) $invoice->school_id
            && $user->hasPermissionTo(Permission::SubscriptionPay->value);
    }

    /** Re-check with the provider, inspect provider records, resolve reviews, provider settings. */
    public function reconcile(User $user): bool
    {
        return $this->context->isPlatform() && $user->hasPermissionTo(Permission::PlatformBillingManage->value);
    }

    public function refund(User $user, Payment $payment): bool
    {
        return $this->context->isPlatform() && $user->hasPermissionTo(Permission::PlatformBillingRefund->value);
    }
}
