<?php

namespace Database\Factories\Platform;

use App\Enums\DomainType;
use App\Enums\DomainVerificationStatus;
use App\Models\Platform\School;
use App\Models\Platform\SchoolDomain;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SchoolDomain>
 */
class SchoolDomainFactory extends Factory
{
    protected $model = SchoolDomain::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'school_id' => School::factory(),
            'domain' => fake()->unique()->domainWord().'.sms.test',
            'type' => DomainType::Subdomain,
            'is_primary' => false,
            'is_active' => true,
            'verification_status' => DomainVerificationStatus::Pending,
        ];
    }

    public function primary(): static
    {
        return $this->state(fn () => ['is_primary' => true]);
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }

    public function verified(): static
    {
        return $this->state(fn () => ['verification_status' => DomainVerificationStatus::Verified, 'verified_at' => now()]);
    }
}
