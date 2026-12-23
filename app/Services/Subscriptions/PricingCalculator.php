<?php

namespace App\Services\Subscriptions;

use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Pure, decimal-safe pricing rules. No floats; one half-up rounding to two decimals per resulting amount.
 */
class PricingCalculator
{
    /** Precision of the remaining-time fraction used for proration. */
    public const FRACTION_SCALE = 10;

    /** Annual Price = Monthly Equivalent x 12 x 0.90 (the discount percent is configured, default 10). */
    public function annualFromMonthly(Money $monthly): Money
    {
        $discount = BigDecimal::of((string) config('subscriptions.billing.annual_discount_percent'));
        $factor = BigDecimal::of(100)->minus($discount)->dividedBy(100, 4, RoundingMode::Unnecessary);

        return $monthly->times(12)->times($factor)->round();
    }

    /**
     * Fraction of a period still remaining at $at, between 0 and 1, computed on whole seconds at FRACTION_SCALE
     * decimal places (rounded down, so a school is never charged for time it does not get).
     */
    public function remainingFraction(CarbonInterface $periodStart, CarbonInterface $periodEnd, CarbonInterface $at): BigDecimal
    {
        $total = $periodEnd->getTimestamp() - $periodStart->getTimestamp();

        if ($total <= 0) {
            throw new InvalidArgumentException('A billing period must end after it starts.');
        }

        $remaining = max(0, min($total, $periodEnd->getTimestamp() - $at->getTimestamp()));

        return BigDecimal::of($remaining)->dividedBy($total, self::FRACTION_SCALE, RoundingMode::Down);
    }

    /**
     * Upgrade charge for the rest of the current period: (new period price - current period price) x remaining fraction.
     * Never negative: a cheaper target is not refunded here.
     *
     * @return array{amount: Money, fraction: string, difference: string, remaining_seconds: int, period_seconds: int}
     */
    public function proration(Money $currentPrice, Money $newPrice, CarbonInterface $periodStart, CarbonInterface $periodEnd, CarbonInterface $at): array
    {
        $fraction = $this->remainingFraction($periodStart, $periodEnd, $at);
        $difference = $newPrice->minus($currentPrice);
        $amount = $difference->isPositive() ? $difference->times($fraction)->round() : Money::zero($newPrice->currency);

        return [
            'amount' => $amount,
            'fraction' => (string) $fraction,
            'difference' => $difference->amount(),
            'remaining_seconds' => max(0, $periodEnd->getTimestamp() - $at->getTimestamp()),
            'period_seconds' => $periodEnd->getTimestamp() - $periodStart->getTimestamp(),
        ];
    }

    /** Price of a quantity, optionally for part of a period. */
    public function quantity(Money $unitPrice, int $quantity, ?BigDecimal $fraction = null): Money
    {
        if ($quantity < 1) {
            throw new InvalidArgumentException('Quantity must be at least 1.');
        }

        $total = $unitPrice->times($quantity);

        return ($fraction === null ? $total : $total->times($fraction))->round();
    }
}
