<?php

use App\Enums\Sms\SmsEncoding;
use App\Services\Sms\PhoneNumber;
use App\Services\Sms\SmsDispatcher;
use App\Services\Sms\SmsSegmenter;

/*
| Phase 13: a text is not always one credit. GSM-7 texts fit 160 characters (153 per part when longer; the extension
| characters count twice); anything else is UCS-2 with 70 (67 per part) UTF-16 units. Credits = segments x the
| platform's credits per segment. The browser estimate (resources/js/utils/sms.js) is tested against the same cases.
*/

it('counts GSM-7 segments with 160 characters in one text and 153 per part', function () {
    expect(SmsSegmenter::analyse(str_repeat('a', 160)))->toMatchArray(['encoding' => SmsEncoding::Gsm7, 'characters' => 160, 'segments' => 1])
        ->and(SmsSegmenter::analyse(str_repeat('a', 161))['segments'])->toBe(2)
        ->and(SmsSegmenter::analyse(str_repeat('a', 306))['segments'])->toBe(2)
        ->and(SmsSegmenter::analyse(str_repeat('a', 307))['segments'])->toBe(3)
        ->and(SmsSegmenter::analyse('')['segments'])->toBe(0);
});

it('counts GSM extension characters twice and switches to UCS-2 for any other character', function () {
    expect(SmsSegmenter::analyse(str_repeat('€', 80)))->toMatchArray(['encoding' => SmsEncoding::Gsm7, 'characters' => 160, 'segments' => 1])
        ->and(SmsSegmenter::analyse(str_repeat('€', 81))['segments'])->toBe(2)
        // One Ghanaian letter (Ɛ) makes the whole text UCS-2.
        ->and(SmsSegmenter::analyse('Akwaaba '.str_repeat('Ɛ', 62)))->toMatchArray(['encoding' => SmsEncoding::Ucs2, 'characters' => 70, 'segments' => 1])
        ->and(SmsSegmenter::analyse(str_repeat('Ɛ', 71)))->toMatchArray(['segments' => 2, 'perSegment' => 67])
        // Emoji take two UTF-16 units.
        ->and(SmsSegmenter::analyse('😀')['characters'])->toBe(2);
});

it('shortens automatic texts to the longest allowed and charges credits per segment from the policy', function () {
    $long = str_repeat('Results are published. ', 40);
    $fitted = SmsSegmenter::fit($long, 2);

    expect(SmsSegmenter::analyse($fitted)['segments'])->toBe(2)->and($fitted)->toEndWith('...')
        ->and(SmsSegmenter::fit('Short text', 1))->toBe('Short text');

    expect(app(SmsDispatcher::class)->measure(str_repeat('a', 200))['credits'])->toBe(2);
    smsPolicy(['credits_per_segment' => 2]);
    expect(app(SmsDispatcher::class)->measure(str_repeat('a', 200))['credits'])->toBe(4);
});

it('accepts only usable mobile numbers, in international form', function () {
    expect(PhoneNumber::normalize('024 100 0001'))->toBe('+233241000001')
        ->and(PhoneNumber::normalize('+233 24 100 0001'))->toBe('+233241000001')
        ->and(PhoneNumber::normalize('00233241000001'))->toBe('+233241000001')
        ->and(PhoneNumber::normalize('12'))->toBeNull()
        ->and(PhoneNumber::normalize('call me'))->toBeNull()
        ->and(PhoneNumber::normalize(null))->toBeNull();
});
