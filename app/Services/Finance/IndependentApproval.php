<?php

namespace App\Services\Finance;

use App\Models\Audit\SchoolAuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 11.1: separation of duties for discounts, scholarship awards and expenses. Whoever asked for a request — or
 * changed it while it was waiting for a decision — never decides on it, whatever their role (the Proprietor and the
 * Headteacher included): another holder of the approval permission must. When nobody else can decide, the request
 * stays pending; nothing approves it automatically. The services check this, so it holds for HTTP requests and direct
 * service calls alike.
 *
 * Changes are found in the school's audit log (the services write an "updated" entry for every change of a pending
 * request), so no extra column is needed and the record of who changed what is the same one auditors read.
 */
class IndependentApproval
{
    public const REQUESTED = 'requested';

    public const CHANGED = 'changed';

    /**
     * Why $actor may not decide on $request: self::REQUESTED, self::CHANGED, or null when they are independent of it.
     */
    public function conflict(User $actor, Model $request, ?int $requesterId, string $updatedAction): ?string
    {
        if ($requesterId !== null && $requesterId === (int) $actor->getKey()) {
            return self::REQUESTED;
        }

        $changed = SchoolAuditLog::query()
            ->where('auditable_type', $request->getMorphClass())
            ->where('auditable_id', $request->getKey())
            ->where('action', $updatedAction)
            ->where('user_id', $actor->getKey())
            ->exists();

        return $changed ? self::CHANGED : null;
    }
}
