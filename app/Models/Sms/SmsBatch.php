<?php

namespace App\Models\Sms;

use App\Enums\Communication\MessageCategory;
use App\Enums\Sms\SmsBatchStatus;
use App\Enums\Sms\SmsEncoding;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 13. One bulk SMS send, created when a member confirms the preview. Its recipients are resolved on the server
 * (AudienceResolver::contacts) and become sms_messages rows; the counts here are kept up to date as they go out.
 */
class SmsBatch extends Model
{
    use BelongsToSchool, HasUlids;

    protected $guarded = ['*'];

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
            'category' => MessageCategory::class,
            'status' => SmsBatchStatus::class,
            'encoding' => SmsEncoding::class,
            'audiences' => 'array',
            'targets' => 'array',
            'body' => 'encrypted',
            'segments' => 'integer',
            'recipient_count' => 'integer',
            'estimated_credits' => 'integer',
            'submitted_count' => 'integer',
            'failed_count' => 'integer',
            'skipped_count' => 'integer',
            'confirmed_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SmsMessage::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
