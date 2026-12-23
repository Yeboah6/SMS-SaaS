<?php

namespace App\Http\Controllers\Platform;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\StorePlatformUserRequest;
use App\Models\User;
use App\Services\Authorization\PlatformAccess;
use App\Services\Platform\PlatformActivityService;
use App\Services\Platform\PlatformUserService;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PlatformUserController extends Controller
{
    public function __construct(private readonly PlatformUserService $users) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::in(PlatformRole::values())],
            'status' => ['nullable', Rule::enum(UserStatus::class)],
        ]);

        return Inertia::render('platform/users/index', [
            'users' => PaginatedProps::from($this->users->paginate($filters), fn (User $u): array => $this->summary($u)),
            'filters' => ['q' => $filters['q'] ?? '', 'role' => $filters['role'] ?? '', 'status' => $filters['status'] ?? ''],
            'options' => ['roles' => PlatformRole::values(), 'statuses' => array_map(fn (UserStatus $s) => $s->value, UserStatus::cases())],
            'can' => ['create' => $request->user()->can('createPlatformUser', User::class)],
        ]);
    }

    public function create(Request $request, PlatformAccess $platform): Response
    {
        Gate::authorize('createPlatformUser', User::class);

        return Inertia::render('platform/users/create', ['roles' => $this->grantableRoles($request->user())]);
    }

    public function store(StorePlatformUserRequest $request): RedirectResponse
    {
        $user = $this->users->create($request->user(), $request->validated('name'), $request->validated('email'), PlatformRole::from($request->validated('role')));

        return redirect()->route('platform.users.show', $user)->with('success', 'Platform administrator added');
    }

    public function show(Request $request, int $user, PlatformActivityService $activity): Response
    {
        $target = $this->users->find($user);
        $viewer = $request->user();

        return Inertia::render('platform/users/show', [
            'user' => $this->summary($target) + ['createdAt' => $target->created_at->toIso8601String(), 'suspendedAt' => $target->suspended_at?->toIso8601String()],
            'activity' => PaginatedProps::from($this->users->activityFor($target), fn ($log) => $activity->present($log)),
            'roles' => $this->grantableRoles($viewer),
            'can' => [
                'assignRoles' => $viewer->can('assignPlatformRole', $target),
                'manageAccount' => $viewer->can('manageAccount', $target),
            ],
            'isSelf' => $viewer->is($target),
        ]);
    }

    public function assignRole(Request $request, int $user): RedirectResponse
    {
        $data = $request->validate(['role' => ['required', Rule::in(PlatformRole::values())]]);
        $this->users->assignRole($request->user(), $this->users->find($user), PlatformRole::from($data['role']));

        return back()->with('success', 'Role assigned');
    }

    public function removeRole(Request $request, int $user, string $role): RedirectResponse
    {
        $this->users->removeRole($request->user(), $this->users->find($user), PlatformRole::tryFrom($role) ?? abort(404));

        return back()->with('success', 'Role removed');
    }

    public function updateStatus(Request $request, int $user): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::enum(UserStatus::class)]]);
        $this->users->setStatus($request->user(), $this->users->find($user), UserStatus::from($data['status']));

        return back()->with('success', 'Account updated');
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'roles' => $user->roles->pluck('name')->sort()->values()->all(),
            'status' => $user->status->value,
            'lastLoginAt' => $user->last_login_at?->toIso8601String(),
            'createdAt' => $user->created_at->toIso8601String(),
        ];
    }

    /**
     * Only roles the signed-in administrator could actually hand out (they must hold every permission of the role).
     *
     * @return array<int, string>
     */
    private function grantableRoles(User $actor): array
    {
        return collect(PlatformRole::cases())
            ->filter(fn (PlatformRole $role) => collect($role->permissions())->every(fn ($p) => $actor->hasPermissionTo($p->value)))
            ->map(fn (PlatformRole $role) => $role->value)->values()->all();
    }
}
