<?php

namespace App\Services\Onboarding;

use App\Enums\DomainType;
use App\Enums\DomainVerificationStatus;
use App\Enums\Permission;
use App\Models\Platform\School;
use App\Models\Platform\SchoolDomain;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use App\Services\Tenancy\TenantResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * School subdomains under the configured suffix (<label>.<SCHOOL_DOMAIN_SUFFIX>). This only registers the domain for the
 * application's own host resolution: wildcard DNS, TLS certificates and the reverse proxy are infrastructure and must
 * be provisioned separately (see docs/11-school-onboarding/domains.md).
 */
class SchoolDomainService
{
    public const MIN_LENGTH = 3;

    public const MAX_LENGTH = 63;

    public function __construct(
        private readonly TenantResolver $resolver,
        private readonly SchoolContext $context,
        private readonly AuditLogger $audit,
    ) {}

    /** Lower-case DNS label from any text: accents removed, anything else becomes a hyphen. */
    public function normalize(string $value): string
    {
        $label = Str::slug(Str::ascii($value), '-');

        return trim(substr($label, 0, self::MAX_LENGTH), '-');
    }

    public function host(string $label): string
    {
        return $label.'.'.config('tenancy.school_domain_suffix');
    }

    /** Why a label cannot be used as a subdomain, or null when its format is acceptable. */
    public function formatError(string $label): ?string
    {
        return match (true) {
            strlen($label) < self::MIN_LENGTH => 'The subdomain must be at least '.self::MIN_LENGTH.' characters.',
            strlen($label) > self::MAX_LENGTH => 'The subdomain may not be longer than '.self::MAX_LENGTH.' characters.',
            preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $label) !== 1 => 'Use lower-case letters, numbers and hyphens only, starting and ending with a letter or number.',
            str_contains($label, '--') => 'The subdomain cannot contain two hyphens in a row.',
            $this->resolver->isReservedSubdomain($label) => 'That subdomain is reserved.',
            $this->resolver->isCentralHost($this->host($label)) => 'That subdomain is reserved.',
            default => null,
        };
    }

    /** True when no school (other than $owner) holds the host, active or not: old subdomains stay with their school. */
    public function isAvailable(string $label, ?School $owner = null): bool
    {
        return ! SchoolDomain::query()
            ->where('domain', $this->host($label))
            ->when($owner !== null, fn ($query) => $query->where('school_id', '!=', $owner->getKey()))
            ->exists();
    }

    /** Validation error for a requested label, or null when it can be used by $owner (or by a new school). */
    public function problem(string $label, ?School $owner = null): ?string
    {
        return $this->formatError($label) ?? ($this->isAvailable($label, $owner) ? null : 'That subdomain is already in use.');
    }

    /** A free label based on the given text: the text itself, or with -2, -3 ... appended. */
    public function suggest(string $text): string
    {
        $base = $this->normalize($text);

        if (strlen($base) < self::MIN_LENGTH) {
            $base = trim($base.'-school', '-');
        }

        $base = trim(substr($base, 0, self::MAX_LENGTH - 4), '-');
        $candidate = $base;

        for ($i = 2; $this->problem($candidate) !== null; $i++) {
            $candidate = $base.'-'.$i;

            if ($i > 500) {
                return $base.'-'.strtolower(Str::random(6));
            }
        }

        return $candidate;
    }

    /** Absolute URL on a school host, using the scheme and port of APP_URL (so local ports keep working). */
    public function url(string $host, string $path = '/'): string
    {
        $app = parse_url((string) config('app.url'));
        $scheme = $app['scheme'] ?? 'https';
        $port = isset($app['port']) ? ':'.$app['port'] : '';

        return $scheme.'://'.$host.$port.'/'.ltrim($path, '/');
    }

    public function schoolUrl(School $school, string $path = '/'): ?string
    {
        $domain = SchoolDomain::query()->where('school_id', $school->getKey())->primary()->active()->first();

        return $domain ? $this->url($domain->domain, $path) : null;
    }

    /**
     * Creates the first (primary) subdomain of a new school. Callers run inside the provisioning transaction.
     */
    public function assignInitial(School $school, string $label): SchoolDomain
    {
        if (($error = $this->problem($label)) !== null) {
            throw ValidationException::withMessages(['subdomain' => $error]);
        }

        try {
            return $school->domains()->create([
                'domain' => $this->host($label),
                'type' => DomainType::Subdomain,
                'is_primary' => true,
                'is_active' => true,
                'verification_status' => DomainVerificationStatus::Verified,
                'verified_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['subdomain' => 'That subdomain is already in use.']);
        }
    }

    /**
     * Moves the current school to another subdomain. The school, its id and all its data are unchanged; only the
     * hostname that resolves to it changes. The previous subdomain is deactivated but stays reserved for this school
     * (no other school can take it, so old links cannot be hijacked) and can be switched back to later.
     */
    public function change(User $actor, string $label): SchoolDomain
    {
        $school = $this->context->schoolOrFail();

        if (! $actor->hasPermissionTo(Permission::SchoolSettingsManage->value)) {
            throw new AuthorizationException('You do not have permission to change the school address.');
        }

        $label = strtolower(trim($label));

        if (($error = $this->problem($label, $school)) !== null) {
            throw ValidationException::withMessages(['subdomain' => $error]);
        }

        $host = $this->host($label);

        [$previous, $domain] = DB::transaction(function () use ($school, $host): array {
            $domains = SchoolDomain::query()->where('school_id', $school->getKey())->lockForUpdate()->get();
            $current = $domains->first(fn (SchoolDomain $d): bool => $d->is_primary);

            if ($current?->domain === $host) {
                return [$current, $current];
            }

            // Subdomains only: a verified custom domain (if any) is never touched here.
            $current?->forceFill(['is_primary' => false, 'is_active' => $current->type !== DomainType::Subdomain && $current->is_active])->save();

            $existing = $domains->first(fn (SchoolDomain $d): bool => $d->domain === $host);

            try {
                if ($existing !== null) {
                    $existing->forceFill(['is_primary' => true, 'is_active' => true])->save();
                }

                $domain = $existing ?? $school->domains()->create([
                    'domain' => $host,
                    'type' => DomainType::Subdomain,
                    'is_primary' => true,
                    'is_active' => true,
                    'verification_status' => DomainVerificationStatus::Verified,
                    'verified_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['subdomain' => 'That subdomain is already in use.']);
            }

            return [$current, $domain];
        });

        if ($previous?->getKey() !== $domain->getKey()) {
            $this->audit->record('school.domain.changed', $domain, ['from' => $previous?->domain, 'to' => $domain->domain], $school, $actor);
        }

        return $domain;
    }
}
