<?php

namespace App\Models\Finance;

use App\Enums\Finance\FeeFrequency;
use App\Enums\Finance\FeeStructureStatus;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\SchoolClass;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** What is charged for a fee category in an academic year, to which classes, how often and when it is due. */
class FeeStructure extends Model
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
            'frequency' => FeeFrequency::class,
            'status' => FeeStructureStatus::class,
            'amount' => 'decimal:2',
            'is_mandatory' => 'boolean',
            'applies_to_all_classes' => 'boolean',
            'due_date' => 'date',
            'activated_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FeeCategory::class, 'fee_category_id');
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function term(): BelongsTo
    {
        return $this->belongsTo(AcademicTerm::class, 'academic_term_id');
    }

    public function classLinks(): HasMany
    {
        return $this->hasMany(FeeStructureClass::class);
    }

    public function classes(): BelongsToMany
    {
        return $this->belongsToMany(SchoolClass::class, 'fee_structure_classes')->withTimestamps();
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(StudentFeeAssignment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Invoice lines have been created from it, so its amount, period and classes are fixed. */
    public function hasBeenBilled(): bool
    {
        return FeeInvoiceItem::query()->where('fee_structure_id', $this->getKey())->exists();
    }
}
