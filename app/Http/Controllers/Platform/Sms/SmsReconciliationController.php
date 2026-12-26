<?php

namespace App\Http\Controllers\Platform\Sms;

use App\Enums\Sms\SmsDeliveryStatus;
use App\Enums\Sms\SmsEventStatus;
use App\Enums\Sms\SmsMessageStatus;
use App\Http\Controllers\Controller;
use App\Models\Platform\School;
use App\Models\Sms\SmsDeliveryEvent;
use App\Models\Sms\SmsMessage;
use App\Services\Sms\SmsSettings;
use App\Services\Subscriptions\SmsWalletService;
use App\Support\PaginatedProps;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 13. SMS reconciliation (platform.sms.view): messages that did not move on (the scheduler's sms:process deals
 * with them; this shows what is waiting), delivery reports that matched no message or failed the signature check, and
 * wallets whose balance differs from the ledger. Read-only; no text, number or secret is shown.
 */
class SmsReconciliationController extends Controller
{
    public function __invoke(Request $request, SmsSettings $settings, SmsWalletService $wallet): Response
    {
        $filters = $request->validate(['event' => ['nullable', Rule::in([SmsEventStatus::Unmatched->value, SmsEventStatus::Rejected->value])]]);
        $window = now()->subHours((int) $settings->get('delivery_report_window_hours'));

        $stuck = SmsMessage::query()
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', SmsMessageStatus::Queued->value)->where('updated_at', '<', now()->subMinutes(15)))
                ->orWhere(fn ($q) => $q->where('status', SmsMessageStatus::Sending->value)->where('updated_at', '<', now()->subMinutes(30))))
            ->oldest('id')->limit(25)->get();
        $awaiting = SmsMessage::query()->where('status', SmsMessageStatus::Submitted->value)
            ->where('delivery_status', SmsDeliveryStatus::Pending->value)->where('submitted_at', '<', $window);
        $failed = SmsMessage::query()->where('status', SmsMessageStatus::Failed->value)->where('created_at', '>=', now()->subDays(7))->latest('id')->limit(25)->get();
        $events = SmsDeliveryEvent::query()
            ->whereIn('status', isset($filters['event']) ? [$filters['event']] : [SmsEventStatus::Unmatched->value, SmsEventStatus::Rejected->value])
            ->latest('id')->paginate(30)->withQueryString();
        $wallets = $wallet->inconsistent();

        $schoolIds = $stuck->pluck('school_id')->merge($failed->pluck('school_id'))->merge(array_column($wallets, 'school_id'))
            ->merge($events->getCollection()->pluck('school_id'))->filter()->unique()->values();
        $names = School::query()->whereIn('id', $schoolIds)->pluck('name', 'id');

        return Inertia::render('platform/sms/reconciliation', [
            'stuck' => $this->messages($stuck, $names),
            'awaitingReports' => (clone $awaiting)->count(),
            'failed' => $this->messages($failed, $names),
            'events' => PaginatedProps::from($events, fn (SmsDeliveryEvent $e) => [
                'id' => $e->id,
                'status' => $e->status->value,
                'school' => $e->school_id ? ($names[$e->school_id] ?? null) : null,
                'providerMessageId' => $e->provider_message_id,
                'reportedStatus' => $e->reported_status?->value,
                'signatureValid' => $e->signature_valid,
                'error' => $e->error,
                'ip' => $e->ip_address,
                'provider' => $e->provider,
                'occurredAt' => $e->occurred_at?->toIso8601String(),
                'receivedAt' => $e->created_at?->toIso8601String(),
            ]),
            'wallets' => array_map(fn (array $w) => $w + ['school' => $names[$w['school_id']] ?? null], $wallets),
            'counts' => [
                'unmatched' => SmsDeliveryEvent::query()->where('status', SmsEventStatus::Unmatched->value)->count(),
                'rejected' => SmsDeliveryEvent::query()->where('status', SmsEventStatus::Rejected->value)->count(),
            ],
            'filters' => ['event' => $filters['event'] ?? ''],
            'windowHours' => (int) $settings->get('delivery_report_window_hours'),
        ]);
    }

    /**
     * @param  Collection<int, SmsMessage>  $messages
     * @param  Collection<int, string>  $names
     * @return array<int, array<string, mixed>>
     */
    private function messages(Collection $messages, Collection $names): array
    {
        return $messages->map(fn (SmsMessage $m) => [
            'id' => $m->public_id,
            'school' => $names[$m->school_id] ?? null,
            'category' => $m->category?->label(),
            'status' => $m->status->value,
            'attempts' => $m->attempts,
            'credits' => $m->credits,
            'charged' => $m->charged_credits,
            'refunded' => $m->refunded_credits,
            'reason' => $m->failure_reason,
            'updatedAt' => $m->updated_at?->toIso8601String(),
        ])->all();
    }
}
