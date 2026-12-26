<?php

namespace App\Models\Communication;

use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Phase 12. A class (or one stream of it) an announcement is narrowed to. */
class AnnouncementTarget extends Model
{
    use BelongsToSchool;

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function stream(): BelongsTo
    {
        return $this->belongsTo(ClassStream::class, 'class_stream_id');
    }
}
