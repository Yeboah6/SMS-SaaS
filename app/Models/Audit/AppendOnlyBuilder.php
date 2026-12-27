<?php

namespace App\Models\Audit;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Phase 14.1: the query builder of the two audit models (SchoolAuditLog, PlatformAuditLog).
 *
 * Audit entries are append-only. The models' updating and deleting events (Phase 14) stop a single entry from being
 * changed or removed; this builder closes the bulk paths that skip model events. update, upsert, touch, increment,
 * decrement, delete, forceDelete, and the calls passed through to the base query builder that change or remove rows
 * (truncate, updateOrInsert, updateFrom), all throw. Inserting (AuditLogger) and reading are unchanged.
 *
 * Raw DB::table() writes are not models and cannot be stopped here; a regression test makes sure no application code
 * issues one against the audit tables (tests/Feature/Audit/AuditProtectionTest.php).
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends Builder<TModel>
 */
class AppendOnlyBuilder extends Builder
{
    /** Base query builder calls (reached through __call) that would change or remove rows. Lower case. */
    private const BLOCKED_CALLS = ['truncate', 'updateorinsert', 'updatefrom'];

    public function update(array $values)
    {
        $this->refuse('changed');
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        $this->refuse('changed');
    }

    public function touch($column = null)
    {
        $this->refuse('changed');
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        $this->refuse('changed');
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        $this->refuse('changed');
    }

    public function incrementEach(array $columns, array $extra = [])
    {
        $this->refuse('changed');
    }

    public function decrementEach(array $columns, array $extra = [])
    {
        $this->refuse('changed');
    }

    public function delete()
    {
        $this->refuse('deleted');
    }

    public function forceDelete()
    {
        $this->refuse('deleted');
    }

    /**
     * @param  string  $method
     * @param  array<int, mixed>  $parameters
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        if (in_array(strtolower($method), self::BLOCKED_CALLS, true)) {
            $this->refuse(strtolower($method) === 'truncate' ? 'deleted' : 'changed');
        }

        return parent::__call($method, $parameters);
    }

    private function refuse(string $what): never
    {
        throw new LogicException("Audit entries cannot be {$what}.");
    }
}
