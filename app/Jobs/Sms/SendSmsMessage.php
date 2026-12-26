<?php

namespace App\Jobs\Sms;

use App\Jobs\Concerns\TenantAware;
use App\Services\Sms\SmsSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Phase 13. Hands one queued text to the provider, inside the school it was queued in (TenantAware restores it on the
 * worker). The job itself is tried once: SmsSender decides about further attempts (with the provider's back-off) and
 * dispatches them, so the message is charged once and its credits are returned if every attempt fails. A repeated or
 * duplicate job does nothing, because only a "queued" message can be claimed.
 */
class SendSmsMessage implements ShouldQueue
{
    use Queueable, TenantAware;

    public int $tries = 1;

    public function __construct(public readonly int $messageId)
    {
        $this->captureSchoolContext();
        $this->afterCommit();
    }

    public function handle(SmsSender $sender): void
    {
        $sender->send($this->messageId);
    }
}
