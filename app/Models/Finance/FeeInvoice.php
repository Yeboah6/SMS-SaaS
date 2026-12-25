<?php

namespace App\Models\Finance;

use App\Enums\Finance\FeeInvoiceKind;
use App\Enums\Finance\FeeInvoiceStatus;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Concerns\BelongsToSchool;
use App\Models\People\Student;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An invoice the school issues to a student. Balance = total − amount paid; amount paid moves only through payment
 * allocations (and their refunds and reversals), inside a transaction with this row locked.
 */
class FeeInvoice extends Model
{
    use BelongsToSchool, HasUlids;

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => FeeInvoiceKind::class,
            'status' => FeeInvoiceStatus::class,
            'subtotal' => 'decimal:2',
            'reductions_total' => 'decimal:2',
            'total' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'issue_date' => 'date',
            'due_date' => 'date',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class)->withTrashed();
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function term(): BelongsTo
    {
        return $this->belongsTo(AcademicTerm::class, 'academic_term_id');
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function stream(): BelongsTo
    {
        return $this->belongsTo(ClassStream::class, 'class_stream_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(FeeInvoiceItem::class)->orderBy('id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(FeePaymentAllocation::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function balance(): Money
    {
        return Money::of($this->total, $this->currency)->minus(Money::of($this->amount_paid, $this->currency));
    }

    public function isOverdue(?CarbonImmutable $today = null): bool
    {
        $today ??= CarbonImmutable::today();

        return $this->status->isOpen() && $this->due_date->lt($today) && $this->balance()->isPositive();
    }

    /** Status shown to people: overdue is derived, not stored. */
    public function displayStatus(): string
    {
        return $this->isOverdue() ? 'overdue' : $this->status->value;
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', FeeInvoiceStatus::openValues());
    }

    public function scopeNotCancelled(Builder $query): Builder
    {
        return $query->where('status', '!=', FeeInvoiceStatus::Cancelled->value);
    }

    public function scopeOverdue(Builder $query, ?CarbonImmutable $today = null): Builder
    {
        return $query->open()->where('due_date', '<', ($today ?? CarbonImmutable::today())->toDateString())->whereColumn('amount_paid', '<', 'total');
    }
}
