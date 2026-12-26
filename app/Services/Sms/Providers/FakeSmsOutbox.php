<?php

namespace App\Services\Sms\Providers;

use App\Enums\Sms\SmsDeliveryStatus;
use App\Services\Sms\Data\SmsPayload;
use App\Services\Sms\Data\SmsSubmission;
use Closure;

/**
 * Phase 13. Memory of the fake SMS adapter for one application instance (one test, one request): what was "sent", and
 * the answers it was told to give. Nothing leaves the process.
 */
class FakeSmsOutbox
{
    /** @var array<int, SmsPayload> */
    public array $sent = [];

    /** @var array<int, Closure(SmsPayload): SmsSubmission> answers used in order, then */
    private array $script = [];

    /** @var (Closure(SmsPayload): SmsSubmission)|null */
    private ?Closure $default = null;

    /** @var array<string, SmsDeliveryStatus> provider message id => status the provider would report */
    public array $statuses = [];

    private int $sequence = 0;

    /** @param Closure(SmsPayload): SmsSubmission $answer */
    public function next(Closure $answer): self
    {
        $this->script[] = $answer;

        return $this;
    }

    /** @param (Closure(SmsPayload): SmsSubmission)|null $answer */
    public function always(?Closure $answer): self
    {
        $this->default = $answer;

        return $this;
    }

    public function answer(SmsPayload $message): SmsSubmission
    {
        $answer = array_shift($this->script) ?? $this->default;
        $submission = $answer ? $answer($message) : SmsSubmission::accepted($this->nextId());

        if ($submission->accepted) {
            $this->sent[] = $message;
        }

        return $submission;
    }

    public function nextId(): string
    {
        return 'FAKE-'.str_pad((string) ++$this->sequence, 6, '0', STR_PAD_LEFT).'-'.bin2hex(random_bytes(3));
    }
}
