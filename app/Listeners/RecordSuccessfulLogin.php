<?php

namespace App\Listeners;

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
        }
    }
}
