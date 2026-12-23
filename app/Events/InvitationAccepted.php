<?php

namespace App\Events;

use App\Models\Access\SchoolInvitation;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

/** A school invitation was accepted: the user now holds an active membership and the invited role. */
class InvitationAccepted
{
    use Dispatchable;

    public function __construct(public readonly SchoolInvitation $invitation, public readonly User $user) {}
}
