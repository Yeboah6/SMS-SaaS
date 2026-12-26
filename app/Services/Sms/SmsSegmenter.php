<?php

namespace App\Services\Sms;

use App\Enums\Sms\SmsEncoding;

/**
 * Phase 13. How many SMS segments a text takes, which decides its cost. A text that fits the GSM-7 alphabet uses
 * 160 characters in one SMS and 153 per part when longer (the rest carries the joining header); characters of the
 * GSM extension table (^ { } [ ] ~ \ | € and form feed) count twice. Any other character switches the whole text to
 * UCS-2: 70 characters, or 67 per part. A provider adapter can give different limits (SmsProvider::segmentLimits).
 */
final class SmsSegmenter
{
    private const GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    private const GSM_EXTENDED = "^{}\\[~]|€\f";

    /**
     * @param  array{gsm7: array{0: int, 1: int}, ucs2: array{0: int, 1: int}}|null  $limits
     * @return array{encoding: SmsEncoding, characters: int, segments: int, perSegment: int}
     */
    public static function analyse(string $text, ?array $limits = null): array
    {
        $limits ??= ['gsm7' => [160, 153], 'ucs2' => [70, 67]];
        $chars = mb_str_split($text);
        $gsmLength = 0;
        $gsm = true;

        foreach ($chars as $char) {
            if (mb_strpos(self::GSM_BASIC, $char) !== false) {
                $gsmLength++;
            } elseif (mb_strpos(self::GSM_EXTENDED, $char) !== false) {
                $gsmLength += 2;
            } else {
                $gsm = false;
                break;
            }
        }

        if ($gsm) {
            [$single, $multi] = $limits['gsm7'];
            $length = $gsmLength;
            $encoding = SmsEncoding::Gsm7;
        } else {
            [$single, $multi] = $limits['ucs2'];
            // UCS-2 counts UTF-16 code units: characters outside the basic plane (most emoji) take two.
            $length = intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')), 2);
            $encoding = SmsEncoding::Ucs2;
        }

        $segments = $length === 0 ? 0 : ($length <= $single ? 1 : (int) ceil($length / $multi));

        return ['encoding' => $encoding, 'characters' => $length, 'segments' => $segments, 'perSegment' => $segments > 1 ? $multi : $single];
    }

    /** Shortens a text so it fits in $maxSegments, ending with an ellipsis when something was cut. */
    public static function fit(string $text, int $maxSegments, ?array $limits = null): string
    {
        if (self::analyse($text, $limits)['segments'] <= $maxSegments) {
            return $text;
        }

        $low = 0;
        $high = mb_strlen($text);

        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            $candidate = rtrim(mb_substr($text, 0, $mid)).'...';

            if (self::analyse($candidate, $limits)['segments'] <= $maxSegments) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        return rtrim(mb_substr($text, 0, $low)).'...';
    }
}
