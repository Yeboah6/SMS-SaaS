<?php

namespace App\Http\Middleware;

use App\Enums\Permission;
use App\Http\Resources\SchoolBrandingResource;
use App\Notifications\Platform\PlatformAlert;
use App\Services\Authorization\AccessSummary;
use App\Services\Communication\AnnouncementInbox;
use App\Services\Communication\NotificationCenter;
use App\Services\Platform\PlatformSettings;
use App\Services\Portal\PortalAccess;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => fn () => $request->user()?->only(['id', 'name', 'email']),
            ],
            'tenant' => fn () => $this->tenant(),
            'platform' => fn () => $this->platform(),
            'platformNotifications' => fn () => $this->platformNotifications($request),
            'schoolNotifications' => fn () => $this->schoolNotifications($request),
            'portal' => fn () => $this->portal($request),
            'authorization' => fn () => app(AccessSummary::class)->for($request->user()),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'status' => fn () => $request->session()->get('status'),
            ],
        ];
    }

    /**
     * @return array{context: string, school: array<string, mixed>|null}
     */
    private function tenant(): array
    {
        $school = app(SchoolContext::class)->school();

        if ($school === null) {
            return ['context' => 'platform', 'school' => null];
        }

        $school->loadMissing('profile');

        return ['context' => 'school', 'school' => SchoolBrandingResource::make($school)->resolve()];
    }

    /**
     * @return array{name: string, logoUrl: string|null, supportEmail: string|null}
     */
    private function platform(): array
    {
        $settings = app(PlatformSettings::class);

        return [
            'name' => (string) $settings->get('general.platform_name'),
            'logoUrl' => $settings->logoUrl(),
            'supportEmail' => $settings->get('general.support_email') ?: null,
        ];
    }

    /**
     * The bell in the platform header: unread count and the latest few notifications of the signed-in administrator.
     *
     * @return array{unread: int, recent: array<int, array<string, mixed>>}|null
     */
    private function platformNotifications(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null || ! app(SchoolContext::class)->isPlatform() || ! $user->hasPermissionTo(Permission::PlatformNotificationsView->value)) {
            return null;
        }

        return [
            'unread' => $user->unreadNotifications()->where('type', PlatformAlert::class)->count(),
            'recent' => $user->notifications()->where('type', PlatformAlert::class)->latest()->limit(8)->get()->map(fn ($n): array => [
                'id' => $n->id,
                'category' => $n->data['category'] ?? 'system',
                'title' => $n->data['title'] ?? '',
                'body' => $n->data['body'] ?? '',
                'url' => $n->data['url'] ?? null,
                'read' => $n->read_at !== null,
                'createdAt' => $n->created_at->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * Phase 12. The bell in the school and portal header: the signed-in member's unread notifications and the latest few,
     * of the current school only (notifications.school_id), plus unread announcements. Never another school's.
     *
     * @return array{unread: int, recent: array<int, array<string, mixed>>, announcementsUnread: int, base: string}|null
     */
    private function schoolNotifications(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null || ! app(SchoolContext::class)->hasSchool()) {
            return null;
        }

        $center = app(NotificationCenter::class);

        return [
            'unread' => $center->unread($user),
            'recent' => $center->recent($user, 6),
            'announcementsUnread' => app(AnnouncementInbox::class)->unread($user),
            'base' => app(PortalAccess::class)->usesPortal($user) ? '/portal' : '/school',
        ];
    }

    /**
     * Phase 12. What the portal menu shows: which portal areas the member has in this school (teacher, parent, student)
     * and the first names of their own linked children. Only for members with portal access.
     *
     * @return array<string, mixed>|null
     */
    private function portal(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null || ! app(SchoolContext::class)->hasSchool() || ! $user->checkPermissionTo(Permission::PortalAccess->value)) {
            return null;
        }

        $access = app(PortalAccess::class);

        return $access->personas($user) + ['usesPortal' => $access->usesPortal($user)];
    }
}
