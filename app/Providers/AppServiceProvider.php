<?php

namespace App\Providers;

use App\Contracts\Subscriptions\ActiveEnrolmentCounter;
use App\Contracts\Subscriptions\PaymentOutcomeReceiver;
use App\Http\Responses\LoginResponse;
use App\Models\Payments\Invoice;
use App\Models\Payments\Payment;
use App\Models\Payments\Receipt;
use App\Models\Platform\School;
use App\Models\Platform\SupportTicket;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\User;
use App\Observers\BillingActionObserver;
use App\Policies\CataloguePolicy;
use App\Policies\PaymentPolicy;
use App\Policies\PlatformUserPolicy;
use App\Policies\SchoolPolicy;
use App\Policies\SchoolSubscriptionPolicy;
use App\Policies\SupportTicketPolicy;
use App\Services\Authorization\SchoolMembershipService;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\Payments\PaymentSettings;
use App\Services\Platform\PlatformSettings;
use App\Services\Sms\Providers\FakeSmsOutbox;
use App\Services\Students\ActiveStudentCounter;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Subscriptions\PaymentOutcomeHandler;
use App\Services\Tenancy\SchoolContext;
use App\Services\Tenancy\TenantResolver;
use App\Support\FieldNames;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator as ValidatorFactory;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: one instance per request or queued job, never shared between them.
        $this->app->scoped(SchoolContext::class, function ($app): SchoolContext {
            $context = new SchoolContext;

            // Keep Spatie's team id equal to the tenant: school id, platform team, or none. Never taken from input.
            // User re-reads roles and permissions loaded for another team (see User::relationLoaded()).
            $context->onChange(function (?int $schoolId, bool $platform) use ($app): void {
                $app->make(PermissionRegistrar::class)->setPermissionsTeamId(
                    $schoolId ?? ($platform ? (int) config('access.platform_team_id') : null),
                );
            });

            // The registrar is a singleton and outlives this context: a new request or job starts with no team.
            $context->clear();

            return $context;
        });
        $this->app->scoped(TenantResolver::class, fn (): TenantResolver => TenantResolver::fromConfig());

        $this->app->scoped(SchoolMembershipService::class);
        $this->app->scoped(PlatformSettings::class);

        $this->app->bind(LoginResponseContract::class, LoginResponse::class);

        // Subscription engine (Phase 6). The enrolment module replaces the counter; the payment module calls the receiver.
        // Phase 9: active student counts come from real enrolments (see ActiveStudentCounter for the rules).
        $this->app->bindIf(ActiveEnrolmentCounter::class, ActiveStudentCounter::class);
        $this->app->bind(PaymentOutcomeReceiver::class, PaymentOutcomeHandler::class);

        // Phase 13: the test SMS adapter's memory lives for one application instance (a request, job or test).
        $this->app->singleton(FakeSmsOutbox::class);

        // Payments (Phase 7). Credentials come from config/env only; the settings service holds non-secret choices.
        $this->app->scoped(PaymentSettings::class);
        $this->app->scoped(PaymentGatewayManager::class);
    }

    public function boot(): void
    {
        $this->guardProductionConfiguration();

        Gate::policy(School::class, SchoolPolicy::class);
        Gate::policy(SupportTicket::class, SupportTicketPolicy::class);
        Gate::policy(User::class, PlatformUserPolicy::class);
        Gate::policy(SchoolSubscription::class, SchoolSubscriptionPolicy::class);
        Gate::policy(SubscriptionPlan::class, CataloguePolicy::class);
        Gate::policy(Addon::class, CataloguePolicy::class);
        Gate::policy(Invoice::class, PaymentPolicy::class);
        Gate::policy(Payment::class, PaymentPolicy::class);
        Gate::policy(Receipt::class, PaymentPolicy::class);

        // Every billing action gets its invoice in the same transaction (Phase 7).
        SubscriptionBillingAction::observe(BillingActionObserver::class);

        // Providers retry deliveries; this only stops floods. It is not a substitute for signature checks.
        RateLimiter::for('payment-webhooks', fn (Request $request): Limit => Limit::perMinute(300)->by('webhook:'.$request->ip()));
        RateLimiter::for('sms-webhooks', fn (Request $request): Limit => Limit::perMinute(600)->by('sms-webhook:'.$request->ip()));
        RateLimiter::for('payment-checkout', fn (Request $request): Limit => Limit::perMinute(10)->by('checkout:'.($request->user()?->getKey() ?? $request->ip())));
        // Public school registration (Phase 8): submissions per IP and per address, step checks per IP.
        RateLimiter::for('school-registration', fn (Request $request): array => [
            Limit::perHour(10)->by('registration-ip:'.$request->ip()),
            Limit::perHour(3)->by('registration-email:'.strtolower(trim((string) ($request->input('admin_email') ?? $request->user()?->email)))),
        ]);
        RateLimiter::for('registration-steps', fn (Request $request): Limit => Limit::perMinute(60)->by('registration-steps:'.$request->ip()));

        // Entitlement checks for school modules: Gate::allows('feature', 'analytics.advanced') / @can('feature', ...).
        Gate::define('feature', fn (User $user, string $feature): bool => app(EntitlementService::class)->current()->hasFeature($feature));

        Date::use(CarbonImmutable::class);
        Model::shouldBeStrict(! $this->app->isProduction());
        DB::prohibitDestructiveCommands($this->app->isProduction());

        if ($this->app->isProduction()) {
            URL::forceHttps();
        }

        Password::defaults(fn (): Password => $this->app->isProduction()
            ? Password::min(12)->mixedCase()->numbers()->uncompromised()
            : Password::min(8));

        // Validation messages name the field in words ("The class field is required.", "The term 2 name field is
        // required."), never by its raw key. Names given by a form itself still win. See App\Support\FieldNames.
        ValidatorFactory::resolver(fn ($translator, array $data, array $rules, array $messages, array $attributes): Validator => new Validator(
            $translator, $data, $rules, $messages, $attributes + FieldNames::for(array_keys($rules), $translator),
        ));
    }

    private function guardProductionConfiguration(): void
    {
        if (! $this->app->isProduction()) {
            return;
        }

        if (config('app.debug')) {
            throw new RuntimeException('APP_DEBUG must be false in production.');
        }

        if (blank(config('app.key'))) {
            throw new RuntimeException('APP_KEY must be set in production.');
        }
    }
}
