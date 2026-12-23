<?php

namespace App\Services\Platform;

use App\Enums\SchoolStatus;
use App\Enums\SupportTicketPriority;
use App\Models\Platform\School;
use App\Models\Platform\SupportTicket;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Real data only. Anything that depends on a later phase (subscriptions, billing, students, SMS) is reported
 * as unavailable by the controller rather than estimated here.
 */
class PlatformDashboardService
{
    public function __construct(private readonly PlatformActivityService $activity) {}

    /**
     * @return array<string, mixed>
     */
    public function data(User $user): array
    {
        $counts = School::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'schools' => [
                'total' => (int) $counts->sum(),
                'onboarding' => (int) ($counts[SchoolStatus::Onboarding->value] ?? 0),
                'active' => (int) ($counts[SchoolStatus::Active->value] ?? 0),
                'suspended' => (int) ($counts[SchoolStatus::Suspended->value] ?? 0),
                'deactivated' => (int) ($counts[SchoolStatus::Deactivated->value] ?? 0),
            ],
            'registrations' => $this->registrationsByMonth(6),
            'recentSchools' => School::query()->with('primaryDomain')->latest('id')->limit(5)->get()->map(fn (School $s): array => [
                'publicId' => $s->public_id,
                'name' => $s->name,
                'code' => $s->code,
                'status' => $s->status->value,
                'domain' => $s->primaryDomain?->domain,
                'createdAt' => $s->created_at->toIso8601String(),
            ])->all(),
            'support' => [
                'open' => SupportTicket::query()->active()->count(),
                'urgent' => SupportTicket::query()->active()->where('priority', SupportTicketPriority::Urgent->value)->count(),
                'unassigned' => SupportTicket::query()->active()->whereNull('assigned_to')->count(),
            ],
            'recentActivity' => $this->activity->recent(6),
        ];
    }

    /**
     * Subscription counts by status (Phase 6). Separate from the school account status.
     *
     * @return array<string, int>
     */
    public function subscriptions(): array
    {
        $counts = SchoolSubscription::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'trial' => (int) ($counts['trial'] ?? 0),
            'active' => (int) ($counts['active'] ?? 0),
            'pendingPayment' => (int) ($counts['pending_payment'] ?? 0),
            'pastDue' => (int) (($counts['past_due'] ?? 0) + ($counts['grace_period'] ?? 0)),
            'expired' => (int) ($counts['expired'] ?? 0),
            'cancelled' => (int) ($counts['cancelled'] ?? 0),
            'trialEndingSoon' => SchoolSubscription::query()->where('status', 'trial')->whereBetween('trial_ends_at', [now(), now()->addDays((int) config('subscriptions.trial.reminder_days'))])->count(),
        ];
    }

    /**
     * @return array<int, array{month: string, label: string, total: int}>
     */
    private function registrationsByMonth(int $months): array
    {
        $start = Carbon::now()->startOfMonth()->subMonths($months - 1);
        $created = School::query()->where('created_at', '>=', $start)->pluck('created_at');
        $series = [];

        for ($i = 0; $i < $months; $i++) {
            $month = $start->copy()->addMonths($i);
            $series[$month->format('Y-m')] = ['month' => $month->format('Y-m'), 'label' => $month->format('M'), 'total' => 0];
        }

        foreach ($created as $date) {
            $key = $date->format('Y-m');

            if (isset($series[$key])) {
                $series[$key]['total']++;
            }
        }

        return array_values($series);
    }
}
