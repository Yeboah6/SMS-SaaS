<?php

namespace App\Http\Controllers\Platform;

use App\Enums\Payments\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Payments\Payment;
use App\Models\Sms\SmsMessage;
use App\Models\Subscriptions\SmsWallet;
use App\Services\Platform\PlatformAnalytics;
use App\Services\Platform\PlatformDashboardService;
use App\Services\Sms\SmsProviderManager;
use App\Services\Students\ActiveStudentCounter;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, PlatformDashboardService $dashboard, PlatformAnalytics $analytics, ActiveStudentCounter $counter): Response
    {
        return Inertia::render('platform/dashboard', [
            ...$dashboard->data($request->user()),
            'subscriptions' => $dashboard->subscriptions(),
            // Recorded payments only (Phase 7), and only for users who may see billing.
            'payments' => $request->user()->can('platform.billing.view') ? $this->payments() : null,
            // Phase 13: SMS figures from the SMS tables, for users who may see SMS.
            'sms' => $request->user()->can('platform.sms.view') ? $this->sms() : null,
            // Phase 14: recurring revenue (definition in PlatformAnalytics; unpriced subscriptions are counted, not
            // estimated) for users who may see billing, and active students counted from enrolments.
            'revenue' => $request->user()->can('platform.billing.view') ? $analytics->mrrSummary() : null,
            'students' => $this->students($counter),
        ]);
    }

    /**
     * @return array{active: int, schools: int}
     */
    private function students(ActiveStudentCounter $counter): array
    {
        $counts = array_filter($counter->activeCountsBySchool());

        return ['active' => array_sum($counts), 'schools' => count($counts)];
    }

    /**
     * @return array{provider: bool, messages30d: int, failed30d: int, credits30d: int, walletCredits: int}
     */
    private function sms(): array
    {
        $usage = SmsMessage::query()->where('created_at', '>=', now()->subDays(30))
            ->selectRaw("COUNT(*) as messages, COALESCE(SUM(status = 'failed'), 0) as failed, COALESCE(SUM(charged_credits - refunded_credits), 0) as credits")
            ->first();

        return [
            'provider' => app(SmsProviderManager::class)->current() !== null,
            'messages30d' => (int) ($usage->messages ?? 0),
            'failed30d' => (int) ($usage->failed ?? 0),
            'credits30d' => (int) ($usage->credits ?? 0),
            'walletCredits' => (int) SmsWallet::query()->sum('balance'),
        ];
    }

    /**
     * @return array{collected: array<int, array{currency: string, amount: string}>, failed7d: int, review: int, awaiting: int}
     */
    private function payments(): array
    {
        $collected = Payment::query()->whereIn('status', [PaymentStatus::Successful->value, PaymentStatus::PartiallyRefunded->value, PaymentStatus::Refunded->value])
            ->where('paid_at', '>=', now()->startOfMonth())
            ->select('currency', DB::raw('sum(amount) as total'), DB::raw('sum(refunded_amount) as refunded'))->groupBy('currency')->get()
            ->map(fn ($row) => ['currency' => $row->currency, 'amount' => Money::of((string) $row->total, $row->currency)->minus(Money::of((string) $row->refunded, $row->currency))->amount()])
            ->values()->all();

        return [
            'collected' => $collected,
            'failed7d' => Payment::query()->whereIn('status', [PaymentStatus::Failed->value, PaymentStatus::Expired->value])->where('updated_at', '>=', now()->subDays(7))->count(),
            'review' => Payment::query()->where('review_status', 'review')->count(),
            'awaiting' => Payment::query()->whereIn('status', [PaymentStatus::Pending->value, PaymentStatus::Processing->value])->whereHas('attempts')->count(),
        ];
    }
}
