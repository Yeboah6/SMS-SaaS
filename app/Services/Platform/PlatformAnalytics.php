<?php

namespace App\Services\Platform;

use App\Enums\Communication\CommunicationChannel;
use App\Enums\Communication\DeliveryStatus;
use App\Enums\MembershipStatus;
use App\Enums\Onboarding\OnboardingStatus;
use App\Enums\Onboarding\RegistrationStatus;
use App\Enums\Payments\InvoiceStatus;
use App\Enums\Payments\PaymentPurpose;
use App\Enums\Payments\PaymentStatus;
use App\Enums\Payments\RefundStatus;
use App\Enums\People\EmploymentStatus;
use App\Enums\Permission;
use App\Enums\SchoolStatus;
use App\Enums\Sms\SmsDeliveryStatus;
use App\Enums\Sms\SmsMessageStatus;
use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\Subscriptions\SmsTransactionType;
use App\Enums\Subscriptions\SubscriptionEventType;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Models\Payments\Invoice;
use App\Models\Payments\Refund;
use App\Models\Platform\School;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\User;
use App\Services\Reports\Concerns\BuildsReports;
use App\Services\Students\ActiveStudentCounter;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Tenancy\SchoolContext;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 14 platform analytics, from the platform's own tables (schools, subscriptions, SaaS payments, invoices,
 * refunds, webhook log, SMS and storage records). Aggregates only: no school's own records (students, fees, results)
 * are listed; per-school figures are counts, and the drill-down is the existing, audited platform school page.
 *
 * Revenue definitions (documented in docs/17):
 * - MRR: for every subscription that is running and paid for (active, past due, grace period), the agreed price of
 *   its current billing period (school_subscriptions.price_amount, set when a payment was confirmed) plus its active
 *   recurring add-ons (student capacity, storage: unit price × quantity), divided by the months in the billing period
 *   (monthly 1, termly config, annual 12). Trials, pending payments, expired, cancelled and suspended subscriptions
 *   add nothing. A subscription without an agreed price is counted as "unpriced" and left out; nothing is guessed.
 * - ARR = MRR × 12: the current run-rate, not last year's collections.
 * - Collections: confirmed SaaS payments (successful, partially refunded, refunded) by the date they were paid, from
 *   the payments table (one row per payment; webhook deliveries are never counted), less refunds processed by the
 *   provider. Failed, cancelled, expired and pending payments are never revenue. School fee payments (Phase 11) are
 *   in other tables and are never read here.
 */
class PlatformAnalytics
{
    use BuildsReports;

    public const SUBSCRIPTION_PURPOSES = ['initial_subscription', 'reactivation', 'renewal', 'upgrade'];

    public const RECURRING_ADDON_PURPOSES = ['student_capacity', 'storage'];

    public const CATEGORIES = [
        'schools' => ['Schools', 'Schools, registrations, onboarding and growth.'],
        'subscriptions' => ['Subscriptions', 'Subscription status, plans, renewals, upgrades and capacity.'],
        'revenue' => ['SaaS revenue', 'MRR and ARR, collections, outstanding invoices, refunds and payment activity.'],
        'usage' => ['Usage', 'Students, staff, storage, SMS, add-ons and notifications across schools.'],
        'activity' => ['Activity', 'School and platform activity over time.'],
    ];

    public function __construct(
        private readonly ActiveStudentCounter $students,
        private readonly EntitlementService $entitlements,
        private readonly SchoolContext $context,
    ) {}

    /**
     * Every platform report: category, title, description, extra permissions, controls, runner, paged.
     *
     * @return array<string, array<string, mixed>>
     */
    public function reports(): array
    {
        $billing = [Permission::PlatformBillingView];
        $period = ['from', 'to'];
        $reports = [
            'schools-status' => ['schools', 'Schools by status', 'Schools by account status and by subscription status.', [], [], fn () => $this->schoolsStatus()],
            'schools-growth' => ['schools', 'Registrations and growth', 'Registrations started and completed, schools created and onboarded, each month.', [], $period, fn ($f) => $this->growth($f)],
            'schools-onboarding' => ['schools', 'Onboarding completion', 'Onboarding by status and source, with completion and abandonment.', [], [], fn () => $this->onboarding()],
            'subscriptions-plans' => ['subscriptions', 'Subscriptions by plan', 'Each plan with its subscriptions in every status.', [], [], fn () => $this->subscriptionsByPlan()],
            'subscriptions-movements' => ['subscriptions', 'Subscription movements', 'Activations, renewals, reactivations, upgrades, downgrades, cancellations and expiries each month.', [], $period, fn ($f) => $this->movements($f)],
            'subscriptions-capacity' => ['subscriptions', 'Capacity utilisation', 'Active students against each school\'s permitted student capacity.', [], ['status'], fn ($f, $page) => $this->capacity($f, $page), true,
                ['status' => $this->options(SubscriptionStatus::cases())]],
            'revenue-mrr' => ['revenue', 'MRR and ARR', 'Monthly and annual recurring revenue by plan and billing frequency, with the definition used.', $billing, [], fn () => $this->recurringRevenue()],
            'revenue-collections' => ['revenue', 'Collections', 'Confirmed SaaS payments each month: subscriptions, recurring add-ons and one-time add-ons, less refunds.', $billing, $period, fn ($f) => $this->collections($f)],
            'revenue-by-plan' => ['revenue', 'Revenue by plan and billing frequency', 'Confirmed subscription payments by plan and billing frequency, and add-on payments by type.', $billing, $period, fn ($f) => $this->revenueByPlan($f)],
            'revenue-outstanding' => ['revenue', 'Outstanding invoices', 'SaaS invoices issued and not yet paid or cancelled.', $billing, [], fn ($f, $page) => $this->outstanding($page), true],
            'revenue-refunds' => ['revenue', 'Refunds', 'SaaS refunds requested, processing, processed and failed.', $billing, $period, fn ($f) => $this->refunds($f)],
            'revenue-gateway' => ['revenue', 'Payment gateway activity', 'Payments by provider and status, and webhook deliveries received.', $billing, $period, fn ($f) => $this->gateway($f)],
            'usage-schools' => ['usage', 'Usage by school', 'Active students, staff, accounts, storage and SMS of each school (counts only).', [], ['status'], fn ($f, $page) => $this->usage($f, $page), true,
                ['status' => $this->options(SchoolStatus::cases())]],
            'usage-addons' => ['usage', 'Add-ons', 'Active add-ons by type, and services awaiting fulfilment.', [], [], fn () => $this->addons()],
            'usage-sms' => ['usage', 'SMS usage', 'Messages and credits each month: included and purchased use, top-ups, allowances and expiry.', [Permission::PlatformSmsView], $period, fn ($f) => $this->sms($f)],
            'usage-notifications' => ['usage', 'Notifications', 'Notification deliveries of every school by channel and status.', [], $period, fn ($f) => $this->notifications($f)],
            'activity-trend' => ['activity', 'Activity trend', 'Sign-ins, recorded actions and active schools each month.', [], $period, fn ($f) => $this->activity($f)],
        ];

        return collect($reports)->map(fn (array $r, string $key) => [
            'key' => $key, 'category' => $r[0], 'title' => $r[1], 'description' => $r[2], 'permissions' => [Permission::PlatformAnalyticsView, ...$r[3]],
            'controls' => $r[4], 'run' => $r[5], 'paged' => $r[6] ?? false, 'choices' => $r[7] ?? [],
        ])->all();
    }

