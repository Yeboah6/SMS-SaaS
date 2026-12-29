<?php

namespace App\Http\Controllers\Platform;

use App\Enums\Onboarding\OnboardingStatus;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Enums\SchoolType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\StoreSchoolRequest;
use App\Http\Requests\Platform\SuspendSchoolRequest;
use App\Http\Requests\Platform\UpdateSchoolRequest;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Access\SchoolMembership;
use App\Models\Audit\PlatformAuditLog;
use App\Models\Platform\School;
use App\Models\Sms\SmsMessage;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Configuration\SchoolConfigurationService;
use App\Services\Onboarding\SchoolOnboardingService;
use App\Services\Platform\PlatformActivityService;
use App\Services\Platform\PlatformSettings;
use App\Services\Platform\SchoolDirectory;
use App\Services\Platform\SchoolRegistrationService;
use App\Services\Platform\SchoolStatusService;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Subscriptions\CapacityService;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Subscriptions\SmsWalletService;
use App\Services\Subscriptions\SubscriptionPresenter;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SchoolController extends Controller
{
    public function index(Request $request, SchoolDirectory $directory): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:'.implode(',', array_map(fn (SchoolStatus $s) => $s->value, SchoolStatus::cases()))],
            'type' => ['nullable', 'in:'.implode(',', array_map(fn (SchoolType $t) => $t->value, SchoolType::cases()))],
            'onboarding' => ['nullable', Rule::enum(OnboardingStatus::class)],
            'subscription' => ['nullable', 'in:'.implode(',', array_keys(SchoolDirectory::SUBSCRIPTION_FILTERS))],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'sort' => ['nullable', 'in:name,code,status,created_at'],
            'dir' => ['nullable', 'in:asc,desc'],
        ]);

        return Inertia::render('platform/schools/index', [
            'schools' => PaginatedProps::from($directory->query($filters)->paginate(15)->withQueryString(), fn (School $school): array => [
                'publicId' => $school->public_id,
                'name' => $school->name,
                'code' => $school->code,
                'domain' => $school->primaryDomain?->domain,
                'email' => $school->email,
                'phone' => $school->phone,
                'type' => $school->type->value,
                'status' => $school->status->value,
                'createdAt' => $school->created_at->toIso8601String(),
                'onboarding' => $school->onboarding ? [
                    'status' => $school->onboarding->status->value,
                    'progress' => $school->onboarding->progress(),
                    'source' => $school->onboarding->source->value,
                ] : null,
                'plan' => $school->subscription?->plan?->name ?? $school->onboarding?->selectedPlan?->name,
                'subscriptionStatus' => $school->subscription?->status->value,
            ]),
            'filters' => [
                'q' => $filters['q'] ?? '', 'status' => $filters['status'] ?? '', 'type' => $filters['type'] ?? '',
                'onboarding' => $filters['onboarding'] ?? '', 'subscription' => $filters['subscription'] ?? '',
                'from' => $filters['from'] ?? '', 'to' => $filters['to'] ?? '', 'sort' => $filters['sort'] ?? 'created_at', 'dir' => $filters['dir'] ?? 'desc',
            ],
            'options' => [
                'statuses' => array_map(fn (SchoolStatus $s) => $s->value, SchoolStatus::cases()),
                'types' => array_map(fn (SchoolType $t) => $t->value, SchoolType::cases()),
                'onboarding' => array_map(fn (OnboardingStatus $s) => $s->value, OnboardingStatus::cases()),
                'subscriptions' => array_keys(SchoolDirectory::SUBSCRIPTION_FILTERS),
            ],
            'can' => ['create' => $request->user()->can('create', School::class)],
        ]);
    }

    public function create(Request $request, PlatformSettings $settings): Response
    {
        Gate::authorize('create', School::class);

        return Inertia::render('platform/schools/create', [
            'types' => array_map(fn (SchoolType $t) => $t->value, SchoolType::cases()),
            'defaults' => ['country' => $settings->get('regional.default_country')],
            'suffix' => config('tenancy.school_domain_suffix'),
            'options' => [
                ...SchoolConfigurationService::options(),
                'adminRoles' => array_map(fn (SchoolRole $r) => $r->value, SchoolRegistrationService::ADMINISTRATOR_ROLES),
                // Trials of standard plans only; Enterprise terms are arranged from the school page afterwards.
                'plans' => $request->user()->can('manage', [SchoolSubscription::class, new School])
                    ? SubscriptionPlan::query()->active()->ordered()->where('has_custom_capacity', false)->get(['code', 'name'])->map(fn ($p) => ['value' => $p->code, 'label' => $p->name])->all()
                    : [],
            ],
        ]);
    }

    public function store(StoreSchoolRequest $request, SchoolRegistrationService $registration): RedirectResponse
    {
        $school = $registration->create($request->user(), $request->validated());

        return redirect()->route('platform.schools.show', $school)->with('success', 'School created');
    }

    public function show(Request $request, School $school, PlatformActivityService $activity, AuditLogger $audit, SchoolOnboardingService $onboarding): Response
    {
        Gate::authorize('view', $school);

        $user = $request->user();
        $school->load(['profile', 'domains']);
        $canDetails = $user->can('viewDetails', $school);

        if ($canDetails) {
            $audit->record('platform.school.details_viewed', $school, ['sections' => ['configuration', 'memberships']], $school, $user);
        }

        return Inertia::render('platform/schools/show', [
            'school' => [
                'publicId' => $school->public_id,
                'name' => $school->name,
                'code' => $school->code,
                'type' => $school->type->value,
                'status' => $school->status->value,
                'email' => $school->email,
                'phone' => $school->phone,
                'country' => $school->country,
                'region' => $school->region,
                'district' => $school->profile?->district,
                'timezone' => $school->timezone,
                'currency' => $school->currency,
                'logoUrl' => $school->profile?->logo_path ? Storage::disk((string) config('tenancy.storage.logo_disk'))->url($school->profile->logo_path) : null,
                'createdAt' => $school->created_at->toIso8601String(),
                'activatedAt' => $school->activated_at?->toIso8601String(),
                'suspendedAt' => $school->suspended_at?->toIso8601String(),
            ],
            'domains' => $school->domains->map(fn ($d): array => [
                'domain' => $d->domain, 'type' => $d->type->value, 'primary' => $d->is_primary, 'active' => $d->is_active,
                'verification' => $d->verification_status->value,
            ])->values()->all(),
            'details' => $canDetails ? $this->details($school) : null,
            'activity' => PlatformAuditLog::query()->with(['actor:id,name,email', 'school:id,name,public_id'])->where('school_id', $school->getKey())
                ->where('action', '!=', 'platform.school.details_viewed')->latest('id')->limit(10)->get()->map(fn ($log) => $activity->present($log))->all(),
            'subscription' => $this->subscription($school, $user),
            'onboarding' => $onboarding->platformSummary($school),
            'usage' => [
                // Student capacity and the active student count (numbers only, never the students), and the recorded
                // storage and SMS figures, each for users who may see them.
                'students' => $user->can('platform.subscriptions.view')
                    ? ['available' => true] + app(CapacityService::class)->summary($school)
                    : ['available' => false, 'message' => 'Student figures are visible to users with subscription access.'],
                'storage' => $user->can('platform.subscriptions.view')
                    ? ['available' => true] + array_intersect_key(app(SchoolStorageUsage::class)->summary($school), array_flip(['quotaBytes', 'usedBytes', 'percent', 'state', 'configured', 'files']))
                    : ['available' => false, 'message' => 'Storage figures are visible to users with subscription access.'],
                'sms' => $user->can('platform.sms.view') ? $this->smsUsage($school) : ['available' => false, 'message' => 'SMS figures are visible to users with SMS access.'],
            ],
            'types' => array_map(fn (SchoolType $t) => $t->value, SchoolType::cases()),
            'can' => [
                'update' => $user->can('update', $school),
                'activate' => $user->can('activate', $school) && $school->status === SchoolStatus::Onboarding,
                'suspend' => $user->can('suspend', $school) && in_array($school->status, [SchoolStatus::Active, SchoolStatus::Onboarding], true),
                'reactivate' => $user->can('reactivate', $school) && $school->status === SchoolStatus::Suspended,
                'assistOnboarding' => $user->can('assistOnboarding', $school),
            ],
            'adminRoles' => array_map(fn (SchoolRole $r) => $r->value, SchoolRegistrationService::ADMINISTRATOR_ROLES),
        ]);
    }

    /**
     * Phase 13: the school's SMS wallet and its last 30 days of texts (counts only).
     *
     * @return array<string, mixed>
     */
    private function smsUsage(School $school): array
    {
        $wallet = app(SmsWalletService::class)->breakdown($school);
        $usage = SmsMessage::query()->forSchool($school)->where('created_at', '>=', now()->subDays(30))
            ->selectRaw('COUNT(*) as messages, COALESCE(SUM(charged_credits - refunded_credits), 0) as credits')->first();

        return [
            'available' => true,
            'balance' => $wallet['balance'],
            'includedRemaining' => $wallet['includedRemaining'],
            'purchasedRemaining' => $wallet['purchasedRemaining'],
            'messages30d' => (int) ($usage->messages ?? 0),
            'credits30d' => (int) ($usage->credits ?? 0),
        ];
    }

    public function update(UpdateSchoolRequest $request, School $school, SchoolRegistrationService $registration): RedirectResponse
    {
        $registration->update($request->user(), $school, $request->validated());

        return back()->with('success', 'School updated');
    }

    public function activate(Request $request, School $school, SchoolStatusService $status): RedirectResponse
    {
        $status->activate($request->user(), $school);

        return back()->with('success', 'School activated');
    }

    public function suspend(SuspendSchoolRequest $request, School $school, SchoolStatusService $status): RedirectResponse
    {
        $status->suspend($request->user(), $school, $request->validated('reason'));

        return back()->with('success', 'School suspended');
    }

    public function reactivate(Request $request, School $school, SchoolStatusService $status): RedirectResponse
    {
        $status->reactivate($request->user(), $school, $request->string('reason')->limit(500)->toString() ?: null);

        return back()->with('success', 'School reactivated');
    }

    /**
     * Subscription summary for the school page. `available` is false until the school has a subscription.
     *
     * @return array<string, mixed>
     */
    private function subscription(School $school, User $user): array
    {
        $presenter = app(SubscriptionPresenter::class);
        $subscription = SchoolSubscription::query()->forSchool($school)->with(['school', 'plan.features'])->first();
        $can = $user->can('manage', [SchoolSubscription::class, $school]);

        if ($subscription === null) {
            return ['available' => false, 'message' => 'This school has no subscription yet.', 'summary' => null, 'entitlements' => null,
                'plans' => $can ? $presenter->selectablePlans(true) : [], 'canManage' => $can, 'canSetPrice' => $user->can('setCommercialTerms', SchoolSubscription::class)];
        }

        return ['available' => true, 'message' => null, 'summary' => $presenter->summary($subscription),
            'entitlements' => app(EntitlementService::class)->fromSubscription($subscription)->toArray(), 'plans' => [], 'canManage' => $can, 'canSetPrice' => false];
    }

    /**
     * Private school information. Only built for people with the view_details permission, and every view is audited.
     *
     * @return array<string, mixed>
     */
    private function details(School $school): array
    {
        $memberships = SchoolMembership::query()->forSchool($school)->with('user:id,name,email')->orderBy('id')->limit(100)->get();
        $roles = DB::table(config('permission.table_names.model_has_roles'))
            ->join('roles', 'roles.id', '=', config('permission.table_names.model_has_roles').'.role_id')
            ->where(config('permission.table_names.model_has_roles').'.'.config('permission.column_names.team_foreign_key'), $school->getKey())
            ->whereIn('model_id', $memberships->pluck('user_id'))
            ->get(['model_id', 'roles.name'])
            ->groupBy('model_id')
            ->map(fn ($rows) => $rows->pluck('name')->sort()->values()->all());

        $year = AcademicYear::query()->forSchool($school)->active()->first();
        $term = AcademicTerm::query()->forSchool($school)->active()->first();

        return [
            'configuration' => [
                'profile' => [
                    'motto' => $school->profile?->motto,
                    'description' => $school->profile?->description,
                    'foundedYear' => $school->profile?->founded_year,
                    'registrationNumber' => $school->profile?->registration_number,
                    'website' => $school->profile?->website,
                ],
                'settings' => $school->settings()->orderBy('category')->orderBy('setting_key')->get()->reject(fn ($s) => preg_match('/password|token|secret|key$/i', $s->setting_key))
                    ->map(fn ($s): array => ['category' => $s->category, 'key' => $s->setting_key, 'value' => $s->setting_value])->values()->all(),
                'academic' => [
                    'years' => AcademicYear::query()->forSchool($school)->count(),
                    'activeYear' => $year ? ['name' => $year->name, 'start' => $year->start_date->toDateString(), 'end' => $year->end_date->toDateString()] : null,
                    'activeTerm' => $term ? ['name' => $term->name, 'start' => $term->start_date->toDateString(), 'end' => $term->end_date->toDateString()] : null,
                ],
            ],
            'memberships' => [
                'total' => SchoolMembership::query()->forSchool($school)->count(),
                'byStatus' => SchoolMembership::query()->forSchool($school)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all(),
                'members' => $memberships->map(fn (SchoolMembership $m): array => [
                    'name' => $m->user->name,
                    'email' => $m->user->email,
                    'status' => $m->status->value,
                    'roles' => $roles[$m->user_id] ?? [],
                    'joinedAt' => $m->joined_at?->toIso8601String(),
                ])->all(),
            ],
        ];
    }
}
