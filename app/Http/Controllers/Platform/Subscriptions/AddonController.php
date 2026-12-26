<?php

namespace App\Http\Controllers\Platform\Subscriptions;

use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\BillingFrequency;
use App\Http\Controllers\Controller;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Services\Subscriptions\AddonCatalogueService;
use App\Services\Subscriptions\SubscriptionPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AddonController extends Controller
{
    private const MONEY = ['nullable', 'regex:/^\d{1,10}(\.\d{1,2})?$/'];

    public function index(Request $request, SubscriptionPresenter $presenter): Response
    {
        $sold = SubscriptionAddon::query()->selectRaw('addon_id, count(*) as total')->where('status', 'active')->groupBy('addon_id')->pluck('total', 'addon_id');

        return Inertia::render('platform/addons/index', [
            'addons' => Addon::query()->with(['currentPrices', 'plans:id,name'])->orderBy('type')->orderBy('sort_order')->get()->map(fn (Addon $a) => [
                ...$presenter->addon($a), 'plans' => $a->plans->pluck('name')->all(), 'activePurchases' => (int) ($sold[$a->id] ?? 0),
            ])->all(),
            'types' => array_map(fn (AddonType $t) => ['value' => $t->value, 'label' => $t->label(), 'recurring' => $t->isRecurring(), 'unitLabel' => $t->unitLabel()], AddonType::cases()),
            'blockSize' => (int) config('subscriptions.capacity.block_size'),
            'can' => ['manage' => $request->user()->can('manage', Addon::class)],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('manage', Addon::class);

        return Inertia::render('platform/addons/create', [
            'types' => array_map(fn (AddonType $t) => ['value' => $t->value, 'label' => $t->label(), 'recurring' => $t->isRecurring(), 'unitLabel' => $t->unitLabel()], AddonType::cases()),
            'blockSize' => (int) config('subscriptions.capacity.block_size'),
        ]);
    }

    public function store(Request $request, AddonCatalogueService $catalogue): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9][a-z0-9-]*$/', Rule::unique('addons', 'code')],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'type' => ['required', Rule::in(AddonType::values())],
            'unit_quantity' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            // Purchase rule: the most a school may buy in one request (blank = up to the general limit of 1000).
            'max_per_purchase' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $addon = $catalogue->create($request->user(), $data);

        return redirect()->route('platform.addons.show', $addon)->with('success', 'Add-on created (inactive until you activate it)');
    }

    public function show(Request $request, Addon $addon, SubscriptionPresenter $presenter): Response
    {
        Gate::authorize('view', $addon);
        $addon->load(['currentPrices', 'plans:id,name']);

        return Inertia::render('platform/addons/show', [
            'addon' => [...$presenter->addon($addon), 'plans' => $addon->plans->pluck('name')->all()],
            'priceKeys' => $addon->type->isRecurring() ? BillingFrequency::values() : ['one_time'],
            'purchases' => SubscriptionAddon::query()->where('addon_id', $addon->id)->with('subscription.school:id,name,public_id')->latest('id')->limit(20)->get()->map(fn (SubscriptionAddon $p) => [
                'publicId' => $p->public_id, 'school' => $p->subscription?->school?->name, 'subscription' => $p->subscription?->public_id,
                'quantity' => $p->quantity, 'amount' => (string) $p->amount, 'currency' => $p->currency, 'status' => $p->status->value,
                'fulfilmentStatus' => $p->fulfilment_status->value, 'createdAt' => $p->created_at->toIso8601String(),
            ])->all(),
            'plans' => SubscriptionPlan::query()->ordered()->get(['id', 'name'])->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->all(),
            'blockSize' => (int) config('subscriptions.capacity.block_size'),
            'can' => ['manage' => $request->user()->can('manage', Addon::class)],
        ]);
    }

    public function update(Request $request, Addon $addon, AddonCatalogueService $catalogue): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:1000'],
            'unit_quantity' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'max_per_purchase' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $catalogue->update($request->user(), $addon, $data);

        return back()->with('success', 'Add-on updated');
    }

    public function prices(Request $request, Addon $addon, AddonCatalogueService $catalogue): RedirectResponse
    {
        $keys = $addon->type->isRecurring() ? BillingFrequency::values() : ['one_time'];
        $data = $request->validate(array_fill_keys($keys, self::MONEY));
        $catalogue->setPrices($request->user(), $addon, array_merge(array_fill_keys($keys, null), $data));

        return back()->with('success', 'Prices updated');
    }

    public function status(Request $request, Addon $addon, AddonCatalogueService $catalogue): RedirectResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $catalogue->setActive($request->user(), $addon, (bool) $data['active']);

        return back()->with('success', $data['active'] ? 'Add-on activated' : 'Add-on deactivated');
    }
}
