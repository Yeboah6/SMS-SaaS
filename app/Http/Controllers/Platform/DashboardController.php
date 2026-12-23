<?php

namespace App\Http\Controllers\Platform;

use App\Enums\Payments\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Payments\Payment;
use App\Services\Platform\PlatformDashboardService;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, PlatformDashboardService $dashboard): Response
    {
        return Inertia::render('platform/dashboard', [
            ...$dashboard->data($request->user()),
            'subscriptions' => $dashboard->subscriptions(),
            // Recorded payments only (Phase 7), and only for users who may see billing.
            'payments' => $request->user()->can('platform.billing.view') ? $this->payments() : null,
            // Sections whose data does not exist yet. They are shown as "pending", never with estimated numbers.
            'pending' => [
                'revenue' => ['available' => false, 'phase' => 'Revenue reporting', 'message' => 'Recurring revenue (MRR/ARR) reporting is not built yet. Payments actually collected are listed under Billing and payments.'],
                'students' => ['available' => false, 'phase' => 'Student management', 'message' => 'Active student enrolment counts appear once student enrolment exists.'],
                'sms' => ['available' => false, 'phase' => 'Phase 13', 'message' => 'SMS usage and allowances appear once SMS is implemented.'],
            ],
        ]);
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
