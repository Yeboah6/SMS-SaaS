<?php

namespace App\Http\Requests\Platform;

use App\Enums\EducationLevel;
use App\Enums\SchoolCategory;
use App\Enums\SchoolRole;
use App\Enums\SchoolType;
use App\Models\Platform\School;
use App\Models\Platform\SchoolDomain;
use App\Models\Subscriptions\SchoolSubscription;
use App\Services\Platform\SchoolRegistrationService;
use App\Services\Tenancy\TenantResolver;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSchoolRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', School::class);
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'admin_email' => $this->filled('admin_email') ? strtolower(trim((string) $this->input('admin_email'))) : null,
            'slug' => strtolower(trim((string) $this->input('slug'))),
            'code' => strtoupper(trim((string) $this->input('code'))),
            'country' => strtoupper(trim((string) $this->input('country', 'GH'))),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9-]+$/', Rule::unique('schools', 'code')],
            'type' => ['required', Rule::enum(SchoolType::class)],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'country' => ['required', 'string', 'size:2', 'regex:/^[A-Z]{2}$/'],
            'region' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            // Phase 8: optional at creation; the school completes them during onboarding.
            'category' => ['nullable', Rule::enum(SchoolCategory::class)],
            'education_levels' => ['nullable', 'array'],
            'education_levels.*' => ['distinct', Rule::enum(EducationLevel::class)],
            'city' => ['nullable', 'string', 'max:100'],
            'address_line' => ['nullable', 'string', 'max:255'],
            'website' => ['nullable', 'url:http,https', 'max:255'],
            // The first administrator is invited through the normal invitation workflow.
            'admin_email' => ['nullable', 'email:rfc', 'max:255'],
            'admin_role' => ['nullable', 'required_with:admin_email', Rule::in(array_map(fn (SchoolRole $r) => $r->value, SchoolRegistrationService::ADMINISTRATOR_ROLES))],
            // Starting a trial needs the subscription permission too (checked again by the subscription service).
            'plan' => ['nullable', 'string', Rule::exists('subscription_plans', 'code')->where('is_active', true)->where('has_custom_capacity', false),
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value !== null && ! $this->user()->can('manage', [SchoolSubscription::class, new School])) {
                        $fail('You do not have permission to start subscriptions.');
                    }
                }],
            'slug' => [
                'required', 'string', 'min:3', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/',
                Rule::unique('schools', 'slug'),
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (app(TenantResolver::class)->isReservedSubdomain((string) $value)) {
                        $fail('That subdomain is reserved.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<int, \Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $host = $this->input('slug').'.'.config('tenancy.school_domain_suffix');

            if (SchoolDomain::query()->where('domain', $host)->exists()) {
                $validator->errors()->add('slug', 'That subdomain is already in use.');
            }
        }];
    }
}
