<?php

namespace App\Http\Controllers\School\Settings;

use App\Enums\People\GuardianRelationship;
use App\Http\Controllers\Controller;
use App\Services\People\NumberingService;
use App\Services\People\PeopleSettings;
use App\Services\People\StaffIdentityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Admission and staff numbering, the internal identity namespace and the school's own relationship types. */
class PeopleSettingsController extends Controller
{
    public function __construct(private readonly PeopleSettings $settings) {}

    public function edit(NumberingService $numbers, StaffIdentityService $identities): Response
    {
        return Inertia::render('school/settings/people', [
            'values' => $this->settings->all(),
            'examples' => [
                'admission' => $numbers->admissionExample((int) now()->year),
                'staff' => $numbers->staffExample(),
                'identity' => 'firstname.lastname@'.$identities->domain(),
            ],
            'builtInRelationships' => GuardianRelationship::options(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->settings->update($request->user(), $request->only(array_keys($this->settings->definitions())));

        return back()->with('success', 'People settings saved. New numbers follow the new format; existing numbers are unchanged.');
    }
}
