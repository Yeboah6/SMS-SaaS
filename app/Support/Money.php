<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\RoundingMode;
use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * An exact amount of money in one currency. Arithmetic uses arbitrary-precision decimals (brick/math); floats are
 * refused. Amounts are stored with two decimal places (the minor unit of GHS and of every currency used so far).
 *
 * Rounding policy: intermediate results keep full precision; a result is rounded once, half-up, to two decimals
 * when it becomes an amount (see round()). See docs/09-saas-subscriptions/07-billing-calculations.md.
 */
final class Money implements JsonSerializable, Stringable
{
    public const SCALE = 2;

    private function __construct(private readonly BigDecimal $amount, public readonly string $currency) {}

    public static function of(BigNumber|string|int $amount, string $currency): self
    {
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException("Invalid currency [{$currency}].");
        }

        if (is_string($amount) && ! preg_match('/^-?\d+(\.\d+)?$/', trim($amount))) {
            throw new InvalidArgumentException("Invalid amount [{$amount}].");
        }

        return new self(BigDecimal::of(is_string($amount) ? trim($amount) : $amount), $currency);
    }

    public static function zero(string $currency): self
    {
        return self::of(0, $currency);
    }

    /** From the currency's smallest unit (pesewas for GHS), as payment providers report amounts. */
    public static function fromMinor(int|string $minor, string $currency): self
    {
        if (! preg_match('/^-?\d+$/', (string) $minor)) {
            throw new InvalidArgumentException("Invalid minor amount [{$minor}].");
        }

        return self::of(BigDecimal::ofUnscaledValue((string) $minor, self::SCALE), $currency);
    }

    /** In the currency's smallest unit, exactly. Refuses amounts with more than two decimals. */
    public function minor(): string
    {
        return (string) $this->amount->toScale(self::SCALE, RoundingMode::Unnecessary)->getUnscaledValue();
    }

    public function isLessThan(self $other): bool
    {
        $this->assertSameCurrency($other);

        return $this->amount->isLessThan($other->amount);
    }

    public function isGreaterThan(self $other): bool
    {
        $this->assertSameCurrency($other);

        return $this->amount->isGreaterThan($other->amount);
    }

    public function decimal(): BigDecimal
    {
        return $this->amount;
    }

    public function plus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->amount->plus($other->amount), $this->currency);
    }

    public function minus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->amount->minus($other->amount), $this->currency);
    }

    /** Exact multiplication (no rounding). */
    public function times(BigNumber|string|int $factor): self
    {
        return new self($this->amount->multipliedBy($factor), $this->currency);
    }

    /** Rounds half-up to two decimal places. The only place rounding happens. */
    public function round(): self
    {
        return new self($this->amount->toScale(self::SCALE, RoundingMode::HalfUp), $this->currency);
    }

    public function isZero(): bool
    {
        return $this->amount->isZero();
    }

    public function isPositive(): bool
    {
        return $this->amount->isPositive();
    }

    public function isNegative(): bool
    {
        return $this->amount->isNegative();
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->amount->isEqualTo($other->amount);
    }

    public function max(self $other): self
    {
        $this->assertSameCurrency($other);

        return $this->amount->isLessThan($other->amount) ? $other : $this;
    }

    /** Two-decimal string, as stored in decimal(12,2) columns. */
    public function amount(): string
    {
        return (string) $this->amount->toScale(self::SCALE, RoundingMode::HalfUp);
    }

    public function __toString(): string
    {
        return $this->currency.' '.$this->amount();
    }

    /**
     * @return array{amount: string, currency: string}
     */
    public function jsonSerialize(): array
    {
        return ['amount' => $this->amount(), 'currency' => $this->currency];
    }

    private function assertSameCurrency(self $other): void
    {
        if ($other->currency !== $this->currency) {
            throw new InvalidArgumentException("Currency mismatch: {$this->currency} and {$other->currency}.");
        }
    }
}
