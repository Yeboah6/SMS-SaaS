<?php

namespace App\Services\Audit;

use App\Models\Audit\PlatformAuditLog;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\Eloquent\Model;

/**
 * Records identity and authorization events. Inside a school context the entry goes to that school's audit log,
 * otherwise to the platform audit log. Secrets (passwords, tokens, hashes) are never stored. Since Phase 14 the
 * entry also keeps the request's user agent (truncated), next to the IP address; both are empty for console runs.
 */
class AuditLogger
{
    private const SECRET_KEYS = ['password', 'token', 'secret', 'hash', 'authorization'];

    public function __construct(private readonly SchoolContext $context) {}

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function record(string $action, ?Model $target = null, array $metadata = [], ?School $school = null, ?User $actor = null): void
    {
        $actor ??= auth()->user();
        $attributes = [
            'user_id' => $actor?->getKey(),
            'action' => $action,
            'auditable_type' => $target?->getMorphClass(),
            'auditable_id' => $target?->getKey(),
            'metadata' => $this->sanitise($metadata) ?: null,
            'ip_address' => request()->ip(),
            'user_agent' => $this->userAgent(),
        ];

        if ($this->context->hasSchool()) {
            (new SchoolAuditLog)->forceFill($attributes + ['school_id' => $this->context->id()])->save();

            return;
        }

        (new PlatformAuditLog)->forceFill($attributes + ['school_id' => $school?->getKey()])->save();
    }

    private function userAgent(): ?string
    {
        $agent = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request()->userAgent();

        return $agent === null || $agent === '' ? null : mb_substr($agent, 0, 255);
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function sanitise(array $metadata): array
    {
        $clean = [];

        foreach ($metadata as $key => $value) {
            if (is_string($key) && collect(self::SECRET_KEYS)->contains(fn (string $secret) => str_contains(strtolower($key), $secret))) {
                continue;
            }

            $clean[$key] = is_array($value) ? $this->sanitise($value) : $value;
        }

        return $clean;
    }
}
