<?php

namespace App\Services\Subscriptions;

use App\Enums\Permission;
use App\Enums\Subscriptions\SmsTransactionType;
use App\Exceptions\Tenancy\TenantViolationException;
use App\Models\Platform\School;
use App\Models\Subscriptions\SmsWallet;
use App\Models\Subscriptions\SmsWalletTransaction;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The SMS credit ledger (Phase 6; extended in Phase 13). Every change is a ledger entry written in the same transaction
 * as the cached balance, with the wallet row locked, so the balance always equals the sum of the ledger and can never
 * go below zero, however many messages are sent at once.
 *
 * Phase 13 keeps the included termly allowance apart from purchased credits: sms_wallets.included_balance is the
 * included part of the balance, and each entry's included_credits the part of it that moved included credits.
 * Messages use included credits first, then purchased ones. Returned credits go back where they came from.
 * A reference makes an entry happen once (top-ups, message charges, returns, expiries).
 */
class SmsWalletService
{
    public function __construct(private readonly SchoolContext $context) {}

    /**
     * @param  array{academic_term_id?: int|null, subscription_addon_id?: int|null, school_subscription_id?: int|null, reference?: string|null, description?: string|null, expires_at?: mixed}  $attributes
     */
    public function credit(School $school, SmsTransactionType $type, int $credits, array $attributes = [], ?User $actor = null): SmsWalletTransaction
    {
        if ($credits <= 0 || in_array($type, [SmsTransactionType::Consumption, SmsTransactionType::Expiry, SmsTransactionType::Refund], true)) {
            throw new InvalidArgumentException('Credits must be a positive allowance, top-up or adjustment.');
        }

        // The allowance is included credit; top-ups and adjustments are purchased credit unless an adjustment says otherwise.
        $included = $type === SmsTransactionType::Allowance || ($attributes['included'] ?? false) ? $credits : 0;

        return $this->write($school, $type, $credits, $included, $attributes, $actor);
    }

    /**
     * Charges sent messages: included credits first, then purchased. Refuses to go below zero.
     *
     * @param  array{reference?: string|null, description?: string|null}  $attributes
     */
    public function consume(School $school, int $credits, array $attributes = []): SmsWalletTransaction
    {
        if ($credits <= 0) {
            throw new InvalidArgumentException('Consumed credits must be positive.');
        }

        return $this->write($school, SmsTransactionType::Consumption, -$credits, null, $attributes, null);
    }

    /**
     * Phase 13. Returns the credits of a charge (a message the provider refused or could not take) to the buckets they
     * came from. Once per charge: the reference is derived from the charge.
     */
    public function refund(School $school, SmsWalletTransaction $charge, string $description): ?SmsWalletTransaction
    {
        if ($charge->type !== SmsTransactionType::Consumption || $charge->school_id !== $school->getKey()) {
            throw new InvalidArgumentException('Only a message charge of this school can be returned.');
        }

        return $this->write($school, SmsTransactionType::Refund, -$charge->credits, -$charge->included_credits, [
            'reference' => 'refund:'.$charge->reference,
            'description' => $description,
        ], null);
    }

    /**
     * Phase 13. A manual correction by the platform (platform.sms.manage), with a reason. Positive adds credits,
     * negative removes them (never below zero in the chosen bucket). Schools cannot reach this.
     */
    public function adjust(User $actor, School $school, int $credits, bool $included, string $reason, ?string $reference = null): SmsWalletTransaction
    {
        if (! $actor->hasPermissionTo(Permission::PlatformSmsManage->value)) {
            throw new AuthorizationException('Only the platform can adjust SMS credits.');
        }

        if ($credits === 0 || abs($credits) > 1_000_000) {
            throw ValidationException::withMessages(['credits' => 'Enter a number of credits other than zero.']);
        }

        $transaction = $this->write($school, SmsTransactionType::Adjustment, $credits, $included ? $credits : 0, [
            'reference' => $reference,
            'description' => mb_substr($reason, 0, 250),
        ], $actor);

        // A repeated request (same reference) returns the first entry and is not audited again.
        $transaction->wasRecentlyCreated && $this->context->runAsPlatform(fn () => app(AuditLogger::class)->record('platform.sms.wallet_adjusted', $transaction, [
            'credits' => $credits, 'bucket' => $included ? 'included' : 'purchased', 'reason' => mb_substr($reason, 0, 250), 'balance_after' => $transaction->balance_after,
        ], $school, $actor));

        return $transaction;
    }

