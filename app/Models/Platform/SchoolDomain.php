<?php

namespace App\Models\Platform;

use App\Enums\DomainType;
use App\Enums\DomainVerificationStatus;
use Database\Factories\Platform\SchoolDomainFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['school_id', 'domain', 'type', 'is_primary', 'is_active', 'verification_status', 'verification_token', 'verified_at'])]
class SchoolDomain extends Model
{
    /** @use HasFactory<SchoolDomainFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => DomainType::class,
            'verification_status' => DomainVerificationStatus::class,
            'is_primary' => 'boolean',
            'is_active' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    protected function domain(): Attribute
    {
        return Attribute::make(set: fn (string $value): string => strtolower(trim($value)));
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function scopeVerified(Builder $query): Builder
    {
        return $query->where('verification_status', DomainVerificationStatus::Verified->value);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopePrimary(Builder $query): Builder
    {
        return $query->where('is_primary', true);
    }
}
