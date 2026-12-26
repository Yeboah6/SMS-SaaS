<?php

namespace App\Models\Access;

use App\Enums\InvitationPurpose;
use App\Enums\InvitationStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Platform\School;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Permission\Models\Role;

/** Only the SHA-256 hash of the token is stored; the raw token exists only in the invitation link. */
class SchoolInvitation extends Model
{
    use BelongsToSchool, HasFactory, HasUlids;

    protected $guarded = ['*'];

    protected $hidden = ['token_hash'];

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
            'status' => InvitationStatus::class,
            'purpose' => InvitationPurpose::class,
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function intendedRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'intended_role_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isUsable(): bool
    {
        return $this->status === InvitationStatus::Pending && ! $this->isExpired();
    }
}
