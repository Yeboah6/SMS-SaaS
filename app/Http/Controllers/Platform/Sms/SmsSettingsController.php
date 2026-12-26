<?php

namespace App\Http\Controllers\Platform\Sms;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Services\Sms\SmsSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 13. The platform SMS policy (no secrets): charging per segment, refunds for undelivered texts, what happens to
 * an unused term allowance, trial allowances and limits. Viewing needs platform.sms.view, changing platform.sms.manage.
 * The SMS allowance per term itself is set on each plan (Plans and pricing).
 */
class SmsSettingsController extends Controller
{
    public function show(Request $request, SmsSettings $settings): Response
    {
        return Inertia::render('platform/sms/settings', [
            'settings' => $settings->all(),
            'can' => ['manage' => $request->user()->can(Permission::PlatformSmsManage->value)],
        ]);
    }

    public function update(Request $request, SmsSettings $settings): RedirectResponse
    {
        $settings->update($request->user(), $request->validate(SmsSettings::rules()));

        return back()->with('success', 'SMS policy saved.');
    }
}
