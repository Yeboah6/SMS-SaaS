<?php

namespace App\Enums\Subscriptions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** How often a subscription is billed. Billing periods never depend on the school's academic calendar. */
enum BillingFrequency: string
{
    case Monthly = 'monthly';
    case Termly = 'termly';
    case Annual = 'annual';

    /** Length of one billing period in calendar months. */
    public function months(): int
    {
        return match ($this) {
            self::Monthly => 1,
            self::Termly => max(1, (int) config('subscriptions.billing.termly_months')),
            self::Annual => 12,
        };
    }

    /** End of a period that starts at $start. Month overflow is clamped (31 Jan + 1 month = 28/29 Feb). */
    public function periodEnd(CarbonInterface $start): CarbonImmutable
    {
        return CarbonImmutable::instance($start)->addMonthsNoOverflow($this->months());
    }

    public function label(): string
    {
        return match ($this) {
            self::Monthly => 'Monthly',
            self::Termly => 'Termly',
            self::Annual => 'Annual',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $f): string => $f->value, self::cases());
    }
}
