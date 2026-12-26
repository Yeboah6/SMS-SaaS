<?php

namespace App\Services\Communication;

use App\Enums\Communication\MessageCategory;
use App\Models\User;
use App\Services\Tenancy\SchoolContext;
use App\Support\PaginatedProps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Phase 12. A member's notifications inside the current school: only rows of their own account stored for this school
 * (notifications.school_id), so an account that belongs to several schools never sees one school's notifications in
 * another, and platform notifications never appear here. Another person's notification is "not found".
 */
class NotificationCenter
{
    public function __construct(private readonly SchoolContext $context) {}

    public function query(User $user): Builder
    {
        return DatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->getKey())
            ->where('school_id', $this->context->idOrFail());
    }

    /**
     * @return array<string, mixed>
     */
    public function page(User $user, bool $unreadOnly, ?string $category): array
    {
        $paginator = $this->query($user)
            ->when($unreadOnly, fn ($q) => $q->whereNull('read_at'))
            ->when($category, fn ($q) => $q->where('data->category', $category))
            ->latest()->paginate(20)->withQueryString();

        return PaginatedProps::from($paginator, fn (DatabaseNotification $n) => $this->present($n));
    }

    public function unread(User $user): int
    {
        return $this->query($user)->whereNull('read_at')->count();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recent(User $user, int $limit = 8): array
    {
        return $this->query($user)->latest()->limit($limit)->get()->map(fn (DatabaseNotification $n) => $this->present($n))->all();
    }

    public function find(User $user, string $id): DatabaseNotification
    {
        return $this->query($user)->whereKey($id)->first() ?? throw new NotFoundHttpException;
    }

    public function markRead(User $user, string $id): DatabaseNotification
    {
        $notification = $this->find($user, $id);
        $notification->markAsRead();

        return $notification;
    }

    public function markAllRead(User $user): int
    {
        return $this->query($user)->whereNull('read_at')->update(['read_at' => now()]);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(DatabaseNotification $notification): array
    {
        $data = $notification->data;
        $category = (string) ($data['category'] ?? 'account');

        return [
            'id' => $notification->id,
            'category' => $category,
            'categoryLabel' => MessageCategory::tryFrom($category)?->label() ?? ($category === 'subscription' ? 'Subscription' : 'Notice'),
            'title' => (string) ($data['title'] ?? ''),
            'body' => (string) ($data['body'] ?? ''),
            'url' => $this->safeUrl($data['url'] ?? null),
            'read' => $notification->read_at !== null,
            'readAt' => $notification->read_at?->toIso8601String(),
            'createdAt' => $notification->created_at?->toIso8601String(),
        ];
    }

    /** Links are paths inside the school's own site; anything else is dropped. */
    private function safeUrl(mixed $url): ?string
    {
        return is_string($url) && preg_match('#^/(school|portal)(/|$)#', $url) === 1 ? $url : null;
    }
}
