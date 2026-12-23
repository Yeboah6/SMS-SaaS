<?php

namespace App\Http\Controllers\School;

use App\Http\Controllers\Controller;
use App\Services\Authorization\RoleManagementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RoleController extends Controller
{
    public function __construct(private readonly RoleManagementService $roles) {}

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $this->roles->create($request->user(), $data['name'], $data['permissions'] ?? []);

        return back()->with('success', 'Role created');
    }

    public function update(Request $request, string $role): RedirectResponse
    {
        $data = $this->validated($request);
        $this->roles->update($request->user(), $this->roles->find($role), $data['name'], $data['permissions'] ?? []);

        return back()->with('success', 'Role updated');
    }

    public function destroy(Request $request, string $role): RedirectResponse
    {
        $this->roles->delete($request->user(), $this->roles->find($role));

        return back()->with('success', 'Role deleted');
    }

    /**
     * @return array{name: string, permissions?: array<int, string>}
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'permissions' => ['array'],
            'permissions.*' => ['string', 'max:100'],
        ]);
    }
}
