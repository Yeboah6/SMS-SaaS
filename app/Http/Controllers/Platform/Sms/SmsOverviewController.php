<?php

namespace App\Http\Controllers\Platform\Sms;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Platform\School;
use App\Models\Sms\SmsMessage;
use App\Models\Sms\SmsProvider;
use App\Services\Sms\SmsPresenter;
use App\Services\Sms\SmsProviderManager;
use App\Services\Sms\SmsProviderService;
use App\Support\PaginatedProps;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 13. The platform's SMS overview (platform.sms.view): which provider sends, the policy, the last 30 days across
 * schools, and every school's wallet with its use. Message texts are never shown to the platform.
 */
class SmsOverviewController extends Controller
{
    public function __invoke(Request $request, SmsProviderManager $manager, SmsProviderService $providers, SmsPresenter $sms): Response
    {
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $search = trim((string) ($filters['search'] ?? ''));
        $current = $manager->current();

        $schools = School::query()->leftJoin('sms_wallets', 'sms_wallets.school_id', '=', 'schools.id')
            ->when($search !== '', fn ($q) => $q->where('schools.name', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->orderBy('schools.name')
            ->select(['schools.id', 'schools.public_id', 'schools.name', 'sms_wallets.balance', 'sms_wallets.included_balance'])
            ->paginate(25)->withQueryString();
        $usage = SmsMessage::query()->whereIn('school_id', $schools->getCollection()->pluck('id'))->where('created_at', '>=', now()->subDays(30))
            ->selectRaw('school_id, COUNT(*) as messages, COALESCE(SUM(charged_credits - refunded_credits), 0) as credits')
            ->groupBy('school_id')->get()->keyBy('school_id');

        return Inertia::render('platform/sms/index', [
            'provider' => $current ? $providers->present($current) : null,
            'providerCount' => SmsProvider::query()->count(),
            'counts' => $sms->counts(SmsMessage::query()->where('created_at', '>=', now()->subDays(30))),
            'policy' => $sms->policy(),
            'schools' => PaginatedProps::from($schools, fn ($s) => [
                'id' => $s->public_id,
                'name' => $s->name,
                'balance' => (int) ($s->balance ?? 0),
                'included' => (int) ($s->included_balance ?? 0),
                'purchased' => (int) ($s->balance ?? 0) - (int) ($s->included_balance ?? 0),
                'messages' => (int) ($usage[$s->id]->messages ?? 0),
                'credits' => (int) ($usage[$s->id]->credits ?? 0),
            ]),
            'filters' => ['search' => $search],
            'can' => ['manage' => $request->user()->can(Permission::PlatformSmsManage->value)],
        ]);
    }
}
