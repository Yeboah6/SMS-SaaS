<?php

namespace App\Models\Communication;

use App\Enums\Communication\TemplateKey;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Phase 12. A school's own wording of one message template. Without a row the built-in wording is used. */
class CommunicationTemplate extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['key' => TemplateKey::class];
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
