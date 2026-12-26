import { describe, expect, it } from 'vitest';
import { smsSegments } from '@/utils/sms';

// The live estimate must agree with App\Services\Sms\SmsSegmenter (tests/Feature/Sms/SegmentationTest.php).
describe('SMS segment estimate', () => {
    it('fits 160 GSM characters in one segment and uses 153 per part beyond', () => {
        expect(smsSegments('a'.repeat(160))).toMatchObject({ encoding: 'gsm7', characters: 160, segments: 1 });
        expect(smsSegments('a'.repeat(161))).toMatchObject({ segments: 2, perSegment: 153 });
        expect(smsSegments('a'.repeat(306)).segments).toBe(2);
        expect(smsSegments('a'.repeat(307)).segments).toBe(3);
    });

    it('counts GSM extension characters twice', () => {
        expect(smsSegments('€'.repeat(80))).toMatchObject({ encoding: 'gsm7', characters: 160, segments: 1 });
        expect(smsSegments('€'.repeat(81)).segments).toBe(2);
    });

    it('switches to UCS-2 for other characters, counting UTF-16 units', () => {
        expect(smsSegments('Ɛ'.repeat(70))).toMatchObject({ encoding: 'ucs2', characters: 70, segments: 1 });
        expect(smsSegments('Ɛ'.repeat(71))).toMatchObject({ segments: 2, perSegment: 67 });
        expect(smsSegments('😀').characters).toBe(2);
    });

    it('takes no segment for an empty text', () => {
        expect(smsSegments('').segments).toBe(0);
    });
});
