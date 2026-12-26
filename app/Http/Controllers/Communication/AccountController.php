<?php

namespace App\Http\Controllers\Communication;

use App\Enums\Communication\MessageCategory;
use App\Enums\People\ContactMethod;
use App\Http\Controllers\Communication\Concerns\ResolvesArea;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Communication\NotificationPreferences;
use App\Services\Portal\PortalAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 12. The member's own account in this school: name, password, notification preferences and, for parents, the
 * contact details on their guardian record. Nothing here changes roles, memberships, the email address used to sign in,
 * or the links between guardians and children (those stay with the school's administration).
 */
class AccountController extends Controller
{
    use ResolvesArea;

    public function __construct(
        private readonly NotificationPreferences $preferences,
        private readonly PortalAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    public function show(Request $request): Response
    {
        $user = $request->user();
        $guardian = $this->access->guardian($user);

        return Inertia::render($this->area($request).'/account/show', [
            'profile' => ['name' => $user->name, 'email' => $user->email],
            'contact' => $guardian ? [
                'phone' => $guardian->phone,
                'alternative_phone' => $guardian->alternative_phone,
                'address_line' => $guardian->address_line,
                'city' => $guardian->city,
                'preferred_contact_method' => $guardian->preferred_contact_method?->value,
            ] : null,
            'contactMethods' => ContactMethod::options(),
            'preferences' => $this->preferences->matrix($user, $this->categories($user)),
        ]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $user = $request->user();

        if ($user->name !== $data['name']) {
            $user->forceFill(['name' => $data['name']])->save();
            $this->audit->record('account.profile_updated', $user, ['fields' => ['name']], actor: $user);
        }

        return back()->with('success', 'Your name has been saved.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::default()],
        ]);

        $user = $request->user();
        $user->forceFill(['password' => $data['password']])->save();
        $request->session()->regenerate();
        $this->audit->record('account.password_changed', $user, [], actor: $user);

        return back()->with('success', 'Your password has been changed.');
    }

    public function updatePreferences(Request $request): RedirectResponse
    {
        $data = $request->validate(['preferences' => ['required', 'array']]);
        $this->preferences->update($request->user(), $this->categories($request->user()), $data['preferences']);

        return back()->with('success', 'Your notification preferences have been saved.');
    }

    /** Parents keep the contact details on their own guardian record up to date. The email address is not changed here. */
    public function updateContact(Request $request): RedirectResponse
    {
        $guardian = $this->access->guardian($request->user()) ?? abort(404);
        $phone = ['string', 'max:32', 'regex:/^\+?[0-9 ()-]{7,20}$/'];
        $data = $request->validate([
            'phone' => ['required', ...$phone],
            'alternative_phone' => ['nullable', ...$phone],
            'address_line' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'preferred_contact_method' => ['nullable', Rule::in(ContactMethod::values())],
        ]);

        $guardian->forceFill($data);
        $changed = array_keys($guardian->getDirty());

        if ($changed !== []) {
            $guardian->save();
            // Which fields changed, never their values.
            $this->audit->record('guardians.contact_updated', $guardian, ['fields' => $changed, 'by' => 'guardian'], actor: $request->user());
        }

        return back()->with('success', 'Your contact details have been saved.');
    }

    /**
     * The kinds of message this member can receive here: announcements and account notices for everyone; academic,
     * attendance and fee messages for parents; academic messages for students.
     *
     * @return array<int, MessageCategory>
     */
    private function categories(User $user): array
    {
        $categories = [MessageCategory::Announcements];

        if ($this->access->guardian($user) !== null) {
            array_push($categories, MessageCategory::Academic, MessageCategory::Attendance, MessageCategory::Fees, MessageCategory::Payments);
        } elseif ($this->access->student($user) !== null) {
            $categories[] = MessageCategory::Academic;
        }

        $categories[] = MessageCategory::Account;

        return $categories;
    }
}
