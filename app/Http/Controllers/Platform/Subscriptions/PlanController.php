<?php

namespace App\Http\Controllers\Platform\Subscriptions;

use App\Enums\Subscriptions\Feature;
use App\Http\Controllers\Controller;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\Price;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Services\Subscriptions\PlanCatalogueService;
use App\Services\Subscriptions\SubscriptionPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PlanController extends Controller
{
    private const MONEY = ['nullable', 'regex:/^\d{1,10}(\.\d{1,2})?$/'];

    public function index(Request $request, SubscriptionPresenter $presenter): Response
    {
        $counts = SchoolSubscription::query()->selectRaw('subscription_plan_id, count(*) as total')->groupBy('subscription_plan_id')->pluck('total', 'subscription_plan_id');

        return Inertia::render('platform/plans/index', [
            'plans' => SubscriptionPlan::query()->ordered()->with(['features', 'currentPrices'])->get()
                ->map(fn (SubscriptionPlan $p) => [...$presenter->plan($p), 'subscriptions' => (int) ($counts[$p->id] ?? 0)])->all(),
            'currency' => config('subscriptions.currency'),
            'discount' => config('subscriptions.billing.annual_discount_percent'),
            'can' => ['manage' => $request->user()->can('manage', SubscriptionPlan::class)],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('manage', SubscriptionPlan::class);

        return Inertia::render('platform/plans/create');
    }

    public function store(Request $request, PlanCatalogueService $catalogue): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', 'regex:/^[a-z0-9][a-z0-9-]*$/', Rule::unique('subscription_plans', 'code')],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'has_custom_capacity' => ['boolean'],
            'base_student_capacity' => ['nullable', 'required_unless:has_custom_capacity,true', 'integer', 'min:1', 'max:1000000'],
            'sms_allowance_per_term' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'storage_quota_mb' => ['nullable', 'integer', 'min:0', 'max:100000000'],
        ]);

        $plan = $catalogue->create($request->user(), $data);

        return redirect()->route('platform.plans.show', $plan)->with('success', 'Plan created (inactive until you activate it)');
    }

    public function show(Request $request, SubscriptionPlan $plan, SubscriptionPresenter $presenter): Response
    {
        Gate::authorize('view', $plan);
        $plan->load(['features', 'currentPrices', 'addons']);

        return Inertia::render('platform/plans/show', [
            'plan' => $presenter->plan($plan),
            'inUse' => $plan->isInUse(),
            'subscriptions' => SchoolSubscription::query()->where('subscription_plan_id', $plan->id)->count(),
            'featureCatalogue' => array_map(fn (Feature $f) => ['key' => $f->value, 'label' => $f->label(), 'core' => $f->isCore()], Feature::cases()),
            'priceHistory' => Price::query()->where('subscription_plan_id', $plan->id)->with('plan:id')->latest('id')->limit(30)->get()->map(fn (Price $p) => [
                'id' => $p->id, 'frequency' => $p->billing_frequency, 'amount' => (string) $p->amount, 'currency' => $p->currency, 'derived' => $p->is_derived,
                'effectiveFrom' => $p->effective_from->toIso8601String(), 'supersededAt' => $p->superseded_at?->toIso8601String(),
            ])->all(),
            'addons' => Addon::query()->orderBy('sort_order')->get()->map(fn (Addon $a) => [
                'id' => $a->id, 'name' => $a->name, 'type' => $a->type->value, 'active' => $a->is_active, 'available' => $plan->addons->contains($a),
            ])->all(),
            'discount' => config('subscriptions.billing.annual_discount_percent'),
            'termlyMonths' => (int) config('subscriptions.billing.termly_months'),
            'can' => ['manage' => $request->user()->can('manage', SubscriptionPlan::class)],
        ]);
    }

    public function update(Request $request, SubscriptionPlan $plan, PlanCatalogueService $catalogue): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:1000'],
            'base_student_capacity' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'sms_allowance_per_term' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'storage_quota_mb' => ['nullable', 'integer', 'min:0', 'max:100000000'],
        ]);

        $catalogue->update($request->user(), $plan, $data);

        return back()->with('success', 'Plan updated');
    }

    public function features(Request $request, SubscriptionPlan $plan, PlanCatalogueService $catalogue): RedirectResponse
    {
        $data = $request->validate(['features' => ['present', 'array'], 'features.*' => ['string', Rule::in(Feature::values())]]);
        $catalogue->setFeatures($request->user(), $plan, $data['features']);

        return back()->with('success', 'Features updated');
    }

    public function prices(Request $request, SubscriptionPlan $plan, PlanCatalogueService $catalogue): RedirectResponse
    {
        // The annual price is derived from the monthly price and is never accepted from the browser.
        $data = $request->validate(['monthly' => self::MONEY, 'termly' => self::MONEY]);
        $catalogue->setPrices($request->user(), $plan, ['monthly' => $data['monthly'] ?? null, 'termly' => $data['termly'] ?? null]);

        return back()->with('success', 'Prices updated');
    }

    public function addons(Request $request, SubscriptionPlan $plan, PlanCatalogueService $catalogue): RedirectResponse
    {
        $data = $request->validate(['addons' => ['present', 'array'], 'addons.*' => ['integer']]);
        $catalogue->setAddons($request->user(), $plan, $data['addons']);

        return back()->with('success', 'Add-on availability updated');
    }

    public function status(Request $request, SubscriptionPlan $plan, PlanCatalogueService $catalogue): RedirectResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $catalogue->setActive($request->user(), $plan, (bool) $data['active']);

        return back()->with('success', $data['active'] ? 'Plan activated' : 'Plan deactivated');
    }
}
