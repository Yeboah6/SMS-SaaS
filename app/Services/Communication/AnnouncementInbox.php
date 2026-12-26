<?php

namespace App\Services\Communication;

use App\Enums\Communication\AnnouncementStatus;
use App\Models\Communication\Announcement;
use App\Models\Communication\AnnouncementRecipient;
use App\Models\User;
use App\Support\PaginatedProps;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Phase 12. The announcements a member received in the current school: published (not archived) announcements with a
 * recipient row for them. Nothing else is ever shown, whatever the URL asks for.
 */
class AnnouncementInbox
{
    public function query(User $user): Builder
    {
        return Announcement::query()->where('status', AnnouncementStatus::Published->value)
            ->whereIn('id', AnnouncementRecipient::query()->where('user_id', $user->getKey())->select('announcement_id'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recent(User $user, int $limit = 5): array
    {
        $items = $this->query($user)->latest('published_at')->limit($limit)->get();
        $read = $this->readMap($user, $items->modelKeys());

        return $items->map(fn (Announcement $a) => $this->present($a, $read[$a->getKey()] ?? null, false))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function page(User $user, ?string $category): array
    {
        $paginator = $this->query($user)->when($category, fn ($q) => $q->where('category', $category))
            ->latest('published_at')->paginate(15)->withQueryString();
        $read = $this->readMap($user, $paginator->getCollection()->modelKeys());

        return PaginatedProps::from($paginator, fn (Announcement $a) => $this->present($a, $read[$a->getKey()] ?? null, false));
    }

    /** Opens one received announcement and marks it read. */
    public function open(User $user, string $publicId): array
    {
        $announcement = $this->query($user)->where('public_id', $publicId)->with('publisher:id,name')->first() ?? throw new NotFoundHttpException;
        $recipient = AnnouncementRecipient::query()->where('announcement_id', $announcement->getKey())->where('user_id', $user->getKey())->first();

        if ($recipient !== null && $recipient->read_at === null) {
            $recipient->forceFill(['read_at' => now()])->save();
        }

        return $this->present($announcement, $recipient?->read_at?->toIso8601String(), true);
    }

    public function unread(User $user): int
    {
        return AnnouncementRecipient::query()->where('user_id', $user->getKey())->whereNull('read_at')
            ->whereIn('announcement_id', Announcement::query()->where('status', AnnouncementStatus::Published->value)->select('id'))->count();
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, string|null>
     */
    private function readMap(User $user, array $ids): array
    {
        return AnnouncementRecipient::query()->where('user_id', $user->getKey())->whereIn('announcement_id', $ids ?: [0])
            ->get(['announcement_id', 'read_at'])->mapWithKeys(fn ($r) => [(int) $r->announcement_id => $r->read_at?->toIso8601String()])->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Announcement $a, ?string $readAt, bool $full): array
    {
        return [
            'id' => $a->public_id,
            'title' => $a->title,
            'category' => $a->category->value,
            'categoryLabel' => $a->category->label(),
            'important' => $a->is_important,
            'excerpt' => mb_strimwidth($a->body, 0, 220, '…'),
            'body' => $full ? $a->body : null,
            'publishedAt' => $a->published_at?->toIso8601String(),
            'publishedBy' => $full ? $a->publisher?->name : null,
            'read' => $readAt !== null,
        ];
    }
}
