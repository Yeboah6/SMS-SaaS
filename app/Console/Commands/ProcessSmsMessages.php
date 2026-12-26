<?php

namespace App\Console\Commands;

use App\Enums\Sms\SmsDeliveryStatus;
use App\Enums\Sms\SmsMessageStatus;
use App\Jobs\Sms\SendSmsMessage;
use App\Models\Platform\School;
use App\Models\Sms\SmsMessage;
use App\Services\Sms\SmsDeliveryReports;
use App\Services\Sms\SmsSender;
use App\Services\Sms\SmsSettings;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Phase 13. Housekeeping of SMS messages, each inside its own school. Idempotent.
 *
 * 1. A message still "queued" after 15 minutes (a lost job) is queued again; the claim on the row stops a double send.
 * 2. A message still "sending" after 30 minutes (the worker stopped while waiting for the provider) is marked failed
 *    and its credits returned; the provider's answer is unknown, which the reason says.
 * 3. Accepted messages still waiting for a delivery report are checked with the provider (where it can tell), at most
 *    every 30 minutes each; after the report window (policy) they are recorded as "not reported".
 */
class ProcessSmsMessages extends Command
{
    protected $signature = 'sms:process';

    protected $description = 'Retry lost SMS jobs, close interrupted sends and check delivery reports.';

    public function handle(SchoolContext $context, SmsSender $sender, SmsDeliveryReports $reports, SmsSettings $settings): int
    {
        $lock = Cache::lock('sms:process', 900);

        if (! $lock->get()) {
            $this->warn('SMS processing is already running.');

            return self::SUCCESS;
        }

        $counts = ['requeued' => 0, 'interrupted' => 0, 'checked' => 0, 'unreported' => 0];

        try {
            $window = now()->subHours((int) $settings->get('delivery_report_window_hours'));
            $rows = $context->runAsPlatform(fn () => SmsMessage::query()->withoutSchoolScope()
                ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', SmsMessageStatus::Queued->value)->where('updated_at', '<', now()->subMinutes(15)))
                    ->orWhere(fn ($q) => $q->where('status', SmsMessageStatus::Sending->value)->where('updated_at', '<', now()->subMinutes(30)))
                    ->orWhere(fn ($q) => $q->where('status', SmsMessageStatus::Submitted->value)->where('delivery_status', SmsDeliveryStatus::Pending->value)
                        ->where('submitted_at', '<', now()->subMinutes(15))
                        ->where(fn ($q) => $q->whereNull('delivery_checked_at')->orWhere('delivery_checked_at', '<', now()->subMinutes(30)))))
                ->orderBy('id')->limit(500)->get(['id', 'school_id', 'status', 'submitted_at']));

            foreach ($rows->groupBy('school_id') as $schoolId => $messages) {
                $school = School::query()->find($schoolId);

                if ($school === null) {
                    continue;
                }

                $context->runAs($school, function () use ($messages, $sender, $reports, $window, &$counts): void {
                    foreach ($messages as $row) {
                        try {
                            $this->one($row->getKey(), $sender, $reports, $window, $counts);
                        } catch (Throwable $e) {
                            // Logged as well: some exceptions (HTTP-type ones such as tenancy violations) are never
                            // reported by Laravel. Only the message id and the error class are written.
                            Log::warning('sms.process_failed', ['message' => $row->getKey(), 'error' => class_basename($e)]);
                            report($e);
                        }
                    }
                });
            }
        } finally {
            $lock->release();
        }

        $this->line(collect($counts)->map(fn ($n, $k) => "{$k} {$n}")->implode(', '));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function one(int $id, SmsSender $sender, SmsDeliveryReports $reports, $window, array &$counts): void
    {
        $message = SmsMessage::query()->find($id);

        if ($message === null) {
            return;
        }

        if ($message->status === SmsMessageStatus::Queued) {
            SendSmsMessage::dispatch($message->getKey());
            $counts['requeued']++;

            return;
        }

        if ($message->status === SmsMessageStatus::Sending) {
            DB::transaction(function () use ($message, $sender): void {
                $locked = SmsMessage::query()->whereKey($message->getKey())->lockForUpdate()->first();

                if ($locked?->status === SmsMessageStatus::Sending && $locked->updated_at->lt(now()->subMinutes(30))) {
                    $sender->finish($locked, SmsMessageStatus::Failed, 'Sending was interrupted and the provider\'s answer was not recorded.');
                }
            });
            $counts['interrupted']++;

            return;
        }

        if ($message->submitted_at !== null && $message->submitted_at->lt($window)) {
            $message->forceFill(['delivery_status' => SmsDeliveryStatus::Unknown, 'delivery_checked_at' => now()])->save();
            $counts['unreported']++;

            return;
        }

        $reports->refresh($message);
        $counts['checked']++;
    }
}
