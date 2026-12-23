<?php

namespace App\Http\Controllers\Platform;

use App\Enums\NotificationCategory;
use App\Http\Controllers\Controller;
use App\Notifications\Platform\PlatformAlert;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Inertia;
use Inertia\Response;

/** Every query goes through the signed-in user's own notifications, so nobody can read or change another person's. */
class NotificationController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'category' => ['nullable', 'in:'.implode(',', array_map(fn (NotificationCategory $c) => $c->value, NotificationCategory::cases()))],
            'state' => ['nullable', 'in:unread,read'],
        ]);

        $query = $request->user()->notifications()->where('type', PlatformAlert::class)
            ->when($filters['category'] ?? null, fn ($q, string $c) => $q->where('data->category', $c))
            ->when(($filters['state'] ?? null) === 'unread', fn ($q) => $q->whereNull('read_at'))
            ->when(($filters['state'] ?? null) === 'read', fn ($q) => $q->whereNotNull('read_at'));

        return Inertia::render('platform/notifications/index', [
            'notifications' => PaginatedProps::from($query->paginate(20)->withQueryString(), fn (DatabaseNotification $n): array => [
                'id' => $n->id,
                'category' => $n->data['category'] ?? 'system',
                'title' => $n->data['title'] ?? '',
                'body' => $n->data['body'] ?? '',
                'url' => $n->data['url'] ?? null,
                'read' => $n->read_at !== null,
                'createdAt' => $n->created_at->toIso8601String(),
            ]),
            'filters' => ['category' => $filters['category'] ?? '', 'state' => $filters['state'] ?? ''],
            'categories' => array_map(fn (NotificationCategory $c): array => ['value' => $c->value, 'label' => $c->label()], NotificationCategory::cases()),
            'unread' => $request->user()->unreadNotifications()->where('type', PlatformAlert::class)->count(),
        ]);
    }

    public function read(Request $request, string $notification): RedirectResponse
    {
        $request->user()->notifications()->where('type', PlatformAlert::class)->findOrFail($notification)->markAsRead();

        return back();
    }

    public function readAll(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->where('type', PlatformAlert::class)->update(['read_at' => now()]);

        return back();
    }
}
