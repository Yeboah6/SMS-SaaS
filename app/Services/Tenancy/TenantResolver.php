<?php

namespace App\Services\Tenancy;

use App\Enums\DomainType;
use App\Enums\DomainVerificationStatus;
use App\Enums\SchoolStatus;
use App\Models\Platform\SchoolDomain;

/**
 * Maps a request hostname to the central platform or to a school. Bound as a scoped service, so the
 * per-host cache lives for one request (or one queued job) only.
 */
class TenantResolver
{
    /** @var array<string, TenantResolution> */
    private array $resolved = [];

    /**
     * @param  array<int, string>  $centralHosts
     * @param  array<int, string>  $reservedSubdomains
     */
    public function __construct(
        private readonly array $centralHosts,
        private readonly string $schoolDomainSuffix,
        private readonly array $reservedSubdomains,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            (array) config('tenancy.central_hosts'),
            (string) config('tenancy.school_domain_suffix'),
            (array) config('tenancy.reserved_subdomains'),
        );
    }

    /**
     * Lower-cases, removes the port and a trailing dot, and rejects anything that is not a plain DNS name.
     */
    public function normalize(string $host): ?string
    {
        $host = strtolower(trim($host));
        $host = preg_replace('/:\d+$/', '', $host) ?? $host;
        $host = rtrim($host, '.');

        if ($host === '' || strlen($host) > 253) {
            return null;
        }

        return preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $host) === 1
            ? $host
            : null;
    }

    public function isCentralHost(string $host): bool
    {
        $host = $this->normalize($host);

        return $host !== null && in_array($host, $this->centralHosts, true);
    }

    /** The label in front of the school suffix (`brightfuture` for brightfuture.platform.test), or null. */
    public function subdomainLabel(string $host): ?string
    {
        $suffix = '.'.$this->schoolDomainSuffix;

        if (! str_ends_with($host, $suffix)) {
            return null;
        }

        $label = substr($host, 0, -strlen($suffix));

        return $label !== '' && ! str_contains($label, '.') ? $label : null;
    }

    public function isReservedSubdomain(string $label): bool
    {
        return in_array(strtolower($label), $this->reservedSubdomains, true);
    }

    public function resolve(string $host): TenantResolution
    {
        $normalized = $this->normalize($host);

        if ($normalized === null) {
            return TenantResolution::unknown();
        }

        return $this->resolved[$normalized] ??= $this->lookup($normalized);
    }

    private function lookup(string $host): TenantResolution
    {
        if (in_array($host, $this->centralHosts, true)) {
            return TenantResolution::platform();
        }

        $domain = SchoolDomain::query()
            ->with(['school' => fn ($query) => $query->withTrashed()])
            ->where('domain', $host)
            ->first();

        $school = $domain?->school;

        if ($domain === null || $school === null || $school->trashed() || ! $domain->is_active) {
            return TenantResolution::unknown();
        }

        if ($domain->type === DomainType::Subdomain) {
            $label = $this->subdomainLabel($host);

            if ($label === null || $this->isReservedSubdomain($label)) {
                return TenantResolution::unknown();
            }
        } elseif ($domain->verification_status !== DomainVerificationStatus::Verified) {
            return TenantResolution::unknown();
        }

        return match ($school->status) {
            SchoolStatus::Active, SchoolStatus::Onboarding => TenantResolution::school($school, $domain),
            SchoolStatus::Suspended, SchoolStatus::Deactivated => TenantResolution::unavailable($school, $domain),
        };
    }
}
