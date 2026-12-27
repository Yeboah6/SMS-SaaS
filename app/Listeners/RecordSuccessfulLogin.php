<?php

namespace App\Listeners;

use App\Models\Access\SchoolMembership;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\PlatformAccess;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Auth\Events\Login;

class RecordSuccessfulLogin
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly PlatformAccess $platform,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Login $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        $event->user->forceFill(['last_login_at' => now()])->saveQuietly();

        if ($this->context->isPlatform() && $this->platform->hasAnyPlatformPermission($event->user)) {
            $this->audit->record('platform.login', $event->user, [], null, $event->user);

            return;
        }

        // Phase 14: a sign-in on a school's address goes to that school's activity log, for its own active members only
        // (anyone else is refused by the membership check and is no business of the school's log).
        if ($this->context->hasSchool() && SchoolMembership::query()->active()->where('user_id', $event->user->getKey())->exists()) {
            $this->audit->record('auth.login', $event->user, [], null, $event->user);
        }
    }
}
