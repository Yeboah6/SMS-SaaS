<?php

namespace App\Services\Tenancy;

use App\Enums\TenantType;
use App\Models\Platform\School;
use App\Models\Platform\SchoolDomain;

final readonly class TenantResolution
{
    private function __construct(
        public TenantType $type,
        public ?School $school = null,
        public ?SchoolDomain $domain = null,
    ) {}

    public static function platform(): self
    {
        return new self(TenantType::Platform);
    }

    public static function school(School $school, SchoolDomain $domain): self
    {
        return new self(TenantType::School, $school, $domain);
    }

    public static function unavailable(School $school, SchoolDomain $domain): self
    {
        return new self(TenantType::Unavailable, $school, $domain);
    }

    public static function unknown(): self
    {
        return new self(TenantType::Unknown);
    }

    public function isPlatform(): bool
    {
        return $this->type === TenantType::Platform;
    }

    public function isSchool(): bool
    {
        return $this->type === TenantType::School;
    }

    public function isUnavailable(): bool
    {
        return $this->type === TenantType::Unavailable;
    }

    public function isUnknown(): bool
    {
        return $this->type === TenantType::Unknown;
    }
}
