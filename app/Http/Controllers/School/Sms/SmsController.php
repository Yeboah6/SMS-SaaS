<?php

namespace App\Http\Controllers\School\Sms;

use App\Enums\Communication\MessageCategory;
use App\Enums\Permission;
use App\Enums\Sms\SmsDeliveryStatus;
use App\Enums\Sms\SmsMessageStatus;
use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\SmsTransactionType;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\Sms\SmsMessage;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SmsWalletTransaction;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Services\Sms\SmsDispatcher;
use App\Services\Sms\SmsPresenter;
use App\Services\Subscriptions\AddonPurchasePresenter;
use App\Services\Subscriptions\SubscriptionPresenter;
use App\Services\Tenancy\SchoolContext;
use App\Support\PaginatedProps;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 13. The school's SMS wallet and message log (sms.view). The wallet, the term allowances, the top-ups and the
 * log all come from the ledger and the message records; nothing here changes a balance. The text of a message is shown
 * only to holders of sms.send (the people who may write one); everyone else sees who, when, status and credits.
 */
class SmsController extends Controller
{
    public function __construct(private readonly SchoolContext $context) {}

    public function index(Request $request, SmsPresenter $sms, SmsDispatcher $dispatcher, SubscriptionPresenter $subscriptions, AddonPurchasePresenter $purchases): Response
    {
        $school = $this->context->schoolOrFail();
        $user = $request->user();
        $subscription = SchoolSubscription::query()->first();
        $canBuy = $subscription !== null && $subscription->status === SubscriptionStatus::Active && ! $subscription->cancel_at_period_end;

        $ledger = SmsWalletTransaction::query()->with('academicTerm:id,name')->latest('id')->paginate(20)->withQueryString();
        $allowances = SmsWalletTransaction::query()->with('academicTerm:id,name')
            ->whereIn('type', [SmsTransactionType::Allowance->value, SmsTransactionType::Expiry->value])->latest('id')->limit(12)->get();
        $topUps = SubscriptionAddon::query()->where('type', AddonType::SmsCredits->value)->latest('id')->limit(10)->get();

        return Inertia::render('school/sms/index', [
            'wallet' => $sms->wallet($school),
            'unavailable' => $dispatcher->unavailableReason($school),
            'counts' => $sms->counts(SmsMessage::query()->where('created_at', '>=', now()->subDays(30))),
            'ledger' => PaginatedProps::from($ledger, fn (SmsWalletTransaction $t) => $sms->ledgerRow($t)),
            'allowances' => $allowances->map(fn (SmsWalletTransaction $t) => $sms->ledgerRow($t))->all(),
            'plan' => $subscription ? [
                'name' => $subscription->plan?->name,
                'allowancePerTerm' => $subscription->sms_allowance_override ?? $subscription->plan?->sms_allowance_per_term,
                'status' => $subscription->status->value,
            ] : null,
            'topUpAddons' => $canBuy ? array_values(array_filter($subscriptions->purchasableAddons($subscription), fn (array $a) => $a['type'] === AddonType::SmsCredits->value)) : [],
            'topUps' => $purchases->rows($topUps),
            'currency' => (string) config('subscriptions.currency'),
            'can' => [
                'send' => $user->can(Permission::SmsSend->value),
                'buy' => $canBuy && $user->can(Permission::SubscriptionManage->value),
                'withdraw' => $user->can(Permission::SubscriptionManage->value),
                'pay' => $user->can(Permission::SubscriptionPay->value),
            ],
        ]);
    }

    public function messages(Request $request, SmsPresenter $sms): Response
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_column(SmsMessageStatus::cases(), 'value'))],
            'delivery' => ['nullable', Rule::in(array_column(SmsDeliveryStatus::cases(), 'value'))],
            'category' => ['nullable', Rule::in(array_column(MessageCategory::cases(), 'value'))],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim((string) ($filters['search'] ?? ''));
        $withContent = $request->user()->can(Permission::SmsSend->value);

        $page = SmsMessage::query()->with(['batch:id,public_id', 'provider:id,name'])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['delivery'] ?? null, fn ($q, $d) => $q->where('delivery_status', $d))
            ->when($filters['category'] ?? null, fn ($q, $c) => $q->where('category', $c))
            // Names only: numbers are not searchable from the log, so the list cannot be used to look people up.
            ->when($search !== '', fn ($q) => $q->where('recipient_name', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->latest('id')->paginate(30)->withQueryString();

        return Inertia::render('school/sms/messages', [
            'messages' => PaginatedProps::from($page, fn (SmsMessage $m) => $sms->messageRow($m, $withContent)),
            'filters' => ['status' => $filters['status'] ?? '', 'delivery' => $filters['delivery'] ?? '', 'category' => $filters['category'] ?? '', 'search' => $search],
            'statuses' => SmsPresenter::options(SmsMessageStatus::cases()),
            'deliveryStatuses' => SmsPresenter::options(SmsDeliveryStatus::cases()),
            'categories' => SmsPresenter::options(MessageCategory::cases()),
            'withContent' => $withContent,
        ]);
    }
}
