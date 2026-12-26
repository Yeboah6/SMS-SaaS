<?php

namespace App\Http\Controllers\Platform\Sms;

use App\Enums\Permission;
use App\Enums\Subscriptions\SmsTransactionType;
use App\Http\Controllers\Controller;
use App\Models\Platform\School;
use App\Models\Sms\SmsMessage;
use App\Models\Subscriptions\SmsWalletTransaction;
use App\Services\Sms\SmsPresenter;
use App\Services\Subscriptions\SmsWalletService;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 13. One school's SMS wallet as the platform sees it (platform.sms.view): ledger, term allowances, use and the
 * ledger check. A manual adjustment needs platform.sms.manage and a reason; each form carries a one-time key, so a
 * double submission is recorded once. Balances are never set directly: every change is a ledger entry.
 */
class SchoolSmsController extends Controller
{
    public function show(Request $request, School $school, SmsPresenter $sms, SmsWalletService $wallet): Response
    {
        $ledger = SmsWalletTransaction::query()->forSchool($school)->with('academicTerm:id,name')->latest('id')->paginate(25)->withQueryString();
        $allowances = SmsWalletTransaction::query()->forSchool($school)->with('academicTerm:id,name')
            ->whereIn('type', [SmsTransactionType::Allowance->value, SmsTransactionType::Expiry->value])->latest('id')->limit(12)->get();

        return Inertia::render('platform/sms/school', [
            'school' => ['id' => $school->public_id, 'name' => $school->name],
            'wallet' => $sms->wallet($school),
            'check' => $wallet->check($school),
            'counts' => $sms->counts(SmsMessage::query()->forSchool($school)->where('created_at', '>=', now()->subDays(30))),
            'ledger' => PaginatedProps::from($ledger, fn (SmsWalletTransaction $t) => $sms->ledgerRow($t)),
            'allowances' => $allowances->map(fn (SmsWalletTransaction $t) => $sms->ledgerRow($t))->all(),
            'adjustKey' => (string) Str::uuid(),
            'can' => ['adjust' => $request->user()->can(Permission::PlatformSmsManage->value)],
        ]);
    }

    public function adjust(Request $request, School $school, SmsWalletService $wallet): RedirectResponse
    {
        $data = $request->validate([
            'credits' => ['required', 'integer', 'not_in:0', 'min:-1000000', 'max:1000000'],
            'bucket' => ['required', 'in:included,purchased'],
            'reason' => ['required', 'string', 'min:5', 'max:250'],
            'key' => ['required', 'uuid'],
        ]);

        $entry = $wallet->adjust($request->user(), $school, (int) $data['credits'], $data['bucket'] === 'included', $data['reason'], 'adjust:'.$data['key']);

        return back()->with('success', "Adjustment recorded. Balance now {$entry->balance_after} credits.");
    }
}
