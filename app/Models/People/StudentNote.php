<?php

namespace App\Models\People;

use App\Enums\People\NoteCategory;
use App\Enums\People\NoteVisibility;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A note on a student's record. Read access depends on its visibility (see StudentNoteService::visibleTo). */
#[Hidden(['body', 'attachment_path'])]
class StudentNote extends Model
{
    use BelongsToSchool, HasUlids, SoftDeletes;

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
        return ['body' => 'encrypted', 'category' => NoteCategory::class, 'visibility' => NoteVisibility::class, 'follow_up_on' => 'date'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(StudentNoteRevision::class)->latest('created_at');
    }

    /**
     * @param  array<int, NoteVisibility>  $visibilities
     */
    public function scopeVisibleIn(Builder $query, array $visibilities): Builder
    {
        return $query->whereIn('visibility', array_map(fn (NoteVisibility $v): string => $v->value, $visibilities));
    }
}