    /**
     * Phase 13. Removes what is left of one term's allowance (policy "term_end"). Included credits are used oldest
     * allowance first, so what is left of this allowance is worked out from the ledger. Once per allowance.
     */
    public function expireAllowance(School $school, SmsWalletTransaction $allowance): ?SmsWalletTransaction
    {
        if ($allowance->type !== SmsTransactionType::Allowance || $allowance->school_id !== $school->getKey()) {
            throw new InvalidArgumentException('Only an allowance of this school can expire.');
        }

        return $this->context->runAs($school, fn () => DB::transaction(function () use ($school, $allowance) {
            $reference = 'expiry:'.$allowance->getKey();

            $wallet = $this->lockWallet($school);

            // Checked under the wallet lock, so two overlapping runs cannot both expire the same allowance.
            if ($existing = SmsWalletTransaction::query()->forSchool($school)->where('reference', $reference)->first()) {
                return $existing;
            }

            $left = $this->allowanceLeft($school, $allowance, $wallet);

            if ($left <= 0) {
                return null;
            }

            return $this->entry($school, $wallet, SmsTransactionType::Expiry, -$left, -$left, [
                'reference' => $reference,
                'academic_term_id' => null,
                'description' => 'Unused allowance expired'.($allowance->academicTerm ? " ({$allowance->academicTerm->name})" : ''),
            ], null);
        }));
    }

    public function balance(School $school): int
    {
        $this->guard($school);

        return (int) (SmsWallet::query()->forSchool($school)->value('balance') ?? 0);
    }

    /**
     * Totals by kind (included = allowance received, purchased = credits bought) and what is left of each.
     *
     * @return array{included: int, purchased: int, consumed: int, returned: int, other: int, balance: int, ledgerTotal: int, includedRemaining: int, purchasedRemaining: int, expired: int, adjusted: int}
     */
    public function breakdown(School $school): array
    {
        $this->guard($school);
        $sums = SmsWalletTransaction::query()->forSchool($school)->selectRaw('type, sum(credits) as total')->groupBy('type')->pluck('total', 'type');
        $wallet = SmsWallet::query()->forSchool($school)->first(['balance', 'included_balance']);
        $balance = (int) ($wallet?->balance ?? 0);
        $includedRemaining = (int) ($wallet?->included_balance ?? 0);

        return [
            'included' => (int) ($sums[SmsTransactionType::Allowance->value] ?? 0),
            'purchased' => (int) ($sums[SmsTransactionType::TopUp->value] ?? 0),
            'consumed' => (int) -($sums[SmsTransactionType::Consumption->value] ?? 0),
            'returned' => (int) ($sums[SmsTransactionType::Refund->value] ?? 0),
            'other' => (int) (($sums[SmsTransactionType::Adjustment->value] ?? 0) + ($sums[SmsTransactionType::Expiry->value] ?? 0)),
            'expired' => (int) -($sums[SmsTransactionType::Expiry->value] ?? 0),
            'adjusted' => (int) ($sums[SmsTransactionType::Adjustment->value] ?? 0),
            'balance' => $balance,
            'ledgerTotal' => (int) $sums->sum(),
            'includedRemaining' => $includedRemaining,
            'purchasedRemaining' => $balance - $includedRemaining,
        ];
    }

    /**
     * Phase 13. Whether the cached balances still equal the ledger (reconciliation).
     *
     * @return array{balance: int, ledger: int, includedBalance: int, includedLedger: int, consistent: bool}
     */
    public function check(School $school): array
    {
        $this->guard($school);
        $wallet = SmsWallet::query()->forSchool($school)->first(['balance', 'included_balance']);
        $ledger = SmsWalletTransaction::query()->forSchool($school)->selectRaw('COALESCE(SUM(credits), 0) as total, COALESCE(SUM(included_credits), 0) as included')->first();
        $result = [
            'balance' => (int) ($wallet?->balance ?? 0), 'ledger' => (int) $ledger->total,
            'includedBalance' => (int) ($wallet?->included_balance ?? 0), 'includedLedger' => (int) $ledger->included,
        ];

        return $result + ['consistent' => $result['balance'] === $result['ledger'] && $result['includedBalance'] === $result['includedLedger']];
    }

