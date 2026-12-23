<?php

namespace App\Services\Payments;

use App\Models\Payments\Invoice;
use App\Models\Payments\Payment;
use App\Models\Payments\Receipt;
use App\Models\Payments\Refund;
use Illuminate\Support\Str;

/**
 * Unguessable, unique references. Attempt references (sent to the provider) are the payment reference plus the attempt
 * number, so every provider transaction can be traced to one payment obligation.
 */
class PaymentReferenceGenerator
{
    public function payment(): string
    {
        return $this->unique('PAY', fn (string $r) => Payment::query()->withoutGlobalScopes()->where('reference', $r)->exists());
    }

    public function attempt(Payment $payment, int $number): string
    {
        return "{$payment->reference}-{$number}";
    }

    public function invoice(): string
    {
        return $this->unique('INV-'.now()->format('Ym'), fn (string $r) => Invoice::query()->withoutGlobalScopes()->where('number', $r)->exists(), 10);
    }

    public function receipt(): string
    {
        return $this->unique('RCT-'.now()->format('Ym'), fn (string $r) => Receipt::query()->withoutGlobalScopes()->where('number', $r)->exists(), 10);
    }

    public function refund(): string
    {
        return $this->unique('RFD', fn (string $r) => Refund::query()->withoutGlobalScopes()->where('reference', $r)->exists());
    }

    private function unique(string $prefix, callable $exists, int $length = 20): string
    {
        do {
            $reference = $prefix.'-'.Str::upper(Str::random($length));
            $reference = preg_replace('/[^A-Z0-9-]/', 'X', $reference);
        } while ($exists($reference));

        return $reference;
    }
}
