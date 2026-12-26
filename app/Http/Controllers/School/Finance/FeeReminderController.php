<?php

namespace App\Http\Controllers\School\Finance;

use App\Http\Controllers\Controller;
use App\Models\People\Student;
use App\Services\Communication\FamilyMessages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Phase 12. Sends a fee reminder to a student's guardians (finance.invoices.manage), at most once per student per day. */
class FeeReminderController extends Controller
{
    public function __invoke(Request $request, Student $student, FamilyMessages $messages): RedirectResponse
    {
        $counts = $messages->feeReminder($request->user(), $student);

        if ($counts['in_app'] + $counts['email'] + $counts['sms'] === 0) {
            return back()->with('error', $counts['duplicates'] > 0
                ? 'A reminder was already sent today.'
                : 'No reminder was sent: the guardians have switched fee messages off, or the school has no channel on for them.');
        }

        return back()->with('success', "Reminder sent: {$counts['in_app']} in the app, {$counts['email']} email(s) queued".($counts['sms'] > 0 ? ", {$counts['sms']} SMS queued." : '.'));
    }
}
