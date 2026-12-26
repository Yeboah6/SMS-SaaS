<?php

namespace App\Jobs\Sms;

use App\Enums\Sms\SmsBatchStatus;
use App\Enums\Sms\SmsRecipientType;
use App\Jobs\Concerns\TenantAware;
use App\Models\Sms\SmsBatch;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Sms\BulkSmsService;
use App\Services\Sms\Data\SmsDraft;
use App\Services\Sms\SmsDispatcher;
use App\Services\Sms\SmsUnavailable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Phase 13. Turns a confirmed bulk SMS into one queued text per number, inside its school. The recipients are resolved
 * again on the server (as at the preview); each text has the batch's dedupe key, so running this job again never
 * queues a number twice.
 */
class ProcessSmsBatch implements ShouldQueue
{
    use Queueable, TenantAware;

    public int $tries = 3;

    public function __construct(public readonly int $batchId)
    {
        $this->captureSchoolContext();
        $this->afterCommit();
    }

    public function handle(BulkSmsService $bulk, SmsDispatcher $dispatcher, AuditLogger $audit): void
    {
        $batch = SmsBatch::query()->find($this->batchId);

        if ($batch === null || ! in_array($batch->status, [SmsBatchStatus::Queued, SmsBatchStatus::Sending], true)) {
            return;
        }

        $contacts = $bulk->recipients(['category' => $batch->category->value, 'audiences' => $batch->audiences, 'targets' => $batch->targets ?? []])['contacts'];
        $creator = $batch->created_by ? User::query()->find($batch->created_by) : null;
        $accounts = User::query()->whereIn('id', array_values(array_filter(array_column($contacts, 'user_id'))) ?: [0])->get()->keyBy('id');
        $batch->forceFill(['status' => SmsBatchStatus::Sending, 'recipient_count' => count($contacts)])->save();
        $skipped = 0;

        foreach ($contacts as $contact) {
            try {
                $queued = $dispatcher->queue(new SmsDraft(
                    phone: $contact['phone'],
                    recipientType: SmsRecipientType::from($contact['type']),
                    recipientId: $contact['id'],
                    recipientName: $contact['name'],
                    category: $batch->category,
                    event: 'sms.bulk',
                    body: $batch->body,
                    dedupeKey: 'batch:'.$batch->getKey(),
                    source: $batch,
                    user: $contact['user_id'] ? $accounts->get($contact['user_id']) : null,
                    batch: $batch,
                    createdBy: $creator,
                ));
            } catch (SmsUnavailable) {
                $queued = null;
            }

            // Already queued by an earlier run of this job, or not sendable: counted as skipped only when new.
            if ($queued === null && ! $batch->messages()->where('phone', $contact['phone'])->exists()) {
                $skipped++;
            }
        }

        $batch->refresh();

        if ($skipped > 0) {
            $batch->increment('skipped_count', $skipped);
            $batch->refresh();
        }

        if ($batch->status === SmsBatchStatus::Sending && $batch->submitted_count + $batch->failed_count + $batch->skipped_count >= $batch->recipient_count) {
            $batch->forceFill(['status' => SmsBatchStatus::Completed, 'completed_at' => now()])->save();
        }

        $audit->record('sms.bulk_queued', $batch, ['recipients' => $batch->recipient_count, 'skipped' => $skipped], actor: $creator);
    }
}