    public function allows(User $user, array $report): bool
    {
        return collect($report['permissions'])->every(fn (Permission $p) => $user->hasPermissionTo($p->value));
    }

    /** @return array<int, array<string, mixed>> */
    public function directory(User $user): array
    {
        $entries = collect($this->reports())->filter(fn ($r) => $this->allows($user, $r))
            ->map(fn ($r) => ['key' => $r['key'], 'category' => $r['category'], 'title' => $r['title'], 'description' => $r['description'], 'href' => "/platform/analytics/{$r['key']}"])
            ->groupBy('category');

        return collect(self::CATEGORIES)->map(fn ($c, $key) => ['key' => $key, 'title' => $c[0], 'description' => $c[1], 'reports' => ($entries[$key] ?? collect())->values()->all()])
            ->filter(fn ($c) => $c['reports'] !== [])->values()->all();
    }

    public function run(array $report, array $filters, ?array $page): array
    {
        $this->guard();

        return ($report['run'])($filters, $report['paged'] ? $page : null) + ['scope' => ['Every school on the platform']];
    }

    /**
     * Headline figures for the analytics page and the platform dashboard.
     *
     * @return array<string, mixed>
     */
    public function headline(User $user): array
    {
        $this->guard();
        $schools = School::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $subscriptions = SchoolSubscription::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $active = $this->students->activeCountsBySchool();

        return [
            'schools' => (int) $schools->sum(),
            'activeSchools' => (int) ($schools[SchoolStatus::Active->value] ?? 0),
            'subscriptions' => collect(SubscriptionStatus::cases())->mapWithKeys(fn ($s) => [$s->value => (int) ($subscriptions[$s->value] ?? 0)])->all(),
            'activeStudents' => array_sum($active),
            'revenue' => $user->hasPermissionTo(Permission::PlatformBillingView->value) ? $this->mrrSummary() : null,
        ];
    }

    /**
     * MRR and ARR per currency, with the subscriptions counted and those left out because they have no agreed price.
     *
     * @return array{currencies: array<int, array{currency: string, mrr: string, arr: string, atRisk: string}>, counted: int, unpriced: int}
     */
    public function mrrSummary(): array
    {
        $lines = $this->mrrLines();
        $priced = $lines->whereNotNull('monthly');

        return [
            'currencies' => $priced->groupBy('currency')->map(function (Collection $of, string $currency) {
                $mrr = $of->reduce(fn (BigDecimal $t, $l) => $t->plus($l['monthly']), BigDecimal::zero())->toScale(2, RoundingMode::HalfUp);
                $risk = $of->where('atRisk', true)->reduce(fn (BigDecimal $t, $l) => $t->plus($l['monthly']), BigDecimal::zero())->toScale(2, RoundingMode::HalfUp);

                return ['currency' => $currency, 'mrr' => (string) $mrr, 'arr' => (string) $mrr->multipliedBy(12)->toScale(2), 'atRisk' => (string) $risk];
            })->values()->all(),
            'counted' => $priced->count(),
            'unpriced' => $lines->whereNull('monthly')->count(),
        ];
    }

    // ------------------------------------------------------------------ schools

    private function schoolsStatus(): array
    {
        $schools = School::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $subscriptions = SchoolSubscription::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $none = School::query()->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('school_subscriptions')->whereColumn('school_subscriptions.school_id', 'schools.id'))->count();
        $rows = [
            ...array_map(fn (SchoolStatus $s) => ['group' => 'School account', 'status' => self::words($s->value), 'schools' => (int) ($schools[$s->value] ?? 0)], SchoolStatus::cases()),
            ...array_map(fn (SubscriptionStatus $s) => ['group' => 'Subscription', 'status' => $s->label(), 'schools' => (int) ($subscriptions[$s->value] ?? 0)], SubscriptionStatus::cases()),
            ['group' => 'Subscription', 'status' => 'No subscription yet', 'schools' => $none],
        ];

