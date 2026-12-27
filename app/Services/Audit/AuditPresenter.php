<?php

namespace App\Services\Audit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Phase 14. Shows audit entries (school and platform) the same way: a readable label, the target, and the context the
 * entry was written with. On the way out, keys that look like secrets are dropped again (AuditLogger never stores
 * them) and so are keys that could carry message text, so SMS or e-mail content never appears in an audit screen or
 * download. Values are flattened to short strings.
 */
class AuditPresenter
{
    /** Never shown: keys containing any of these (secrets)... */
    private const SECRET_PARTS = ['password', 'token', 'secret', 'hash', 'authorization', 'credential', 'api_key'];

    /** ...and keys that could hold the text of a message or document (administrative notes and reasons stay visible). */
    private const CONTENT_KEYS = ['body', 'content', 'text', 'message_text', 'html'];

    private const MAX_VALUE = 160;

    /** "students.status_changed" → "Students · status changed"; "platform.school.suspended" → "School · suspended". */
    public function label(string $action): string
    {
        $parts = explode('.', Str::after($action, 'platform.'));
        $subject = Str::of(array_shift($parts) ?? $action)->replace('_', ' ')->ucfirst()->toString();
        $what = trim(str_replace('_', ' ', implode(' ', $parts)));

        return $what === '' ? $subject : $subject.' · '.$what;
    }

    public function target(?string $type, mixed $id): ?string
    {
        if ($type === null || $type === '') {
            return null;
        }

        $name = Str::of(class_exists($type) ? class_basename($type) : Str::afterLast($type, '\\'))->snake(' ')->ucfirst()->toString();

        return $id === null ? $name : $name.' #'.$id;
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     * @return array<string, string>
     */
    public function context(?array $metadata): array
    {
        $context = [];

        foreach ($metadata ?? [] as $key => $value) {
            if (is_string($key) && $this->hidden($key)) {
                continue;
            }

            $context[(string) $key] = Str::limit($this->flatten($value), self::MAX_VALUE);
        }

        return $context;
    }

    /** A short, readable client description ("Chrome on Windows"), or the raw value cut short when unrecognised. */
    public function client(?string $agent): ?string
    {
        if ($agent === null || $agent === '') {
            return null;
        }

        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => null,
        };
        $system = match (true) {
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Mac OS') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return $browser !== null ? trim($browser.($system ? ' on '.$system : '')) : Str::limit($agent, 60);
    }

    /**
     * The fields every audit screen and download shows.
     *
     * @return array<string, mixed>
     */
    public function present(Model $log): array
    {
        $actor = $log->relationLoaded('actor') ? $log->getRelation('actor') : null;

        return [
            'id' => $log->getKey(),
            'action' => $log->getAttribute('action'),
            'label' => $this->label((string) $log->getAttribute('action')),
            'actor' => $actor ? ['name' => $actor->name] : null,
            'target' => $this->target($log->getAttribute('auditable_type'), $log->getAttribute('auditable_id')),
            'context' => $this->context($log->getAttribute('metadata')),
            'ip' => $log->getAttribute('ip_address'),
            'client' => $this->client($log->getAttribute('user_agent')),
            'at' => $log->getAttribute('created_at')?->toIso8601String(),
        ];
    }

    private function hidden(string $key): bool
    {
        $key = strtolower($key);

        return in_array($key, self::CONTENT_KEYS, true)
            || collect(self::SECRET_PARTS)->contains(fn (string $part) => str_contains($key, $part));
    }

    private function flatten(mixed $value): string
    {
        if (is_array($value)) {
            $parts = [];

            foreach ($value as $k => $v) {
                if (is_string($k) && $this->hidden($k)) {
                    continue;
                }

                $parts[] = is_string($k) ? $k.'='.$this->flatten($v) : $this->flatten($v);
            }

            return implode(', ', $parts);
        }

        return match (true) {
            is_bool($value) => $value ? 'yes' : 'no',
            $value === null => '',
            default => (string) $value,
        };
    }
}
