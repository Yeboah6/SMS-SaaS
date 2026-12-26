<?php

namespace App\Jobs\Middleware;

use App\Enums\Communication\DeliveryStatus;
use App\Enums\SchoolStatus;
use App\Exceptions\Tenancy\MissingSchoolContextException;
use App\Models\Communication\NotificationDelivery;
use App\Models\Platform\School;
use App\Services\Tenancy\SchoolContext;
use Closure;

/**
 * Phase 12. Job middleware for queued school notifications (SendQueuedNotifications): runs the delivery inside the
 * school captured when the message was sent, the way RestoreSchoolContext does for tenant-aware jobs, and always
 * leaves the worker with a clean context. A school that is no longer active gets nothing sent: the delivery is
 * recorded as skipped and the job removed.
 */
class RestoreNotificationSchoolContext
{
    public function handle(object $job, Closure $next): mixed
    {
        $notification = $job->notification ?? null;
        $schoolId = $notification !== null && method_exists($notification, 'schoolId') ? $notification->schoolId() : null;

        if (! is_int($schoolId)) {
            throw MissingSchoolContextException::required(($notification !== null ? $notification::class : $job::class).' (no school)');
        }

        $school = School::query()->find($schoolId);

        if ($school === null) {
            throw MissingSchoolContextException::required($notification::class.' (school no longer exists)');
        }

        $context = app(SchoolContext::class);

        if (! in_array($school->status, [SchoolStatus::Active, SchoolStatus::Onboarding], true)) {
            if (property_exists($notification, 'deliveryId')) {
                $context->runAs($school, fn () => NotificationDelivery::query()->whereKey($notification->deliveryId)
                    ->where('status', DeliveryStatus::Queued->value)
                    ->update(['status' => DeliveryStatus::Skipped->value, 'error' => 'The school is not active.', 'updated_at' => now()]));
            }

            if (method_exists($job, 'delete')) {
                $job->delete();
            }

            return null;
        }

        return $context->runAs($school, fn () => $next($job));
    }
}
