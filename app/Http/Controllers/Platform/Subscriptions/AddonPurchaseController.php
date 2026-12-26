<?php

namespace App\Http\Controllers\Platform\Subscriptions;

use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\SubscriptionAddonStatus;
use App\Http\Controllers\Controller;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Services\Subscriptions\AddonPurchasePresenter;
use App\Support\PaginatedProps;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 13. Every add-on purchase across schools (platform.subscriptions.view): reference, school, add-on, quantity,
 * price, payment and status. Removing an add-on or recording the delivery of a service stays on the subscription page.
 */
class AddonPurchaseController extends Controller
{
    public function __invoke(Request $request, AddonPurchasePresenter $purchases): Response
    {
        $filters = $request->validate([
            'type' => ['nullable', Rule::in(AddonType::values())],
            'status' => ['nullable', Rule::in(array_column(SubscriptionAddonStatus::cases(), 'value'))],
        ]);

        $page = SubscriptionAddon::query()->with('subscription.school:id,name,public_id')
            ->when($filters['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->latest('id')->paginate(30)->withQueryString();

        return Inertia::render('platform/addons/purchases', [
            'purchases' => ['data' => $purchases->rows($page->getCollection(), true)] + PaginatedProps::from($page, fn () => null),
            'filters' => ['type' => $filters['type'] ?? '', 'status' => $filters['status'] ?? ''],
            'types' => array_map(fn (AddonType $t) => ['value' => $t->value, 'label' => $t->label()], AddonType::cases()),
            'statuses' => array_map(fn (SubscriptionAddonStatus $s) => ['value' => $s->value, 'label' => ucfirst(str_replace('_', ' ', $s->value))], SubscriptionAddonStatus::cases()),
        ]);
    }
}
