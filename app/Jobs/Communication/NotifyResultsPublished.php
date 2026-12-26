<?php

namespace App\Jobs\Communication;

use App\Jobs\Concerns\TenantAware;
use App\Models\Examinations\ResultPublication;
use App\Services\Communication\FamilyMessages;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Phase 12. Tells guardians and students that results were published, on the queue (a publication can cover the whole
 * school). Runs inside the school it was dispatched from (TenantAware). Does nothing if the publication was withdrawn in
 * the meantime. Retrying never sends twice: each person and channel is logged once per publication and student.
 */
class NotifyResultsPublished implements ShouldQueue
{
    use Queueable, TenantAware;

    public int $tries = 3;

    public function __construct(public readonly int $publicationId)
    {
        $this->captureSchoolContext();
        $this->afterCommit();
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(FamilyMessages $messages): void
    {
        $publication = ResultPublication::query()->find($this->publicationId);

        if ($publication === null || ! $publication->isCurrent()) {
            return;
        }

        $messages->resultsPublished($publication);
    }
}
