<?php

namespace App\Support;

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Readable field names for Laravel's built-in validation messages, so every message names the field that caused it.
 *
 * Names listed in lang/en/validation.php (`attributes`) come first, matched the way Laravel matches them (exact keys and
 * list keys such as `terms.*.name`). Every other rule key gets a name made from the key itself:
 *  - the field is the last part that is not a list position (`marks.*.*.score` -> "score"), and a list of plain values
 *    is named in the singular (`statuses.*` -> "status");
 *  - a part listed in the language file uses that name (`decisions.*.school_class_id` -> "class");
 *  - otherwise `is_` and a trailing `_id` are dropped, `_ids` becomes a plural, underscores become spaces and common
 *    abbreviations are written in capitals (`sms_allowance` -> "SMS allowance").
 * Row numbers are never guessed: lists keyed by a student or staff id would show a misleading number. The language file
 * adds them with `:position` for lists filled in row by row.
 */
final class FieldNames
{
    private const ABBREVIATIONS = ['api' => 'API', 'csv' => 'CSV', 'gb' => 'GB', 'id' => 'ID', 'mb' => 'MB', 'pdf' => 'PDF', 'sku' => 'SKU', 'sms' => 'SMS', 'url' => 'URL'];

    /**
     * Per locale: the language file's names, and each rule key's name (false when the language file names it). Kept
     * for the process: an import validates every row with the same rules.
     *
     * @var array<string, array{named: array<string, string>, keys: array<string, string|false>}>
     */
    private static array $cache = [];

    /**
     * Names for the rule keys the language file does not name itself (Laravel looks those up on its own).
     *
     * @param  array<int|string, mixed>  $keys
     * @return array<string, string>
     */
    public static function for(array $keys, Translator $translator): array
    {
        $cache = &self::$cache[$translator->getLocale()];
        $cache ??= ['named' => self::named($translator), 'keys' => []];
        $names = [];

        foreach ($keys as $key) {
            if (! is_string($key) || $key === '') {
                continue;
            }

            $name = $cache['keys'][$key] ??= self::lookup($key, $cache['named']) === null ? self::guess($key, $cache['named']) : false;

            if ($name !== false) {
                $names[$key] = $name;
            }
        }

        return $names;
    }

    /**
     * @param  array<string, string>  $named  names from the language file, keyed by field
     */
    public static function guess(string $key, array $named = []): string
    {
        $field = null;
        $listOfValues = false;

        // From the end: skip list positions to reach the field. Positions after it mean a list of plain values.
        foreach (array_reverse(explode('.', $key)) as $segment) {
            if ($segment !== '*' && ! ctype_digit($segment)) {
                $field = $segment;

                break;
            }

            $listOfValues = true;
        }

        if ($field === null) {
            return $key;
        }

        $name = self::lookup($field, $named) ?? self::humanise($field);

        return $listOfValues && ! isset($named[$field]) ? Str::singular($name) : $name;
    }

    private static function humanise(string $field): string
    {
        $words = array_values(array_filter(explode('_', Str::snake($field)), fn (string $word) => $word !== ''));

        if (count($words) > 1 && $words[0] === 'is') {
            array_shift($words);
        }

        $last = count($words) - 1;

        if ($last > 0 && $words[$last] === 'ids') {
            array_pop($words);
            $words[$last - 1] = Str::plural($words[$last - 1]);
        } elseif ($last > 0 && $words[$last] === 'id') {
            array_pop($words);
        }

        return implode(' ', array_map(fn (string $word) => self::ABBREVIATIONS[$word] ?? $word, $words));
    }

    /**
     * The same matching as Laravel's own: an exact key, or a key with `*` standing for one list position.
     *
     * @param  array<string, string>  $named
     */
    private static function lookup(string $key, array $named): ?string
    {
        if (isset($named[$key])) {
            return $named[$key];
        }

        foreach ($named as $pattern => $name) {
            if (str_contains($pattern, '*') && preg_match('#^'.str_replace('\*', '([^.]*)', preg_quote($pattern, '#')).'\z#u', $key) === 1) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private static function named(Translator $translator): array
    {
        $lines = $translator->get('validation.attributes');

        return is_array($lines) ? array_filter(Arr::dot($lines), 'is_string') : [];
    }
}
