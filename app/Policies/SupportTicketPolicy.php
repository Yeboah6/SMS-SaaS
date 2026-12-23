<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Platform\SupportTicket;
use App\Models\User;

class SupportTicketPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo(Permission::PlatformSupportView->value);
    }

    public function view(User $user, SupportTicket $ticket): bool
    {
        return $user->hasPermissionTo(Permission::PlatformSupportView->value);
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo(Permission::PlatformSupportManage->value);
    }

    public function reply(User $user, SupportTicket $ticket): bool
    {
        return $user->hasPermissionTo(Permission::PlatformSupportManage->value);
    }

    public function assign(User $user, SupportTicket $ticket): bool
    {
        return $user->hasPermissionTo(Permission::PlatformSupportManage->value);
    }

    public function updateStatus(User $user, SupportTicket $ticket): bool
    {
        return $user->hasPermissionTo(Permission::PlatformSupportManage->value);
    }
}
