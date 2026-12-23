<?php

use App\Enums\SchoolRole;
use App\Models\Onboarding\SchoolOnboarding;
use App\Models\Platform\School;
use App\Models\User;
use App\Notifications\Onboarding\OnboardingMail;
use App\Services\Platform\SchoolRegistrationService;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

const REGISTER_URL = 'http://platform.test/register';

/**
 * A complete public registration form (every step). Override any field.
 *
 * @return array<string, mixed>
 */
function registrationPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Golden Star Academy',
        'category' => 'basic',
        'education_levels' => ['primary', 'junior_high'],
        'ownership' => 'private',
        'country' => 'GH',
        'region' => 'Greater Accra',
        'district' => 'Accra Metropolitan',
        'city' => 'Accra',
        'address_line' => '12 Ring Road',
        'phone' => '+233 30 222 1111',
        'email' => 'office@goldenstar.edu.gh',
        'website' => null,
        'first_name' => 'Ama',
        'last_name' => 'Mensah',
        'admin_phone' => '+233 24 111 2222',
        'admin_role' => SchoolRole::Proprietor->value,
        'admin_email' => 'ama@goldenstar.edu.gh',
        'password' => 'Secure-Passw0rd!',
        'password_confirmation' => 'Secure-Passw0rd!',
        'plan' => 'starter',
        'plan_option' => 'trial',
        'billing_frequency' => null,
        'subdomain' => 'goldenstar',
    ], $overrides);
}

/** The confirmation link token of the last registration email sent to an address (requires Notification::fake()). */
function registrationToken(string $email): string
{
    $token = null;

    Notification::assertSentOnDemand(OnboardingMail::class, function (OnboardingMail $mail, array $channels, AnonymousNotifiable $notifiable) use ($email, &$token): bool {
        if ($mail->kind !== 'registration_link' || ($notifiable->routes['mail'] ?? null) !== $email) {
            return false;
        }

        $token = basename((string) parse_url((string) $mail->url, PHP_URL_PATH));

        return true;
    });

    return $token;
}

/**
 * A self-registered school created through the same service the public registration uses (no plan applied).
 *
 * @return array{school: School, founder: User}
 */
function registeredSchool(?User $founder = null, array $overrides = []): array
{
    $founder ??= User::factory()->create();
    $data = registrationPayload([
        'name' => 'Golden Star Academy',
        'subdomain' => 'goldenstar',
        ...$overrides,
    ]);

    $school = inPlatform(fn () => app(SchoolRegistrationService::class)->registerFromPublic($data, $founder));

    return ['school' => $school, 'founder' => $founder];
}

function onboardingOf(School $school): ?SchoolOnboarding
{
    return inPlatform(fn () => SchoolOnboarding::query()->forSchool($school)->first());
}

function schoolUrl(School $school, string $path = '/school'): string
{
    return 'http://'.inPlatform(fn () => $school->primaryDomain()->first()->domain).$path;
}

/**
 * An academic year with three terms, as posted by the settings form.
 *
 * @return array<string, mixed>
 */
function academicYearPayload(array $overrides = []): array
{
    return array_merge([
        'name' => '2095/2096',
        'code' => '2095-96',
        'start_date' => '2095-09-06',
        'end_date' => '2096-07-28',
        'make_current' => false,
        'terms' => [
            ['id' => null, 'name' => 'Term 1', 'code' => 'T1', 'sequence' => 1, 'start_date' => '2095-09-06', 'end_date' => '2095-12-17'],
            ['id' => null, 'name' => 'Term 2', 'code' => 'T2', 'sequence' => 2, 'start_date' => '2096-01-10', 'end_date' => '2096-04-07'],
            ['id' => null, 'name' => 'Term 3', 'code' => 'T3', 'sequence' => 3, 'start_date' => '2096-04-24', 'end_date' => '2096-07-28'],
        ],
    ], $overrides);
}

/**
 * @return array<string, mixed>
 */
function gradingPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'WAEC style',
        'description' => null,
        'is_default' => false,
        'bands' => [
            ['code' => 'A1', 'description' => null, 'min_score' => '80', 'max_score' => '100', 'remark' => 'Excellent', 'is_pass' => true],
            ['code' => 'B2', 'description' => null, 'min_score' => '70', 'max_score' => '79.99', 'remark' => 'Very good', 'is_pass' => true],
            ['code' => 'C4', 'description' => null, 'min_score' => '50', 'max_score' => '69.99', 'remark' => 'Credit', 'is_pass' => true],
            ['code' => 'F9', 'description' => null, 'min_score' => '0', 'max_score' => '49.99', 'remark' => 'Fail', 'is_pass' => false],
        ],
    ], $overrides);
}
