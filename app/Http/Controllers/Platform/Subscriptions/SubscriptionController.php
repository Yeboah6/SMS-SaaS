<?php

namespace App\Http\Controllers\Platform\Subscriptions;

use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\Subscriptions\FulfilmentStatus;
use App\Enums\Subscriptions\SubscriptionEventType;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\Platform\School;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Models\Subscriptions\SubscriptionChange;
use App\Models\Subscriptions\SubscriptionEvent;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Services\Subscriptions\AddonPurchaseService;
use App\Services\Subscriptions\SubscriptionPresenter;
use App\Services\Subscriptions\SubscriptionService;
use App\Support\PaginatedProps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Platform subscription administration. Every change goes through the subscription services, which authorize again. */
class SubscriptionController extends Controller
{
    public function index(Request $request, SubscriptionPresenter $presenter): Response
    {
        Gate::authorize('viewAny', SchoolSubscription::class);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(SubscriptionStatus::values())],
            'plan' => ['nullable', 'string', 'max:30'],
            'frequency' => ['nullable', Rule::in(BillingFrequency::values())],
            'sort' => ['nullable', 'in:created_at,current_period_end,trial_ends_at,status'],
            'dir' => ['nullable', 'in:asc,desc'],
        ]);
        $term = trim((string) ($filters['q'] ?? ''));
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';

        $query = SchoolSubscription::query()->with(['school:id,name,public_id', 'plan:id,code,name,public_id,has_custom_capacity'])
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('reference', 'like', $like)
                ->orWhereHas('school', fn (Builder $s) => $s->where('name', 'like', $like)->orWhere('code', 'like', $like))))
            ->when($filters['status'] ?? null, fn (Builder $q, string $v) => $q->where('status', $v))
            ->when($filters['plan'] ?? null, fn (Builder $q, string $v) => $q->whereHas('plan', fn (Builder $p) => $p->where('code', $v)))
            ->when($filters['frequency'] ?? null, fn (Builder $q, string $v) => $q->where('billing_frequency', $v))
            ->orderBy($filters['sort'] ?? 'created_at', $filters['dir'] ?? 'desc')->orderByDesc('id');

        $counts = SchoolSubscription::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return Inertia::render('platform/subscriptions/index', [
            'subscriptions' => PaginatedProps::from($query->paginate(15)->withQueryString(), fn (SchoolSubscription $s) => $presenter->summary($s)),
            'counts' => collect(SubscriptionStatus::values())->mapWithKeys(fn (string $s) => [$s => (int) ($counts[$s] ?? 0)])->all(),
            'filters' => [
                'q' => $term, 'status' => $filters['status'] ?? '', 'plan' => $filters['plan'] ?? '', 'frequency' => $filters['frequency'] ?? '',
                'sort' => $filters['sort'] ?? 'created_at', 'dir' => $filters['dir'] ?? 'desc',
            ],
            'options' => [
                'statuses' => SubscriptionStatus::values(),
                'plans' => SubscriptionPlan::query()->ordered()->get(['code', 'name'])->map(fn ($p) => ['value' => $p->code, 'label' => $p->name])->all(),
                'frequencies' => BillingFrequency::values(),
            ],
        ]);
    }

    public function show(Request $request, SchoolSubscription $subscription, SubscriptionPresenter $presenter): Response
    {
        $subscription->load('school', 'plan.features');
        Gate::authorize('view', [SchoolSubscription::class, $subscription->school]);
        $user = $request->user();

        return Inertia::render('platform/subscriptions/show', [
            ...$presenter->details($subscription),
            'plans' => $presenter->selectablePlans(true),
            'purchasableAddons' => $presenter->purchasableAddons($subscription),
            'fulfilmentStatuses' => array_values(array_filter(array_map(fn (FulfilmentStatus $s) => $s->value, FulfilmentStatus::cases()), fn ($s) => $s !== 'not_applicable')),
            'can' => [
                'manage' => $user->can('manage', [SchoolSubscription::class, $subscription->school]),
                'administer' => $user->can('administer', [SchoolSubscription::class, $subscription->school]),
                'setPrice' => $user->can('setCommercialTerms', SchoolSubscription::class),
            ],
        ]);
    }

    public function activity(Request $request, SubscriptionPresenter $presenter): Response
    {
        Gate::authorize('viewAny', SchoolSubscription::class);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(SubscriptionEventType::values())],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $term = trim((string) ($filters['q'] ?? ''));
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';

        $events = SubscriptionEvent::query()->with(['actor:id,name', 'school:id,name,public_id', 'subscription:id,public_id'])
            ->when($term !== '', fn (Builder $q) => $q->whereHas('school', fn (Builder $s) => $s->where('name', 'like', $like)))
            ->when($filters['type'] ?? null, fn (Builder $q, string $v) => $q->where('type', $v))
            ->when($filters['from'] ?? null, fn (Builder $q, string $v) => $q->whereDate('occurred_at', '>=', $v))
            ->when($filters['to'] ?? null, fn (Builder $q, string $v) => $q->whereDate('occurred_at', '<=', $v))
            ->latest('id');

        return Inertia::render('platform/subscriptions/activity', [
            'events' => PaginatedProps::from($events->paginate(25)->withQueryString(), fn (SubscriptionEvent $e) => $presenter->event($e)),
            'filters' => ['q' => $term, 'type' => $filters['type'] ?? '', 'from' => $filters['from'] ?? '', 'to' => $filters['to'] ?? ''],
            'types' => array_map(fn (SubscriptionEventType $t) => ['value' => $t->value, 'label' => $t->label()], SubscriptionEventType::cases()),
        ]);
    }

    // ---------------------------------------------------------------- actions on a school (create)

    public function startTrial(Request $request, School $school, SubscriptionService $service): RedirectResponse
    {
        $data = $this->validatePlanRequest($request, false);
        $subscription = $service->startTrial($request->user(), $school, $this->plan($data['plan']), $this->termsFrom($data));

        return redirect()->route('platform.subscriptions.show', $subscription)->with('success', 'Trial started');
    }

    public function subscribe(Request $request, School $school, SubscriptionService $service): RedirectResponse
    {
        $data = $this->validatePlanRequest($request, true);
        $action = $service->subscribe($request->user(), $school, $this->plan($data['plan']), BillingFrequency::from($data['billing_frequency']), $this->termsFrom($data));

        return redirect()->route('platform.subscriptions.show', $action->subscription()->firstOrFail())
            ->with('success', "Payment request {$action->reference} created: {$action->currency} {$action->amount}. The subscription activates when payment is confirmed.");
    }

    // ---------------------------------------------------------------- actions on a subscription

    public function upgrade(Request $request, SchoolSubscription $subscription, SubscriptionService $service): RedirectResponse
    {
        $data = $this->validatePlanRequest($request, false);
        $change = $service->requestUpgrade($request->user(), $this->school($subscription), $this->plan($data['plan']), $this->termsFrom($data));

        return back()->with('success', $change->status->value === 'applied' ? 'Plan upgraded' : "Upgrade requested: {$change->currency} {$change->prorated_amount} is due");
    }

    public function downgrade(Request $request, SchoolSubscription $subscription, SubscriptionService $service): RedirectResponse
    {
        $data = $request->validate(['plan' => ['required', 'string']]);
        $service->scheduleDowngrade($request->user(), $this->school($subscription), $this->plan($data['plan']));

        return back()->with('success', 'Downgrade scheduled for the next renewal');
    }

    public function cancelChange(Request $request, SchoolSubscription $subscription, SubscriptionChange $change, SubscriptionService $service): RedirectResponse
    {
        abort_unless($change->school_subscription_id === $subscription->id, 404);
        $service->cancelChange($request->user(), $this->school($subscription), $change);

        return back()->with('success', 'Plan change cancelled');
    }

    public function cancel(Request $request, SchoolSubscription $subscription, SubscriptionService $service): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $service->cancel($request->user(), $this->school($subscription), $data['reason']);

        return back()->with('success', 'Cancellation recorded');
    }

    public function suspend(Request $request, SchoolSubscription $subscription, SubscriptionService $service): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $service->suspend($request->user(), $this->school($subscription), $data['reason']);

        return back()->with('success', 'Subscription suspended');
    }

    public function unsuspend(Request $request, SchoolSubscription $subscription, SubscriptionService $service): RedirectResponse
    {
        $service->unsuspend($request->user(), $this->school($subscription));

        return back()->with('success', 'Suspension lifted');
    }

    public function terms(Request $request, SchoolSubscription $subscription, SubscriptionService $service): RedirectResponse
    {
        $data = $request->validate([
            'student_capacity' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'sms_allowance' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'storage_quota_mb' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'price' => ['nullable', 'regex:/^\d{1,10}(\.\d{1,2})?$/'],
        ]);
        $service->updateTerms($request->user(), $this->school($subscription), $data);

        return back()->with('success', 'Custom terms updated');
    }

    public function purchaseAddon(Request $request, SchoolSubscription $subscription, AddonPurchaseService $purchases): RedirectResponse
    {
        $data = $request->validate(['addon' => ['required', 'string'], 'quantity' => ['required', 'integer', 'min:1', 'max:1000']]);
        $addon = Addon::query()->where('public_id', $data['addon'])->firstOrFail();
        $purchase = $purchases->request($request->user(), $this->school($subscription), $addon, (int) $data['quantity']);

        return back()->with('success', "Add-on requested: {$purchase->currency} {$purchase->amount} is due");
    }

    public function removeAddon(Request $request, SchoolSubscription $subscription, SubscriptionAddon $purchase, AddonPurchaseService $purchases): RedirectResponse
    {
        abort_unless($purchase->school_subscription_id === $subscription->id, 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $purchases->remove($request->user(), $this->school($subscription), $purchase, $data['reason']);

        return back()->with('success', 'Add-on removed');
    }

    public function fulfilment(Request $request, SchoolSubscription $subscription, SubscriptionAddon $purchase, AddonPurchaseService $purchases): RedirectResponse
    {
        abort_unless($purchase->school_subscription_id === $subscription->id, 404);
        $data = $request->validate([
            'fulfilment_status' => ['required', Rule::in(['pending', 'in_progress', 'completed'])],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $purchases->updateFulfilment($request->user(), $this->school($subscription), $purchase, FulfilmentStatus::from($data['fulfilment_status']), $data['notes'] ?? null);

        return back()->with('success', 'Delivery status updated');
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<string, mixed>
     */
    private function validatePlanRequest(Request $request, bool $frequency): array
    {
        return $request->validate([
            'plan' => ['required', 'string'],
            'billing_frequency' => [$frequency ? 'required' : 'nullable', Rule::in(BillingFrequency::values())],
            'student_capacity' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'sms_allowance' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'storage_quota_mb' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'price' => ['nullable', 'regex:/^\d{1,10}(\.\d{1,2})?$/'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function termsFrom(array $data): array
    {
        return array_intersect_key($data, array_flip(['student_capacity', 'sms_allowance', 'storage_quota_mb', 'price']));
    }

    private function plan(string $publicId): SubscriptionPlan
    {
        return SubscriptionPlan::query()->where('public_id', $publicId)->firstOrFail();
    }

    private function school(SchoolSubscription $subscription): School
    {
        return $subscription->school()->firstOrFail();
    }
}
