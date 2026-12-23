<?php

namespace App\Http\Middleware;

use App\Enums\Permission;
use App\Http\Resources\SchoolBrandingResource;
use App\Notifications\Platform\PlatformAlert;
use App\Services\Authorization\AccessSummary;
use App\Services\Platform\PlatformSettings;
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
}
