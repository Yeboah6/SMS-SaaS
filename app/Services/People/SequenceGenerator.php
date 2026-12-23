<?php

namespace App\Services\People;

use App\Models\People\SchoolSequence;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Per-school counters. The counter row is locked until the surrounding transaction commits, so two admissions running
 * at the same time can never take the same number; the unique indexes on the numbered columns are the last guard.
 */
class SequenceGenerator
{
    public function __construct(private readonly SchoolContext $context) {}

    public function next(string $name): int
    {
        $this->context->schoolOrFail();

        return DB::transaction(function () use ($name): int {
            $sequence = SchoolSequence::query()->where('name', $name)->lockForUpdate()->first();

            if ($sequence === null) {
                try {
                    $sequence = (new SchoolSequence)->forceFill(['name' => $name, 'next_value' => 1]);
                    $sequence->save();
                } catch (UniqueConstraintViolationException) {
                    // Created by a concurrent request in the meantime: lock that row instead.
                    $sequence = SchoolSequence::query()->where('name', $name)->lockForUpdate()->firstOrFail();
                }
            }

            $value = (int) $sequence->next_value;
            $sequence->forceFill(['next_value' => $value + 1])->save();

            return $value;
        });
    }
}
