<?php

namespace App\Http\Controllers;

use App\Enums\InvitationStatus;
use App\Exceptions\Access\InvitationException;
use App\Models\Access\SchoolInvitation;
use App\Models\User;
use App\Services\Authorization\InvitationService;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class InvitationAcceptanceController extends Controller
{
    public function __construct(
        private readonly InvitationService $invitations,
        private readonly SchoolContext $context,
    ) {}

    public function show(Request $request, string $token): Response
    {
        $invitation = $this->invitations->find($token);

        return Inertia::render('school/invitations/accept', [
            'token' => $token,
            'state' => $this->state($invitation),
            'email' => $invitation?->email,
            'roleName' => $invitation?->intendedRole?->name,
            'schoolName' => $this->context->schoolOrFail()->name,
            'accountExists' => $invitation !== null && User::query()->where('email', $invitation->email)->exists(),
            'signedInAs' => $request->user()?->email,
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->invitations->find($token);
        $needsAccount = $invitation !== null && ! $request->user() && ! User::query()->where('email', $invitation->email)->exists();

        $registration = $needsAccount
            ? $request->validate([
                'name' => ['required', 'string', 'max:120'],
                'password' => ['required', 'confirmed', Password::default()],
            ])
            : [];

        try {
            $user = $this->invitations->accept($token, $request->user(), $registration);
        } catch (InvitationException $e) {
            if ($e->reason === InvitationException::LOGIN_REQUIRED) {
                return redirect()->guest(route('login'))->with('status', 'Sign in to accept your invitation.');
            }

            throw ValidationException::withMessages(['invitation' => $e->getMessage()]);
        }

        if (Auth::id() !== $user->getKey()) {
            Auth::login($user);
            $request->session()->regenerate();
        }

        return redirect('/school')->with('success', 'Welcome! Your invitation has been accepted.');
    }

    private function state(?SchoolInvitation $invitation): string
    {
        return match (true) {
            $invitation === null => 'invalid',
            $invitation->status === InvitationStatus::Accepted => 'accepted',
            $invitation->status === InvitationStatus::Revoked => 'revoked',
            $invitation->isExpired() => 'expired',
            default => 'valid',
        };
    }
}