    /**
     * Phase 13, platform only. Every wallet whose cached balances differ from its ledger, in one query (reconciliation).
     *
     * @return array<int, array{school_id: int, balance: int, ledger: int, includedBalance: int, includedLedger: int}>
     */
    public function inconsistent(): array
    {
        if (! $this->context->isPlatform()) {
            throw new TenantViolationException('Only the platform can check every SMS wallet.');
        }

        $ledger = DB::table('sms_wallet_transactions')->selectRaw('school_id, SUM(credits) as total, SUM(included_credits) as included')->groupBy('school_id');

        return DB::table('sms_wallets as w')->leftJoinSub($ledger, 't', 't.school_id', '=', 'w.school_id')
            ->whereRaw('w.balance <> COALESCE(t.total, 0) OR w.included_balance <> COALESCE(t.included, 0)')
            ->get(['w.school_id', 'w.balance', 'w.included_balance', 't.total', 't.included'])
            ->map(fn ($r) => [
                'school_id' => (int) $r->school_id, 'balance' => (int) $r->balance, 'ledger' => (int) ($r->total ?? 0),
                'includedBalance' => (int) $r->included_balance, 'includedLedger' => (int) ($r->included ?? 0),
            ])->all();
    }

    /**
     * @param  int|null  $included  the included part, or null for a charge (split by the wallet: included first)
     */
    private function write(School $school, SmsTransactionType $type, int $credits, ?int $included, array $attributes, ?User $actor): SmsWalletTransaction
    {
        $this->guard($school);

        return $this->context->runAs($school, fn () => DB::transaction(function () use ($school, $type, $credits, $included, $attributes, $actor) {
            $reference = $attributes['reference'] ?? null;

            if ($reference !== null && ($existing = SmsWalletTransaction::query()->forSchool($school)->where('reference', $reference)->first())) {
                return $existing;
            }

            $wallet = $this->lockWallet($school);

            if ($included === null) {
                // A charge: take included credits first.
                $included = -min($wallet->included_balance, -$credits);
            }

            return $this->entry($school, $wallet, $type, $credits, $included, $attributes, $actor);
        }));
    }

    private function entry(School $school, SmsWallet $wallet, SmsTransactionType $type, int $credits, int $included, array $attributes, ?User $actor): SmsWalletTransaction
    {
        $balance = $wallet->balance + $credits;
        $includedBalance = $wallet->included_balance + $included;

        if ($balance < 0 || $includedBalance < 0 || $balance - $includedBalance < 0) {
            throw ValidationException::withMessages(['credits' => 'Not enough SMS credits.']);
        }

        $transaction = (new SmsWalletTransaction)->forceFill([
            'school_id' => $school->getKey(),
            'sms_wallet_id' => $wallet->getKey(),
            'type' => $type,
            'credits' => $credits,
            'included_credits' => $included,
            'balance_after' => $balance,
            'academic_term_id' => $attributes['academic_term_id'] ?? null,
            'subscription_addon_id' => $attributes['subscription_addon_id'] ?? null,
            'school_subscription_id' => $attributes['school_subscription_id'] ?? null,
            'reference' => $attributes['reference'] ?? null,
            'description' => $attributes['description'] ?? null,
            'expires_at' => $attributes['expires_at'] ?? null,
            'created_by' => $actor?->getKey(),
            'created_at' => now(),
        ]);
        $transaction->save();
        $wallet->forceFill(['balance' => $balance, 'included_balance' => $includedBalance])->save();

        return $transaction;
    }

    private function lockWallet(School $school): SmsWallet
    {
        SmsWallet::query()->forSchool($school)->firstOr(fn () => (new SmsWallet)->forceFill(['school_id' => $school->getKey(), 'balance' => 0, 'included_balance' => 0])->save());

        return SmsWallet::query()->forSchool($school)->lockForUpdate()->firstOrFail();
    }

    /** What is left of one allowance when included credits are used oldest allowance first. */
    private function allowanceLeft(School $school, SmsWalletTransaction $allowance, SmsWallet $wallet): int
    {
        $granted = SmsWalletTransaction::query()->forSchool($school)->where('type', SmsTransactionType::Allowance->value)->sum('included_credits');
        $upToThis = SmsWalletTransaction::query()->forSchool($school)->where('type', SmsTransactionType::Allowance->value)->where('id', '<=', $allowance->getKey())->sum('included_credits');
        // Included credits gone so far (used, expired, adjusted away), net of credits returned.
        $gone = (int) $granted - (int) $wallet->included_balance;

        return max(0, min((int) $allowance->included_credits, (int) $upToThis - $gone));
    }

    private function guard(School $school): void
    {
        if ($this->context->hasSchool() && $this->context->id() !== $school->getKey()) {
            throw new TenantViolationException('Cannot use another school\'s SMS wallet.');
        }
    }
}
