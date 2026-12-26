<?php

namespace App\Http\Controllers\Communication;

use App\Enums\Communication\MessageCategory;
use App\Http\Controllers\Communication\Concerns\ResolvesArea;
use App\Http\Controllers\Controller;
use App\Services\Communication\NotificationCenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 12. The notification centre: the signed-in member's own notifications of the current school only. A
 * notification of another person or another school is "not found".
 */
class NotificationController extends Controller
{
    use ResolvesArea;

    public function __construct(private readonly NotificationCenter $center) {}

    public function index(Request $request): Response
    {
        $categories = [...array_column(MessageCategory::cases(), 'value'), 'subscription'];
        $filters = $request->validate([
            'filter' => ['nullable', Rule::in(['all', 'unread'])],
            'category' => ['nullable', Rule::in($categories)],
        ]);

        return Inertia::render($this->area($request).'/notifications/index', [
            'notifications' => $this->center->page($request->user(), ($filters['filter'] ?? 'all') === 'unread', $filters['category'] ?? null),
            'unread' => $this->center->unread($request->user()),
            'filters' => ['filter' => $filters['filter'] ?? 'all', 'category' => $filters['category'] ?? ''],
            'categories' => [
                ...array_map(fn (MessageCategory $c) => ['value' => $c->value, 'label' => $c->label()], MessageCategory::cases()),
                ['value' => 'subscription', 'label' => 'Subscription'],
            ],
        ]);
    }

    /** Marks one notification read and, when asked, opens its link (a path inside this school's site only). */
    public function read(Request $request, string $notification): RedirectResponse
    {
        $item = $this->center->present($this->center->markRead($request->user(), $notification));

        return $request->boolean('open') && $item['url'] ? redirect($item['url']) : back();
    }

    public function readAll(Request $request): RedirectResponse
    {
        $count = $this->center->markAllRead($request->user());

        return back()->with('success', $count === 1 ? 'One notification marked as read.' : "{$count} notifications marked as read.");
    }
}
