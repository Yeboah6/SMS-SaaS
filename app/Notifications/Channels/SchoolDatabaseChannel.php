<?php

namespace App\Notifications\Channels;

use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification;
use InvalidArgumentException;

/**
 * Phase 12. The database (in-app) channel for school notifications: stores the school in the notifications.school_id
 * column as well as in the data, so a member of several schools only ever sees a school's notifications inside that
 * school. Notifications sent through it must say which school they belong to (schoolId()).
 */
class SchoolDatabaseChannel extends DatabaseChannel
{
    /**
     * @return array<string, mixed>
     */
    protected function buildPayload($notifiable, Notification $notification)
    {
        $schoolId = method_exists($notification, 'schoolId') ? $notification->schoolId() : null;

        if (! is_int($schoolId)) {
            throw new InvalidArgumentException($notification::class.' must name its school to be stored as a school notification.');
        }

        return parent::buildPayload($notifiable, $notification) + ['school_id' => $schoolId];
    }
}
