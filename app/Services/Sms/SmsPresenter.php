<?php

namespace App\Services\Sms;

use App\Enums\Sms\SmsDeliveryStatus;
use App\Enums\Sms\SmsMessageStatus;
use App\Models\Platform\School;
use App\Models\Sms\SmsBatch;
use App\Models\Sms\SmsMessage;
use App\Models\Subscriptions\SmsWalletTransaction;
use App\Services\Subscriptions\SmsWalletService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Phase 13. Shapes SMS records for the school and platform screens. Numbers are always masked; the text of a message
 * is included only when the caller says the viewer may read it (sms.send in the school). Provider credentials never
 * pass through here.
 */
class SmsPresenter
{
    public function __construct(
        private readonly SmsWalletService $wallet,
        private readonly SmsSettings $settings,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function ledgerRow(SmsWalletTransaction $t): array
    {
        return [
            'id' => $t->id,
            'type' => $t->type->value,
            'typeLabel' => $t->type->label(),
            'credits' => $t->credits,
            'includedCredits' => (int) $t->included_credits,
            'balanceAfter' => $t->balance_after,
            'term' => $t->academicTerm?->name,
            'reference' => $t->reference,
            'description' => $t->description,
            'expiresAt' => $t->expires_at?->toIso8601String(),
            'createdAt' => $t->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function messageRow(SmsMessage $m, bool $withContent): array
    {
        return [
            'id' => $m->public_id,
            'recipient' => $m->recipient_name,
            'recipientType' => $m->recipient_type?->label(),
            'phone' => $m->maskedPhone(),
            'category' => $m->category?->label(),
            'event' => $m->event,
            'body' => $withContent ? $m->body : null,
            'encoding' => $m->encoding?->label(),
            'segments' => $m->segments,
            'credits' => $m->credits,
            'charged' => $m->charged_credits,
            'refunded' => $m->refunded_credits,
            'status' => $m->status->value,
            'statusLabel' => $m->status->label(),
            'deliveryStatus' => $m->delivery_status?->value,
            'deliveryLabel' => $m->delivery_status?->label(),
            'provider' => $m->relationLoaded('provider') ? $m->provider?->name : null,
            'providerMessageId' => $m->provider_message_id,
            'reason' => $m->failure_reason,
            'attempts' => $m->attempts,
            'batch' => $m->sms_batch_id ? $m->batch?->public_id : null,
            'queuedAt' => $m->queued_at?->toIso8601String(),
            'submittedAt' => $m->submitted_at?->toIso8601String(),
            'deliveredAt' => $m->delivered_at?->toIso8601String(),
            'failedAt' => $m->failed_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function batchRow(SmsBatch $b): array
    {
        return [
            'id' => $b->public_id,
            'title' => $b->title,
            'category' => $b->category->label(),
            'status' => $b->status->value,
            'encoding' => $b->encoding?->label(),
            'segments' => $b->segments,
            'recipients' => $b->recipient_count,
            'estimatedCredits' => $b->estimated_credits,
            'submitted' => $b->submitted_count,
            'failed' => $b->failed_count,
            'skipped' => $b->skipped_count,
            'createdBy' => $b->creator?->name,
            'confirmedAt' => $b->confirmed_at?->toIso8601String(),
            'completedAt' => $b->completed_at?->toIso8601String(),
        ];
    }

    /**
     * Message counts by status and by delivery report, for the given query (already scoped to a school or not).
     *
     * @param  Builder<SmsMessage>  $query
     * @return array{status: array<string, int>, delivery: array<string, int>, credits: int}
     */
    public function counts(Builder $query): array
    {
        $status = (clone $query)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $delivery = (clone $query)->where('status', SmsMessageStatus::Submitted->value)
            ->selectRaw('delivery_status, COUNT(*) as total')->groupBy('delivery_status')->pluck('total', 'delivery_status');
        $credits = (int) (clone $query)->selectRaw('COALESCE(SUM(charged_credits - refunded_credits), 0) as used')->value('used');

        return [
            'status' => collect(SmsMessageStatus::cases())->mapWithKeys(fn (SmsMessageStatus $s) => [$s->value => (int) ($status[$s->value] ?? 0)])->all(),
            'delivery' => collect(SmsDeliveryStatus::cases())->mapWithKeys(fn (SmsDeliveryStatus $s) => [$s->value => (int) ($delivery[$s->value] ?? 0)])->all(),
            'credits' => $credits,
        ];
    }

    /**
     * The wallet of a school with the policy that decides how it is used.
     *
     * @return array<string, mixed>
     */
    public function wallet(School $school): array
    {
        return $this->wallet->breakdown($school) + ['policy' => $this->policy()];
    }

    /**
     * @return array<string, mixed>
     */
    public function policy(): array
    {
        return [
            'creditsPerSegment' => $this->settings->creditsPerSegment(),
            'refundUndelivered' => $this->settings->refundUndelivered(),
            'allowanceExpiry' => (string) $this->settings->get('allowance_expiry'),
            'allowanceDuringTrial' => (bool) $this->settings->get('allowance_during_trial'),
            'bulkMaxSegments' => (int) $this->settings->get('bulk_max_segments'),
            'bulkMaxRecipients' => (int) $this->settings->get('bulk_max_recipients'),
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(array $cases): array
    {
        return array_map(fn ($c) => ['value' => $c->value, 'label' => method_exists($c, 'label') ? $c->label() : ucfirst($c->value)], $cases);
    }
}