        return [
            'columns' => [$this->col('group', 'Status of'), $this->col('status', 'Status', 'status'), $this->col('schools', 'Schools', 'number')],
            'rows' => $rows,
            'summary' => [
                ['label' => 'Schools', 'value' => (string) (int) $schools->sum()],
                ['label' => 'Active subscriptions', 'value' => (string) (int) ($subscriptions[SubscriptionStatus::Active->value] ?? 0)],
                ['label' => 'On trial', 'value' => (string) (int) ($subscriptions[SubscriptionStatus::Trial->value] ?? 0)],
                ['label' => 'Suspended accounts', 'value' => (string) (int) ($schools[SchoolStatus::Suspended->value] ?? 0)],
                ['label' => 'Expired subscriptions', 'value' => (string) (int) ($subscriptions[SubscriptionStatus::Expired->value] ?? 0)],
            ],
            'period' => $this->period(null, null, 'Today'),
            'notes' => ['The school account status and the subscription status are separate: an active account can have an expired subscription.'],
        ];
    }

    private function growth(array $filters): array
    {
        [$from, $to, $label] = $this->monthRange($filters);
        $month = fn (string $column) => "DATE_FORMAT({$column}, '%Y-%m')";
        $between = fn ($q, string $column) => $q->whereBetween($column, [$from.' 00:00:00', $to.' 23:59:59']);
        $registrations = $between(DB::table('school_registrations'), 'created_at')->selectRaw($month('created_at').' as m, COUNT(*) as total')->groupBy('m')->pluck('total', 'm');
        $completed = $between(DB::table('school_registrations')->where('status', RegistrationStatus::Completed->value), 'completed_at')->selectRaw($month('completed_at').' as m, COUNT(*) as total')->groupBy('m')->pluck('total', 'm');
        $lapsed = $between(DB::table('school_registrations')->whereIn('status', [RegistrationStatus::Expired->value, RegistrationStatus::Cancelled->value]), 'expires_at')->selectRaw($month('expires_at').' as m, COUNT(*) as total')->groupBy('m')->pluck('total', 'm');
        $created = $between(School::query()->withTrashed(), 'created_at')->selectRaw($month('created_at').' as m, COUNT(*) as total')->groupBy('m')->pluck('total', 'm');
        $onboarded = $between(DB::table('school_onboardings')->whereNotNull('completed_at'), 'completed_at')->selectRaw($month('completed_at').' as m, COUNT(*) as total')->groupBy('m')->pluck('total', 'm');
        $abandoned = $between(DB::table('school_onboardings')->whereNotNull('abandoned_at'), 'abandoned_at')->selectRaw($month('abandoned_at').' as m, COUNT(*) as total')->groupBy('m')->pluck('total', 'm');
        $running = School::query()->withTrashed()->where('created_at', '<', $from.' 00:00:00')->count();

        $rows = $this->months($from, $to)->map(function ($m) use ($registrations, $completed, $lapsed, $created, $onboarded, $abandoned, &$running) {
            $running += (int) ($created[$m] ?? 0);

            return [
                'month' => Carbon::createFromFormat('Y-m', $m)->format('M Y'), 'registrations' => (int) ($registrations[$m] ?? 0), 'completed' => (int) ($completed[$m] ?? 0),
                'lapsed' => (int) ($lapsed[$m] ?? 0), 'created' => (int) ($created[$m] ?? 0), 'onboarded' => (int) ($onboarded[$m] ?? 0),
                'abandoned' => (int) ($abandoned[$m] ?? 0), 'cumulative' => $running,
            ];
        })->all();

        return [
            'columns' => [$this->col('month', 'Month'), $this->col('registrations', 'Registrations started', 'number'), $this->col('completed', 'Registrations completed', 'number'),
                $this->col('lapsed', 'Registrations expired or cancelled', 'number'), $this->col('created', 'Schools created', 'number'),
                $this->col('onboarded', 'Onboarding completed', 'number'), $this->col('abandoned', 'Onboarding abandoned', 'number'), $this->col('cumulative', 'Schools in total', 'number')],
            'rows' => $rows,
            'totals' => ['month' => 'Total'] + collect(['registrations', 'completed', 'lapsed', 'created', 'onboarded', 'abandoned'])->mapWithKeys(fn ($k) => [$k => array_sum(array_column($rows, $k))])->all(),
            'period' => $this->period($from, $to, $label),
            'chart' => ['type' => 'line', 'x' => 'month', 'series' => [['key' => 'created', 'label' => 'Schools created'], ['key' => 'onboarded', 'label' => 'Onboarding completed']]],
            'notes' => ['Schools created includes schools added by the platform as well as self-registrations.'],
        ];
    }

    private function onboarding(): array
    {
        $rows = DB::table('school_onboardings')->selectRaw('status, source, COUNT(*) as total')->groupBy('status', 'source')->get();
        $sources = $rows->pluck('source')->unique()->sort()->values();
        $table = array_map(function (OnboardingStatus $s) use ($rows, $sources) {
            $of = $rows->where('status', $s->value);
            $row = ['status' => $s->label()];

            foreach ($sources as $source) {
                $row['s_'.$source] = (int) $of->where('source', $source)->sum('total');
            }

            return $row + ['total' => (int) $of->sum('total')];
        }, OnboardingStatus::cases());
        $total = array_sum(array_column($table, 'total'));
        $done = (int) $rows->where('status', OnboardingStatus::Completed->value)->sum('total');
        $abandoned = (int) $rows->where('status', OnboardingStatus::Abandoned->value)->sum('total');
        $days = DB::table('school_onboardings')->whereNotNull('completed_at')->whereNotNull('started_at')
            ->selectRaw('AVG(TIMESTAMPDIFF(HOUR, started_at, completed_at)) as hours')->value('hours');

        return [
            'columns' => [$this->col('status', 'Onboarding', 'status'), ...$sources->map(fn ($s) => $this->col('s_'.$s, ucfirst(str_replace('_', ' ', $s)), 'number'))->all(), $this->col('total', 'Schools', 'number')],
            'rows' => $table,
            'summary' => [
                ['label' => 'Completion rate', 'value' => ($r = $this->rate($done, $total)) === null ? '—' : $r.' %'],
                ['label' => 'Abandonment rate', 'value' => ($r = $this->rate($abandoned, $total)) === null ? '—' : $r.' %'],
                ['label' => 'Average time to complete', 'value' => $days === null ? '—' : round(((float) $days) / 24, 1).' days'],
            ],
            'period' => $this->period(null, null, 'Today'),
        ];
    }

    // ------------------------------------------------------------ subscriptions

    private function subscriptionsByPlan(): array
    {
        $counts = SchoolSubscription::query()->selectRaw('subscription_plan_id, status, COUNT(*) as total')->groupBy('subscription_plan_id', 'status')->get()->groupBy('subscription_plan_id');
        $plans = SubscriptionPlan::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']);
        $rows = $plans->map(function ($p) use ($counts) {
            $of = $counts[$p->id] ?? collect();
            $row = ['plan' => $p->name];

            foreach (SubscriptionStatus::cases() as $s) {
                $row[$s->value] = (int) $of->filter(fn ($r) => $r->status === $s)->sum('total');
            }

            return $row + ['total' => (int) $of->sum('total')];
        })->values()->all();
        $totals = ['plan' => 'All plans'];

        foreach ([...SubscriptionStatus::values(), 'total'] as $key) {
            $totals[$key] = array_sum(array_column($rows, $key));
        }

        return [
            'columns' => [$this->col('plan', 'Plan'), ...array_map(fn (SubscriptionStatus $s) => $this->col($s->value, $s->label(), 'number'), SubscriptionStatus::cases()), $this->col('total', 'Total', 'number')],
            'rows' => $rows,
            'totals' => $totals,
            'period' => $this->period(null, null, 'Today'),
            'chart' => ['type' => 'bar', 'x' => 'plan', 'series' => [['key' => 'active', 'label' => 'Active'], ['key' => 'trial', 'label' => 'Trial']]],
        ];
    }

    private function movements(array $filters): array
    {
        [$from, $to, $label] = $this->monthRange($filters);
        $types = [
            SubscriptionEventType::TrialStarted->value => 'Trials started', SubscriptionEventType::Activated->value => 'Activated (first payment)',
            SubscriptionEventType::Renewed->value => 'Renewed', SubscriptionEventType::Reactivated->value => 'Reactivated', SubscriptionEventType::Upgraded->value => 'Upgraded',
            SubscriptionEventType::Downgraded->value => 'Downgraded', SubscriptionEventType::Cancelled->value => 'Cancelled', SubscriptionEventType::Expired->value => 'Expired',
            SubscriptionEventType::TrialExpired->value => 'Trials expired', SubscriptionEventType::Suspended->value => 'Suspended',
        ];
        $counts = DB::table('subscription_events')->whereIn('type', array_keys($types))->whereBetween('occurred_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw("DATE_FORMAT(occurred_at, '%Y-%m') as m, type, COUNT(*) as total")->groupBy('m', 'type')->get()->groupBy('m');
        $rows = $this->months($from, $to)->map(function ($m) use ($counts, $types) {
            $of = ($counts[$m] ?? collect())->pluck('total', 'type');

            return ['month' => Carbon::createFromFormat('Y-m', $m)->format('M Y')] + collect($types)->mapWithKeys(fn ($l, $t) => [$t => (int) ($of[$t] ?? 0)])->all();
        })->all();

        return [
            'columns' => [$this->col('month', 'Month'), ...collect($types)->map(fn ($l, $t) => $this->col($t, $l, 'number'))->values()->all()],
            'rows' => $rows,
            'totals' => ['month' => 'Total'] + collect($types)->mapWithKeys(fn ($l, $t) => [$t => array_sum(array_column($rows, $t))])->all(),
            'period' => $this->period($from, $to, $label),
            'chart' => ['type' => 'bar', 'x' => 'month', 'series' => [['key' => 'renewed', 'label' => 'Renewed'], ['key' => 'upgraded', 'label' => 'Upgraded'], ['key' => 'downgraded', 'label' => 'Downgraded']]],
            'notes' => ['From the subscription history (one event per change), so a renewal paid twice through repeated webhooks is still one renewal.'],
        ];
    }

    private function capacity(array $filters, ?array $page): array
    {
        $query = SchoolSubscription::query()->join('schools', 'schools.id', '=', 'school_subscriptions.school_id')->whereNull('schools.deleted_at')
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('school_subscriptions.status', $s))
            ->orderBy('schools.name')->select('school_subscriptions.*', 'schools.name as school_name', 'schools.public_id as school_public_id');
        $active = $this->students->activeCountsBySchool();
        $result = $this->pageOf($query, $page, fn ($s) => $s);
        $entitlements = $this->entitlements->fromSubscriptions(new EloquentCollection($result['rows']));

        $result['rows'] = array_map(function (SchoolSubscription $s) use ($active, $entitlements) {
            $e = $entitlements[$s->getKey()];
            $permitted = $e->studentCapacity();
            $count = (int) ($active[$s->school_id] ?? 0);

            return [
                'school' => $s->getAttribute('school_name'), 'link' => '/platform/schools/'.$s->getAttribute('school_public_id'), 'plan' => $e->planName,
                'status' => $s->status->label(), 'base' => $e->baseStudentCapacity, 'additional' => $e->additionalStudentPlaces,
                'permitted' => $permitted, 'active' => $count, 'used' => $permitted ? $this->rate($count, $permitted) : null,
            ];
        }, $result['rows']);

        return [
            'columns' => [$this->col('school', 'School'), $this->col('plan', 'Plan'), $this->col('status', 'Subscription', 'status'), $this->col('base', 'Plan capacity', 'number'),
                $this->col('additional', 'Added places', 'number'), $this->col('permitted', 'Permitted now', 'number'), $this->col('active', 'Active students', 'number'), $this->col('used', 'Used', 'percent')],
            ...$result,
            'period' => $this->period(null, null, 'Today'),
            'notes' => ['Permitted capacity is empty when the subscription grants no access (expired, cancelled, suspended) or the plan has no capacity set. Active students follow the capacity rule (active enrolment, active or suspended record).'],
        ];
    }

    // ------------------------------------------------------------------ revenue

    private function recurringRevenue(): array
    {
        $lines = $this->mrrLines();
        $plans = SubscriptionPlan::query()->pluck('name', 'id');
        $rows = $lines->groupBy(fn ($l) => $l['plan'].'|'.($l['frequency'] ?? '').'|'.$l['currency'])->map(function (Collection $of) use ($plans) {
            $first = $of->first();
            $priced = $of->whereNotNull('monthly');
            $mrr = $priced->reduce(fn (BigDecimal $t, $l) => $t->plus($l['monthly']), BigDecimal::zero())->toScale(2, RoundingMode::HalfUp);

            return [
                'plan' => $plans[$first['plan']] ?? 'Unknown plan', 'frequency' => $first['frequency'] ? BillingFrequency::from($first['frequency'])->label() : 'Not set',
                'currency' => $first['currency'], 'subscriptions' => $of->count(), 'unpriced' => $of->whereNull('monthly')->count(),
                'mrr' => (string) $mrr, 'arr' => (string) $mrr->multipliedBy(12)->toScale(2),
                'atRisk' => (string) $priced->where('atRisk', true)->reduce(fn (BigDecimal $t, $l) => $t->plus($l['monthly']), BigDecimal::zero())->toScale(2, RoundingMode::HalfUp),
            ];
        })->sortBy('plan')->values()->all();
        $summary = $this->mrrSummary();

        return [
            'columns' => [$this->col('plan', 'Plan'), $this->col('frequency', 'Billing'), $this->col('currency', 'Currency'), $this->col('subscriptions', 'Subscriptions', 'number'),
                $this->col('unpriced', 'Without an agreed price', 'number'), $this->col('mrr', 'MRR', 'money'), $this->col('arr', 'ARR', 'money'), $this->col('atRisk', 'MRR past due or in grace', 'money')],
            'rows' => $rows,
            'summary' => [
                ...collect($summary['currencies'])->flatMap(fn ($c) => [['label' => "MRR ({$c['currency']})", 'value' => $c['mrr']], ['label' => "ARR ({$c['currency']})", 'value' => $c['arr']]])->all(),
                ['label' => 'Subscriptions counted', 'value' => (string) $summary['counted']],
                ['label' => 'Left out: no agreed price', 'value' => (string) $summary['unpriced']],
            ],
            'period' => $this->period(null, null, 'Today (current billing periods)'),
            'notes' => [
                'MRR: the agreed price of each running subscription\'s current billing period (active, past due or in grace), plus its active recurring add-ons, divided by the months in the period. Trials, pending payments, expired, cancelled and suspended subscriptions add nothing.',
                'ARR = MRR × 12, the current run-rate. It is not last year\'s collections.',
                'A subscription without an agreed price (for example while plan prices are not set) is counted under "Without an agreed price" and adds nothing: no revenue is estimated.',
            ],
        ];
    }

    private function collections(array $filters): array
    {
        [$from, $to, $label] = $this->monthRange($filters);
        $kind = "CASE WHEN purpose IN ('".implode("','", self::SUBSCRIPTION_PURPOSES)."') THEN 'subscription' WHEN purpose IN ('".implode("','", self::RECURRING_ADDON_PURPOSES)."') THEN 'recurring' ELSE 'one_time' END";
        $paid = DB::table('payments')->whereIn('status', self::paidStatuses())->whereBetween('paid_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw("DATE_FORMAT(paid_at, '%Y-%m') as m, currency, {$kind} as kind, COUNT(*) as payments, SUM(amount) as amount")
            ->groupBy('m', 'currency', 'kind')->get();
        $refunded = DB::table('refunds')->where('status', RefundStatus::Processed->value)->whereBetween('processed_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw("DATE_FORMAT(processed_at, '%Y-%m') as m, currency, SUM(amount) as amount")->groupBy('m', 'currency')->get();
        $failed = DB::table('payments')->whereIn('status', [PaymentStatus::Failed->value, PaymentStatus::Cancelled->value, PaymentStatus::Expired->value])
            ->whereBetween('updated_at', [$from.' 00:00:00', $to.' 23:59:59'])->selectRaw("DATE_FORMAT(updated_at, '%Y-%m') as m, COUNT(*) as total")->groupBy('m')->pluck('total', 'm');
        $currencies = $paid->pluck('currency')->merge($refunded->pluck('currency'))->unique()->values();
        $currencies = $currencies->isEmpty() ? collect([(string) config('subscriptions.currency')]) : $currencies;
        $rows = [];

        foreach ($this->months($from, $to) as $m) {
            foreach ($currencies as $currency) {
                $of = $paid->where('m', $m)->where('currency', $currency);
                $sum = fn (string $k) => $this->moneyOf($of->where('kind', $k), $currency);
                $subscription = $sum('subscription');
                $recurring = $sum('recurring');
                $oneTime = $sum('one_time');
                $refunds = $this->moneyOf($refunded->where('m', $m)->where('currency', $currency), $currency);
                $rows[] = [
                    'month' => Carbon::createFromFormat('Y-m', $m)->format('M Y'), 'currency' => $currency, 'payments' => (int) $of->sum('payments'),
                    'subscription' => $subscription->amount(), 'recurring' => $recurring->amount(), 'oneTime' => $oneTime->amount(), 'refunds' => $refunds->amount(),
                    'net' => $subscription->plus($recurring)->plus($oneTime)->minus($refunds)->amount(), 'failed' => (int) ($failed[$m] ?? 0),
                ];
            }
        }

        $sumRows = fn (string $k) => collect($rows)->groupBy('currency')->map(fn ($of, $c) => $of->reduce(fn (Money $t, $r) => $t->plus(Money::of($r[$k], $c)), Money::zero($c))->amount())->first() ?? '0.00';

        return [
            'columns' => [$this->col('month', 'Month'), $this->col('currency', 'Currency'), $this->col('payments', 'Payments', 'number'), $this->col('subscription', 'Subscriptions', 'money'),
                $this->col('recurring', 'Recurring add-ons', 'money'), $this->col('oneTime', 'One-time add-ons and services', 'money'), $this->col('refunds', 'Refunds processed', 'money'),
                $this->col('net', 'Net collected', 'money'), $this->col('failed', 'Failed, cancelled or expired payments', 'number')],
            'rows' => $rows,
            'totals' => $currencies->count() === 1 ? ['month' => 'Total', 'currency' => $currencies->first(), 'payments' => array_sum(array_column($rows, 'payments')), 'subscription' => $sumRows('subscription'),
                'recurring' => $sumRows('recurring'), 'oneTime' => $sumRows('oneTime'), 'refunds' => $sumRows('refunds'), 'net' => $sumRows('net'), 'failed' => array_sum(array_column($rows, 'failed'))] : [],
            'period' => $this->period($from, $to, $label),
            'chart' => ['type' => 'bar', 'x' => 'month', 'money' => true, 'series' => [['key' => 'subscription', 'label' => 'Subscriptions'], ['key' => 'recurring', 'label' => 'Recurring add-ons'], ['key' => 'oneTime', 'label' => 'One-time']]],
            'notes' => [
                'Confirmed SaaS payments only (successful, later partly or fully refunded), by the date paid. Failed, cancelled, expired and pending payments are not revenue.',
                'Refunds are deducted in the month the provider processed them. Refunds still pending are not deducted.',
                'Split by what each payment was for: a renewal payment also pays for the recurring add-ons it renews, so it is counted under Subscriptions; add-ons bought during a period are counted as add-ons.',
                'School fee payments made to schools are never part of these figures.',
            ],
        ];
    }

    private function revenueByPlan(array $filters): array
    {
        [$from, $to, $label] = $this->monthRange($filters);
        $plans = SubscriptionPlan::query()->pluck('name', 'id');
        $subscriptionRows = DB::table('payments')->leftJoin('subscription_billing_actions', 'subscription_billing_actions.id', '=', 'payments.subscription_billing_action_id')
            ->whereIn('payments.status', self::paidStatuses())->whereIn('payments.purpose', self::SUBSCRIPTION_PURPOSES)
            ->whereBetween('payments.paid_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(subscription_billing_actions.payload, '$.plan_id')) as plan_id, JSON_UNQUOTE(JSON_EXTRACT(subscription_billing_actions.payload, '$.billing_frequency')) as frequency, payments.currency, COUNT(*) as payments, SUM(payments.amount) as amount, SUM(payments.refunded_amount) as refunded")
            ->groupBy('plan_id', 'frequency', 'payments.currency')->get()
            ->map(fn ($r) => [
                'item' => $plans[(int) $r->plan_id] ?? 'Plan not recorded', 'kind' => 'Subscription', 'frequency' => BillingFrequency::tryFrom((string) $r->frequency)?->label() ?? '—',
                'currency' => $r->currency, 'payments' => (int) $r->payments, 'gross' => $this->moneyValue($r->amount, $r->currency), 'refunded' => $this->moneyValue($r->refunded, $r->currency),
            ]);
        $addonRows = DB::table('payments')->whereIn('status', self::paidStatuses())->whereNotIn('purpose', self::SUBSCRIPTION_PURPOSES)
            ->whereBetween('paid_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw('purpose, currency, COUNT(*) as payments, SUM(amount) as amount, SUM(refunded_amount) as refunded')->groupBy('purpose', 'currency')->get()
            ->map(fn ($r) => [
                'item' => PaymentPurpose::tryFrom((string) $r->purpose)?->label() ?? (string) $r->purpose,
                'kind' => in_array($r->purpose, self::RECURRING_ADDON_PURPOSES, true) ? 'Recurring add-on' : 'One-time add-on or service', 'frequency' => '—',
                'currency' => $r->currency, 'payments' => (int) $r->payments, 'gross' => $this->moneyValue($r->amount, $r->currency), 'refunded' => $this->moneyValue($r->refunded, $r->currency),
            ]);
        $rows = $subscriptionRows->concat($addonRows)->map(fn ($r) => $r + ['net' => Money::of($r['gross'], $r['currency'])->minus(Money::of($r['refunded'], $r['currency']))->amount()])->values()->all();

        return [
            'columns' => [$this->col('item', 'Plan or add-on'), $this->col('kind', 'Kind'), $this->col('frequency', 'Billing'), $this->col('currency', 'Currency'),
                $this->col('payments', 'Payments', 'number'), $this->col('gross', 'Paid', 'money'), $this->col('refunded', 'Refunded so far', 'money'), $this->col('net', 'Net', 'money')],
            'rows' => $rows,
            'period' => $this->period($from, $to, $label),
            'notes' => [
                'Plan and billing frequency are those the payment was for (recorded on its billing request), not the school\'s plan today.',
                '"Refunded so far" is what has been refunded on these payments up to today.',
            ],
        ];
    }

    private function outstanding(?array $page): array
    {
        $query = Invoice::query()->whereIn('invoices.status', [InvoiceStatus::Issued->value, InvoiceStatus::Pending->value, InvoiceStatus::Overdue->value])
            ->join('schools', 'schools.id', '=', 'invoices.school_id')
            ->orderBy('invoices.due_at')->orderBy('invoices.id')
            ->select('invoices.*', 'schools.name as school_name', 'schools.public_id as school_public_id');
        $totals = (clone $query)->reorder()->toBase()->cloneWithout(['columns'])->selectRaw('invoices.currency, SUM(invoices.amount - invoices.amount_paid) as due, COUNT(*) as total')->groupBy('invoices.currency')->get();

        return [
            'columns' => [$this->col('school', 'School'), $this->col('number', 'Invoice'), $this->col('purpose', 'For'), $this->col('issued', 'Issued', 'date'), $this->col('due', 'Due', 'date'),
                $this->col('currency', 'Currency'), $this->col('amount', 'Amount', 'money'), $this->col('paid', 'Paid', 'money'), $this->col('balance', 'Balance', 'money'),
                $this->col('status', 'Status', 'status')],
            ...$this->pageOf($query, $page, fn (Invoice $i) => [
                'school' => $i->getAttribute('school_name'), 'link' => '/platform/schools/'.$i->getAttribute('school_public_id'), 'number' => $i->number ?? $i->public_id,
                'purpose' => PaymentPurpose::tryFrom((string) ($i->purpose?->value ?? $i->purpose))?->label(), 'issued' => $i->issued_at?->toDateString(), 'due' => $i->due_at?->toDateString(),
                'currency' => $i->currency, 'amount' => (string) $i->amount, 'paid' => (string) $i->amount_paid, 'balance' => Money::of((string) $i->amount, $i->currency)->minus(Money::of((string) $i->amount_paid, $i->currency))->amount(),
                'status' => $i->status?->label() ?? (string) $i->status,
            ]),
            'summary' => $totals->map(fn ($t) => ['label' => "Outstanding ({$t->currency}, {$t->total} invoices)", 'value' => $this->moneyValue($t->due, $t->currency)])->all(),
            'period' => $this->period(null, null, 'Today'),
            'notes' => ['Invoices awaiting payment confirmation stay outstanding until the provider confirms the payment.'],
        ];
    }

    private function refunds(array $filters): array
    {
        [$from, $to, $label] = $this->monthRange($filters);
        $refunds = Refund::query()->whereBetween('refunds.created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->join('schools', 'schools.id', '=', 'refunds.school_id')->orderByDesc('refunds.created_at')
            ->select('refunds.*', 'schools.name as school_name', 'schools.public_id as school_public_id')->limit((int) config('reports.export_max_rows') + 1)->get();
        $by = fn (RefundStatus $s) => $refunds->filter(fn ($r) => $r->status === $s);

        return [
            'columns' => [$this->col('requested', 'Requested', 'date'), $this->col('school', 'School'), $this->col('provider', 'Provider'), $this->col('amount', 'Amount', 'money'),
                $this->col('currency', 'Currency'), $this->col('status', 'Status', 'status'), $this->col('processed', 'Processed', 'date')],
            'rows' => $refunds->map(fn (Refund $r) => [
                'requested' => $r->created_at?->toDateString(), 'school' => $r->getAttribute('school_name'), 'link' => '/platform/schools/'.$r->getAttribute('school_public_id'),
                'provider' => $r->provider, 'amount' => (string) $r->amount, 'currency' => $r->currency, 'status' => self::words((string) ($r->status?->value ?? $r->status)),
                'processed' => $r->processed_at?->toDateString(),
            ])->all(),
            'summary' => collect(RefundStatus::cases())->map(fn ($s) => ['label' => self::words($s->value), 'value' => (string) $by($s)->count()])->all(),
            'period' => $this->period($from, $to, $label),
            'notes' => ['Only processed refunds reduce collections.'],
        ];
    }

    private function gateway(array $filters): array
    {
        [$from, $to, $label] = $this->monthRange($filters);
        $payments = DB::table('payments')->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw("COALESCE(provider, 'none') as provider, status, COUNT(*) as total")->groupBy('provider', 'status')->get();
        $webhooks = DB::table('payment_webhook_events')->whereBetween('received_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw('provider, status, SUM(signature_valid = 0) as invalid, COUNT(*) as total')->groupBy('provider', 'status')->get();
        $rows = [];

        foreach ($payments->groupBy('provider') as $provider => $of) {
            $row = ['source' => 'Payments', 'provider' => $provider === 'none' ? 'Not started' : ucfirst($provider)];

            foreach (PaymentStatus::cases() as $s) {
                $row[$s->value] = (int) $of->where('status', $s->value)->sum('total');
            }

            $rows[] = $row + ['total' => (int) $of->sum('total')];
        }

        $webhookRows = $webhooks->groupBy('provider')->map(fn ($of, $provider) => [
            'provider' => ucfirst((string) $provider), 'received' => (int) $of->sum('total'), 'invalid' => (int) $of->sum('invalid'),
            'processed' => (int) $of->where('status', 'processed')->sum('total'), 'ignored' => (int) $of->whereIn('status', ['ignored', 'unmatched'])->sum('total'),
            'failed' => (int) $of->whereIn('status', ['failed', 'rejected'])->sum('total'),
        ])->values();

        return [
            'columns' => [$this->col('source', 'Record'), $this->col('provider', 'Provider'), ...array_map(fn (PaymentStatus $s) => $this->col($s->value, $s->label(), 'number'), PaymentStatus::cases()), $this->col('total', 'Total', 'number')],
            'rows' => $rows,
            'summary' => $webhookRows->flatMap(fn ($w) => [
                ['label' => "{$w['provider']} webhooks received", 'value' => (string) $w['received']],
                ['label' => "{$w['provider']} webhooks rejected or failed", 'value' => (string) ($w['failed'] + $w['invalid'])],
            ])->all(),
            'period' => $this->period($from, $to, $label),
            'notes' => [
                'Payments by the date they were started. A payment is successful only after the platform verified it with the provider.',
                'Webhook deliveries are a log of what providers sent; repeated deliveries of one event are recorded but never counted as payments.',
            ],
        ];
    }

    // -------------------------------------------------------------------- usage

    private function usage(array $filters, ?array $page): array
    {
        $query = School::query()->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->orderBy('name')
            ->select(['id', 'public_id', 'name', 'status']);
        $result = $this->pageOf($query, $page, fn ($s) => $s);
        $ids = array_map(fn ($s) => $s->id, $result['rows']) ?: [0];
        $active = $this->students->activeCountsBySchool();
        $employed = array_map(fn (EmploymentStatus $s) => $s->value, array_filter(EmploymentStatus::cases(), fn ($s) => $s->isEmployed()));
        $staff = DB::table('staff_members')->whereIn('school_id', $ids)->whereNull('deleted_at')->whereIn('employment_status', $employed)->groupBy('school_id')->selectRaw('school_id, COUNT(*) as total')->pluck('total', 'school_id');
        $members = DB::table('school_memberships')->whereIn('school_id', $ids)->where('status', MembershipStatus::Active->value)->groupBy('school_id')->selectRaw('school_id, COUNT(*) as total')->pluck('total', 'school_id');
        $storage = DB::table('stored_files')->whereIn('school_id', $ids)->whereNull('deleted_at')->groupBy('school_id')->selectRaw('school_id, SUM(size_bytes) as bytes')->pluck('bytes', 'school_id');
        $sms = DB::table('sms_messages')->whereIn('school_id', $ids)->where('created_at', '>=', now()->subDays(30))->groupBy('school_id')->selectRaw('school_id, COUNT(*) as total')->pluck('total', 'school_id');
        $wallets = DB::table('sms_wallets')->whereIn('school_id', $ids)->pluck('balance', 'school_id');
        $addons = DB::table('subscription_addons')->whereIn('school_id', $ids)->where('status', 'active')->groupBy('school_id')->selectRaw('school_id, COUNT(*) as total')->pluck('total', 'school_id');
        $subscriptions = SchoolSubscription::query()->whereIn('school_id', $ids)->with('plan')->get()->keyBy('school_id');
        $quotas = $this->entitlements->fromSubscriptions($subscriptions->values());

        $result['rows'] = array_map(function ($s) use ($active, $staff, $members, $storage, $sms, $wallets, $addons, $subscriptions, $quotas) {
            $sub = $subscriptions[$s->id] ?? null;
            $quota = $sub ? $quotas[$sub->getKey()]->storageQuotaMb() : null;

            return [
                'school' => $s->name, 'link' => '/platform/schools/'.$s->public_id, 'status' => self::words((string) ($s->status?->value ?? $s->status)), 'plan' => $sub?->plan?->name,
                'students' => (int) ($active[$s->id] ?? 0), 'staff' => (int) ($staff[$s->id] ?? 0), 'accounts' => (int) ($members[$s->id] ?? 0),
                'storage' => round(((int) ($storage[$s->id] ?? 0)) / 1048576, 1), 'quota' => $quota === null ? 'Not configured' : $quota.' MB',
                'sms' => (int) ($sms[$s->id] ?? 0), 'credits' => (int) ($wallets[$s->id] ?? 0), 'addons' => (int) ($addons[$s->id] ?? 0),
            ];
        }, $result['rows']);

        return [
            'columns' => [$this->col('school', 'School'), $this->col('status', 'Account', 'status'), $this->col('plan', 'Plan'), $this->col('students', 'Active students', 'number'),
                $this->col('staff', 'Staff employed', 'number'), $this->col('accounts', 'Active accounts', 'number'), $this->col('storage', 'Storage used (MB)', 'number'),
                $this->col('quota', 'Storage'), $this->col('sms', 'SMS (30 days)', 'number'), $this->col('credits', 'SMS credits', 'number'), $this->col('addons', 'Active add-ons', 'number')],
            ...$result,
            'summary' => [
                ['label' => 'Active students (all schools)', 'value' => (string) array_sum($active)],
                ['label' => 'Storage used (all schools)', 'value' => round(((int) DB::table('stored_files')->whereNull('deleted_at')->sum('size_bytes')) / 1048576, 1).' MB'],
            ],
            'period' => $this->period(null, null, 'Today'),
            'notes' => ['Counts only: no student, staff or file details are shown. Storage without a configured plan quota is "Not configured", never unlimited.'],
        ];
    }

    private function addons(): array
    {
        $active = DB::table('subscription_addons')->where('status', 'active')->groupBy('type')
            ->selectRaw('type, COUNT(DISTINCT school_id) as schools, SUM(quantity) as quantity, SUM(COALESCE(units, 0)) as units')->get()->keyBy('type');
        $pending = DB::table('subscription_addons')->where('status', 'active')->whereIn('fulfilment_status', ['pending', 'scheduled', 'in_progress'])
            ->groupBy('type')->selectRaw('type, COUNT(*) as total')->pluck('total', 'type');
        $rows = array_map(fn (AddonType $t) => [
            'type' => $t->label(), 'kind' => $t->isRecurring() ? 'Recurring' : ($t->isService() ? 'Service' : 'One-time'),
            'schools' => (int) ($active[$t->value]->schools ?? 0), 'quantity' => (int) ($active[$t->value]->quantity ?? 0),
            'units' => $t->hasUnits() ? (int) ($active[$t->value]->units ?? 0).' '.($t->unitLabel() ?? '') : '—',
            'pending' => $t->isService() ? (int) ($pending[$t->value] ?? 0) : null,
        ], AddonType::cases());

        return [
            'columns' => [$this->col('type', 'Add-on'), $this->col('kind', 'Kind'), $this->col('schools', 'Schools', 'number'), $this->col('quantity', 'Quantity', 'number'),
                $this->col('units', 'Units'), $this->col('pending', 'Awaiting fulfilment', 'number')],
            'rows' => $rows,
            'period' => $this->period(null, null, 'Active today'),
            'notes' => ['SMS credit top-ups are added to the school\'s SMS wallet when paid; their credits are in the SMS usage report.'],
        ];
    }

    private function sms(array $filters): array
    {
        [$from, $to, $label] = $this->monthRange($filters);
        $range = [$from.' 00:00:00', $to.' 23:59:59'];
        $messages = DB::table('sms_messages')->whereBetween('created_at', $range)
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as m, COUNT(*) as messages, SUM(status = ?) as submitted, SUM(status = ?) as failed, SUM(delivery_status = ?) as delivered",
                [SmsMessageStatus::Submitted->value, SmsMessageStatus::Failed->value, SmsDeliveryStatus::Delivered->value])
            ->groupBy('m')->get()->keyBy('m');
        $ledger = DB::table('sms_wallet_transactions')->whereBetween('created_at', $range)
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as m, type, SUM(credits) as credits, SUM(included_credits) as included")->groupBy('m', 'type')->get()->groupBy('m');

        $rows = $this->months($from, $to)->map(function ($m) use ($messages, $ledger) {
            $of = ($ledger[$m] ?? collect())->keyBy('type');
            $c = fn (SmsTransactionType $t, string $k = 'credits') => (int) ($of[$t->value]->{$k} ?? 0);
            $used = -($c(SmsTransactionType::Consumption) + $c(SmsTransactionType::Refund));
            $usedIncluded = -($c(SmsTransactionType::Consumption, 'included') + $c(SmsTransactionType::Refund, 'included'));

            return [
                'month' => Carbon::createFromFormat('Y-m', $m)->format('M Y'), 'messages' => (int) ($messages[$m]->messages ?? 0), 'submitted' => (int) ($messages[$m]->submitted ?? 0),
                'delivered' => (int) ($messages[$m]->delivered ?? 0), 'failed' => (int) ($messages[$m]->failed ?? 0),
                'usedIncluded' => $usedIncluded, 'usedPurchased' => $used - $usedIncluded, 'topUps' => $c(SmsTransactionType::TopUp),
                'allowance' => $c(SmsTransactionType::Allowance), 'expired' => -$c(SmsTransactionType::Expiry),
            ];
        })->all();

        return [
            'columns' => [$this->col('month', 'Month'), $this->col('messages', 'Messages', 'number'), $this->col('submitted', 'Accepted by provider', 'number'),
                $this->col('delivered', 'Delivery confirmed', 'number'), $this->col('failed', 'Failed', 'number'), $this->col('usedIncluded', 'Included credits used', 'number'),
                $this->col('usedPurchased', 'Purchased credits used', 'number'), $this->col('topUps', 'Credits bought (top-ups)', 'number'),
                $this->col('allowance', 'Allowance granted', 'number'), $this->col('expired', 'Included credits expired', 'number')],
            'rows' => $rows,
            'totals' => ['month' => 'Total'] + collect(['messages', 'submitted', 'delivered', 'failed', 'usedIncluded', 'usedPurchased', 'topUps', 'allowance', 'expired'])->mapWithKeys(fn ($k) => [$k => array_sum(array_column($rows, $k))])->all(),
            'summary' => [['label' => 'SMS credits held by schools', 'value' => (string) (int) DB::table('sms_wallets')->sum('balance')]],
            'period' => $this->period($from, $to, $label),
            'chart' => ['type' => 'bar', 'x' => 'month', 'series' => [['key' => 'usedIncluded', 'label' => 'Included used'], ['key' => 'usedPurchased', 'label' => 'Purchased used']]],
            'notes' => ['Accepted by provider is not delivery: only a delivery report confirms delivery. Included credits expire at term end; purchased credits never expire.'],
        ];
    }

    private function notifications(array $filters): array
    {
        [$from, $to, $label] = $this->monthRange($filters);
        $counts = DB::table('notification_deliveries')->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw('channel, status, COUNT(*) as total')->groupBy('channel', 'status')->get();
        $rows = array_map(function (CommunicationChannel $c) use ($counts) {
            $of = $counts->where('channel', $c->value);
            $row = ['channel' => $c->label()];

            foreach (DeliveryStatus::cases() as $s) {
                $row[$s->value] = (int) $of->where('status', $s->value)->sum('total');
            }

            return $row + ['total' => (int) $of->sum('total'), 'failureRate' => $this->rate($row['failed'], $row['sent'] + $row['failed'])];
        }, CommunicationChannel::cases());

        return [
            'columns' => [$this->col('channel', 'Channel'), ...array_map(fn (DeliveryStatus $s) => $this->col($s->value, $s->label(), 'number'), DeliveryStatus::cases()),
                $this->col('total', 'Total', 'number'), $this->col('failureRate', 'Failure rate', 'percent')],
            'rows' => $rows,
            'period' => $this->period($from, $to, $label),
            'notes' => ['E-mail "sent" means handed to the mail transport, not proof of arrival.'],
        ];
    }

    // ----------------------------------------------------------------- activity

    private function activity(array $filters): array
    {
        [$from, $to, $label] = $this->monthRange($filters);
        $range = [$from.' 00:00:00', $to.' 23:59:59'];
        $school = DB::table('school_audit_logs')->whereBetween('created_at', $range)
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as m, COUNT(*) as actions, SUM(action = 'auth.login') as logins, COUNT(DISTINCT school_id) as schools")
            ->groupBy('m')->get()->keyBy('m');
        $platform = DB::table('platform_audit_logs')->whereBetween('created_at', $range)->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as m, COUNT(*) as total")->groupBy('m')->pluck('total', 'm');
        $students = DB::table('students')->whereBetween('created_at', $range)->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as m, COUNT(*) as total")->groupBy('m')->pluck('total', 'm');
        $rows = $this->months($from, $to)->map(fn ($m) => [
            'month' => Carbon::createFromFormat('Y-m', $m)->format('M Y'), 'schools' => (int) ($school[$m]->schools ?? 0), 'logins' => (int) ($school[$m]->logins ?? 0),
            'actions' => (int) ($school[$m]->actions ?? 0), 'platform' => (int) ($platform[$m] ?? 0), 'students' => (int) ($students[$m] ?? 0),
        ])->all();

        return [
            'columns' => [$this->col('month', 'Month'), $this->col('schools', 'Schools with activity', 'number'), $this->col('logins', 'School sign-ins', 'number'),
                $this->col('actions', 'Recorded school actions', 'number'), $this->col('platform', 'Platform actions', 'number'), $this->col('students', 'Student records added', 'number')],
            'rows' => $rows,
            'totals' => ['month' => 'Total'] + collect(['logins', 'actions', 'platform', 'students'])->mapWithKeys(fn ($k) => [$k => array_sum(array_column($rows, $k))])->all(),
            'period' => $this->period($from, $to, $label),
            'chart' => ['type' => 'line', 'x' => 'month', 'series' => [['key' => 'schools', 'label' => 'Schools with activity'], ['key' => 'logins', 'label' => 'Sign-ins']]],
            'notes' => ['School sign-ins are recorded from Phase 14 onwards.'],
        ];
    }

    // ------------------------------------------------------------------ helpers

    /**
     * One line per running subscription: its monthly amount (null when it has no agreed price) and currency.
     *
     * @return Collection<int, array{plan: int, frequency: string|null, currency: string, monthly: BigDecimal|null, atRisk: bool}>
     */
    private function mrrLines(): Collection
    {
        $running = [SubscriptionStatus::Active->value, SubscriptionStatus::PastDue->value, SubscriptionStatus::GracePeriod->value];
        $subscriptions = SchoolSubscription::query()->whereIn('status', $running)
            ->get(['id', 'school_id', 'subscription_plan_id', 'status', 'billing_frequency', 'currency', 'price_amount']);
        $addons = SubscriptionAddon::query()->whereIn('school_subscription_id', $subscriptions->modelKeys() ?: [0])->active()
            ->whereIn('type', [AddonType::StudentCapacity->value, AddonType::Storage->value])
            ->get(['school_subscription_id', 'quantity', 'unit_price', 'currency', 'billing_frequency'])->groupBy('school_subscription_id');

        return $subscriptions->map(function (SchoolSubscription $s) use ($addons) {
            $frequency = $s->billing_frequency;
            $monthly = null;

            if ($frequency !== null && $s->price_amount !== null) {
                $monthly = BigDecimal::of((string) $s->price_amount)->dividedBy($frequency->months(), 6, RoundingMode::HalfUp);

                foreach ($addons[$s->getKey()] ?? [] as $addon) {
                    // An add-on without a price, or priced in another currency, is not added (never converted).
                    if ($addon->unit_price === null || ($addon->currency !== null && $addon->currency !== $s->currency)) {
                        continue;
                    }

                    $months = ($addon->billing_frequency ?? $frequency)->months();
                    $monthly = $monthly->plus(BigDecimal::of((string) $addon->unit_price)->multipliedBy((int) $addon->quantity)->dividedBy($months, 6, RoundingMode::HalfUp));
                }
            }

            return [
                'plan' => (int) $s->subscription_plan_id, 'frequency' => $frequency?->value, 'currency' => (string) $s->currency, 'monthly' => $monthly,
                'atRisk' => $s->status !== SubscriptionStatus::Active,
            ];
        })->values();
    }

    /** "past_due" → "Past due". */
    private static function words(string $value): string
    {
        return ucfirst(str_replace('_', ' ', $value));
    }

    /** @return array<int, string> */
    private static function paidStatuses(): array
    {
        return [PaymentStatus::Successful->value, PaymentStatus::PartiallyRefunded->value, PaymentStatus::Refunded->value];
    }

    /**
     * From/to dates of a month-based report; the last 12 months by default.
     *
     * @return array{0: string, 1: string, 2: string|null}
     */
    private function monthRange(array $filters): array
    {
        $to = $filters['to'] ?? Carbon::today()->toDateString();
        $from = $filters['from'] ?? Carbon::parse($to)->subMonths(11)->startOfMonth()->toDateString();

        return [$from, $to, empty($filters['from']) && empty($filters['to']) ? 'Last 12 months' : null];
    }

    /** @return Collection<int, string> "Y-m" of every month from $from to $to */
    private function months(string $from, string $to): Collection
    {
        $months = collect();

        for ($m = Carbon::parse($from)->startOfMonth(); $m->lte(Carbon::parse($to)); $m->addMonth()) {
            $months->push($m->format('Y-m'));
        }

        return $months;
    }

    private function moneyValue(mixed $sum, string $currency): string
    {
        return Money::of(is_numeric($sum) ? (string) $sum : '0', $currency)->round()->amount();
    }

    private function moneyOf(Collection $rows, string $currency): Money
    {
        return $rows->reduce(fn (Money $t, $r) => $t->plus(Money::of(is_numeric($r->amount) ? (string) $r->amount : '0', $currency)->round()), Money::zero($currency));
    }

    /** Platform reports read every school: only in the platform context. */
    private function guard(): void
    {
        abort_unless($this->context->isPlatform(), 403);
    }

    /**
     * @param  array<int, \UnitEnum>  $cases
     * @return array<int, array{value: string, label: string}>
     */
    private function options(array $cases): array
    {
        return array_map(fn ($c) => ['value' => $c->value, 'label' => method_exists($c, 'label') ? $c->label() : ucfirst((string) $c->value)], $cases);
    }
}
