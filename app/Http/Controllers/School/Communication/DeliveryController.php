<?php

namespace App\Http\Controllers\School\Communication;

use App\Enums\Communication\CommunicationChannel;
use App\Enums\Communication\DeliveryStatus;
use App\Http\Controllers\Controller;
use App\Models\Communication\NotificationDelivery;
use App\Support\PaginatedProps;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 12. The delivery log (communication.deliveries.view): each message per person and channel, with its status.
 * An email is "sent" only after the mail transport accepted it; a failure is shown as failed with a short reason.
 * Message bodies are not stored here, only the subject.
 */
class DeliveryController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(DeliveryStatus::values())],
            'channel' => ['nullable', Rule::in(CommunicationChannel::values())],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim((string) ($filters['search'] ?? ''));

        $page = NotificationDelivery::query()->with('user:id,name,email')
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['channel'] ?? null, fn ($q, $c) => $q->where('channel', $c))
            ->when($search !== '', fn ($q) => $q->where('subject', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->latest('id')->paginate(30)->withQueryString();

        $counts = NotificationDelivery::query()->where('created_at', '>=', now()->subDays(30))
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return Inertia::render('school/communication/deliveries/index', [
            'deliveries' => PaginatedProps::from($page, fn (NotificationDelivery $d) => [
                'id' => $d->id,
                'recipient' => $d->user?->name,
                'email' => $d->channel === CommunicationChannel::Email ? $d->user?->email : null,
                'channel' => $d->channel->value,
                'channelLabel' => $d->channel->label(),
                'category' => $d->category?->label(),
                'event' => $d->event,
                'subject' => $d->subject,
                'status' => $d->status->value,
                'attempts' => (int) $d->attempts,
                'error' => $d->error,
                'queuedAt' => $d->queued_at?->toIso8601String(),
                'sentAt' => $d->sent_at?->toIso8601String(),
                'failedAt' => $d->failed_at?->toIso8601String(),
            ]),
            'counts' => collect(DeliveryStatus::cases())->mapWithKeys(fn (DeliveryStatus $s) => [$s->value => (int) ($counts[$s->value] ?? 0)])->all(),
            'filters' => ['status' => $filters['status'] ?? '', 'channel' => $filters['channel'] ?? '', 'search' => $search],
            'statuses' => array_map(fn (DeliveryStatus $s) => ['value' => $s->value, 'label' => $s->label()], DeliveryStatus::cases()),
            'channels' => array_map(fn (CommunicationChannel $c) => ['value' => $c->value, 'label' => $c->label()], CommunicationChannel::cases()),
        ]);
    }
}
