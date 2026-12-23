<?php

namespace App\Services\Subscriptions;

use App\Enums\Subscriptions\SmsTransactionType;
use App\Exceptions\Tenancy\TenantViolationException;
use App\Models\Platform\School;
use App\Models\Subscriptions\SmsWallet;
use App\Models\Subscriptions\SmsWalletTransaction;
use App\Models\User;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The SMS credit ledger. Every change is a ledger entry written in the same transaction as the cached balance, with the
 * wallet row locked, so the balance always equals the sum of the ledger. Phase 13 sends messages and calls consume().
 */
class SmsWalletService
{
    public function __construct(private readonly SchoolContext $context) {}

    /**
     * @param  array{academic_term_id?: int|null, subscription_addon_id?: int|null, school_subscription_id?: int|null, reference?: string|null, description?: string|null, expires_at?: mixed}  $attributes
     */
    public function credit(School $school, SmsTransactionType $type, int $credits, array $attributes = [], ?User $actor = null): SmsWalletTransaction
    {
        if ($credits <= 0 || in_array($type, [SmsTransactionType::Consumption, SmsTransactionType::Expiry], true)) {
            throw new InvalidArgumentException('Credits must be a positive allowance, top-up or adjustment.');
        }

        return $this->write($school, $type, $credits, $attributes, $actor);
    }

    /** Records sent messages (Phase 13). Refuses to go below zero. */
    public function consume(School $school, int $credits, array $attributes = []): SmsWalletTransaction
    {
        if ($credits <= 0) {
            throw new InvalidArgumentException('Consumed credits must be positive.');
        }

        return $this->write($school, SmsTransactionType::Consumption, -$credits, $attributes, null);
    }

    public function balance(School $school): int
    {
        $this->guard($school);

        return (int) (SmsWallet::query()->forSchool($school)->value('balance') ?? 0);
    }

    /**
     * @return array{included: int, purchased: int, consumed: int, other: int, balance: int, ledgerTotal: int}
     */
    public function breakdown(School $school): array
    {
        $this->guard($school);
        $sums = SmsWalletTransaction::query()->forSchool($school)->selectRaw('type, sum(credits) as total')->groupBy('type')->pluck('total', 'type');
        $included = (int) ($sums[SmsTransactionType::Allowance->value] ?? 0);
        $purchased = (int) ($sums[SmsTransactionType::TopUp->value] ?? 0);
        $consumed = (int) -($sums[SmsTransactionType::Consumption->value] ?? 0);
        $other = (int) (($sums[SmsTransactionType::Adjustment->value] ?? 0) + ($sums[SmsTransactionType::Expiry->value] ?? 0));

        return [
            'included' => $included,
            'purchased' => $purchased,
            'consumed' => $consumed,
            'other' => $other,
            'balance' => $this->balance($school),
            'ledgerTotal' => (int) $sums->sum(),
        ];
    }

    private function write(School $school, SmsTransactionType $type, int $credits, array $attributes, ?User $actor): SmsWalletTransaction
    {
        $this->guard($school);

        return $this->context->runAs($school, fn () => DB::transaction(function () use ($school, $type, $credits, $attributes, $actor) {
            $reference = $attributes['reference'] ?? null;

            if ($reference !== null && ($existing = SmsWalletTransaction::query()->forSchool($school)->where('reference', $reference)->first())) {
                return $existing;
            }

            SmsWallet::query()->forSchool($school)->firstOr(fn () => (new SmsWallet)->forceFill(['school_id' => $school->getKey(), 'balance' => 0])->save());
            $wallet = SmsWallet::query()->forSchool($school)->lockForUpdate()->firstOrFail();
            $balance = $wallet->balance + $credits;

            if ($balance < 0) {
                throw ValidationException::withMessages(['credits' => 'Not enough SMS credits.']);
            }

            $transaction = (new SmsWalletTransaction)->forceFill([
                'school_id' => $school->getKey(),
                'sms_wallet_id' => $wallet->getKey(),
                'type' => $type,
                'credits' => $credits,
                'balance_after' => $balance,
                'academic_term_id' => $attributes['academic_term_id'] ?? null,
                'subscription_addon_id' => $attributes['subscription_addon_id'] ?? null,
                'school_subscription_id' => $attributes['school_subscription_id'] ?? null,
                'reference' => $reference,
                'description' => $attributes['description'] ?? null,
                'expires_at' => $attributes['expires_at'] ?? null,
                'created_by' => $actor?->getKey(),
                'created_at' => now(),
            ]);
            $transaction->save();
            $wallet->forceFill(['balance' => $balance])->save();

            return $transaction;
        }));
    }

    private function guard(School $school): void
    {
        if ($this->context->hasSchool() && $this->context->id() !== $school->getKey()) {
            throw new TenantViolationException('Cannot use another school\'s SMS wallet.');
        }
    }
}
