<?php

namespace App\Services\Platform;

use App\Enums\EducationLevel;
use App\Enums\NotificationCategory;
use App\Enums\Onboarding\OnboardingSource;
use App\Enums\Onboarding\OnboardingStep;
use App\Enums\Onboarding\PlanOption;
use App\Enums\SchoolCategory;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Enums\SchoolType;
use App\Enums\SettingValueType;
use App\Enums\Subscriptions\BillingFrequency;
use App\Models\Platform\School;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\InvitationService;
use App\Services\Authorization\PermissionSynchroniser;
use App\Services\Authorization\SchoolMembershipService;
use App\Services\Onboarding\SchoolDomainService;
use App\Services\Onboarding\SchoolOnboardingService;
use App\Services\Subscriptions\SubscriptionService;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Creates schools. Platform creation (create) and public registration (registerFromPublic) go through the same
 * provision() step: the school in the `onboarding` state, its primary subdomain, its own system roles, profile,
 * default settings and onboarding record, in one transaction. Identity updates by the platform live here too.
 */
class SchoolRegistrationService
{
    /** Roles a school's first administrator can hold: both carry every school permission (subscription and billing included). */
    public const ADMINISTRATOR_ROLES = [SchoolRole::Proprietor, SchoolRole::Headteacher];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly PlatformSettings $settings,
        private readonly PermissionSynchroniser $roles,
        private readonly PlatformNotifier $notifier,
        private readonly AuditLogger $audit,
        private readonly SchoolDomainService $domains,
        private readonly SchoolOnboardingService $onboarding,
        private readonly SchoolMembershipService $memberships,
    ) {}

    /**
     * Platform creation. The administrator, when given, is invited through the normal invitation workflow (an existing
     * account must still accept it); a plan, when given, starts its free trial through the subscription service.
     *
     * @param  array<string, mixed>  $data  validated by StoreSchoolRequest
     */
    public function create(User $actor, array $data): School
    {
        Gate::forUser($actor)->authorize('create', School::class);

        $administratorEmail = isset($data['admin_email']) ? strtolower(trim($data['admin_email'])) : null;

        $school = $this->context->runAsPlatform(fn (): School => DB::transaction(fn (): School => $this->provision([
            ...$data,
            'subdomain' => $data['slug'],
            'ownership' => $data['type'],
        ], OnboardingSource::Platform, null, null, administratorEmail: $administratorEmail)));

        $this->context->runAsPlatform(function () use ($actor, $school): void {
            $this->audit->record('platform.school.created', $school, ['slug' => $school->slug, 'code' => $school->code], $school, $actor);
            $this->notifier->notify(
                NotificationCategory::SchoolRegistration,
                'New school registered',
                "{$school->name} was created and is waiting to be activated.",
                '/platform/schools/'.$school->public_id,
            );
        });

        if ($administratorEmail !== null) {
            $this->inviteAdministrator($actor, $school, $administratorEmail, SchoolRole::from($data['admin_role'] ?? SchoolRole::Proprietor->value));
        }

        if (! empty($data['plan'])) {
            $plan = SubscriptionPlan::query()->where('code', $data['plan'])->firstOrFail();
            $this->context->runAsPlatform(fn () => app(SubscriptionService::class)->startTrial($actor, $school, $plan));
            $this->context->runAs($school, fn () => $this->onboarding->recordPlanSelection($actor, $plan, PlanOption::Trial, null, bySchool: false));
        }

        return $school;
    }

    /**
     * (Re)sends the administrator invitation of a school, through InvitationService (platform.schools.manage).
     */
    public function inviteAdministrator(User $actor, School $school, string $email, SchoolRole $role): void
    {
        if (! in_array($role, self::ADMINISTRATOR_ROLES, true)) {
            throw new \InvalidArgumentException('Unsupported administrator role.');
        }

        $roleModel = $this->schoolRole($school, $role);
        $url = $this->domains->schoolUrl($school) ?? throw new \RuntimeException('The school has no active address.');

        $this->context->runAsPlatform(fn () => app(InvitationService::class)->inviteForSchool($actor, $school, $email, $roleModel, $url));

        $this->context->runAs($school, function () use ($email): void {
            $this->onboarding->current()?->forceFill(['administrator_email' => strtolower(trim($email))])->save();
        });
    }

    /**
     * Public registration, after the administrator confirmed the email address (and signed in when the account already
     * existed). The person becomes a member of the new school with the chosen administrator role.
     *
     * @param  array<string, mixed>  $data  the registration payload (validated when it was submitted)
     */
    public function registerFromPublic(array $data, User $founder): School
    {
        $plan = isset($data['plan']) ? SubscriptionPlan::query()->where('code', $data['plan'])->first() : null;
        $option = PlanOption::tryFrom((string) ($data['plan_option'] ?? ''));

        $school = $this->context->runAsPlatform(fn (): School => DB::transaction(fn (): School => $this->provision(
            [...$data, 'code' => $this->generateCode()],
            OnboardingSource::SelfRegistration,
            $founder,
            SchoolRole::from($data['admin_role']),
            [OnboardingStep::School, OnboardingStep::Administrator, OnboardingStep::Identity],
            ['plan' => $plan, 'option' => $option, 'frequency' => BillingFrequency::tryFrom((string) ($data['billing_frequency'] ?? ''))],
            strtolower($founder->email),
        )));

        $this->context->runAsPlatform(function () use ($founder, $school): void {
            $this->audit->record('school.registered', $school, ['slug' => $school->slug, 'source' => OnboardingSource::SelfRegistration->value, 'administrator_id' => $founder->getKey()], $school, $founder);
            $this->notifier->notify(
                NotificationCategory::SchoolRegistration,
                'New school registered',
                "{$school->name} registered itself and is setting up.",
                '/platform/schools/'.$school->public_id,
            );
        });

        return $school;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, OnboardingStep>  $completed
     * @param  array<string, mixed>  $selection
     */
    private function provision(array $data, OnboardingSource $source, ?User $founder, ?SchoolRole $founderRole, array $completed = [], array $selection = [], ?string $administratorEmail = null): School
    {
        $label = strtolower((string) $data['subdomain']);

        // A label taken since the registration form was filled in is replaced by a free variant (changeable later).
        if ($source === OnboardingSource::SelfRegistration && $this->domains->problem($label) !== null) {
            $label = $this->domains->suggest($label);
        }

        $school = School::create([
            'name' => trim($data['name']),
            'slug' => $this->uniqueSlug($label),
            'code' => $data['code'],
            'type' => SchoolType::from($data['ownership']),
            'status' => SchoolStatus::Onboarding,
            'email' => strtolower(trim($data['email'])),
            'phone' => $data['phone'] ?? null,
            'address_line' => $data['address_line'] ?? null,
            'city' => $data['city'] ?? null,
            'country' => strtoupper($data['country']),
            'region' => $data['region'] ?? null,
            'timezone' => $this->settings->get('general.default_timezone'),
            'currency' => $this->settings->get('general.default_currency'),
        ]);

        $this->domains->assignInitial($school, $label);
        $this->roles->schoolRoles($school);

        $this->context->runAs($school, function () use ($school, $data, $source, $founder, $founderRole, $completed, $selection, $administratorEmail): void {
            $school->profile()->create([
                'category' => SchoolCategory::tryFrom((string) ($data['category'] ?? '')),
                'education_levels' => array_values(array_filter((array) ($data['education_levels'] ?? []), fn ($l) => EducationLevel::tryFrom((string) $l) !== null)) ?: null,
                'district' => $data['district'] ?? null,
                'website' => $data['website'] ?? null,
            ]);
            $school->settings()->create([
                'category' => 'general',
                'setting_key' => 'locale',
                'setting_value' => (string) $this->settings->get('regional.default_locale'),
                'value_type' => SettingValueType::String,
            ]);

            if ($founder !== null && $founderRole !== null) {
                $membership = $this->memberships->invite($founder);
                $this->memberships->activate($membership, $founder);
                $founder->assignRole($this->schoolRole($school, $founderRole));
                $this->audit->record('school.administrator_assigned', $membership, ['user_id' => $founder->getKey(), 'role' => $founderRole->value], $school, $founder);
            }

            $this->onboarding->start($school, $source, $founder, $completed, $selection, $administratorEmail);
        });

        return $school;
    }

    private function schoolRole(School $school, SchoolRole $role): Role
    {
        return Role::query()->where('name', $role->value)->where('guard_name', config('access.guard'))
            ->where(config('permission.column_names.team_foreign_key'), $school->getKey())->firstOrFail();
    }

    private function uniqueSlug(string $label): string
    {
        $slug = $label;

        for ($i = 2; School::query()->withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = substr($label, 0, 55).'-'.$i;
        }

        return $slug;
    }

    private function generateCode(): string
    {
        do {
            $code = 'SCH-'.strtoupper(Str::random(6));
        } while (School::query()->withTrashed()->where('code', $code)->exists());

        return $code;
    }

    /**
     * Updates contact and location details. Academic, financial and membership data are not editable here.
     *
     * @param  array{name: string, email: string, phone: string|null, type: string, country: string, region: string|null, district: string|null}  $data
     */
    public function update(User $actor, School $school, array $data): School
    {
        Gate::forUser($actor)->authorize('update', $school);

        $this->context->runAsPlatform(function () use ($actor, $school, $data): void {
            DB::transaction(function () use ($actor, $school, $data): void {
                $school->fill([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'phone' => $data['phone'] ?? null,
                    'type' => SchoolType::from($data['type']),
                    'country' => strtoupper($data['country']),
                    'region' => $data['region'] ?? null,
                ]);
                $changed = array_keys($school->getDirty());

                $school->save();

                $district = $data['district'] ?? null;
                $profile = $this->context->runAs($school, fn () => $school->profile()->firstOrCreate([], ['district' => $district]));

                if ($profile->wasRecentlyCreated ? $district !== null : $profile->district !== $district) {
                    if (! $profile->wasRecentlyCreated) {
                        $this->context->runAs($school, fn () => $profile->forceFill(['district' => $district])->save());
                    }

                    $changed[] = 'district';
                }

                if ($changed !== []) {
                    $this->audit->record('platform.school.updated', $school, ['fields' => $changed], $school, $actor);
                }
            });
        });

        return $school;
    }
}
