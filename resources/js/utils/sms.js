/**
 * A live estimate of SMS segments while typing. It mirrors App\Services\Sms\SmsSegmenter on the server, which stays the
 * only figure used for charging: the preview and the confirmation are always worked out again there.
 */
const GSM_BASIC =
    '@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';
const GSM_EXTENDED = '^{}\\[~]|€\f';

export function smsSegments(text, limits = { gsm7: [160, 153], ucs2: [70, 67] }) {
    let length = 0;
    let gsm = true;

    for (const char of text) {
        if (GSM_BASIC.includes(char)) {
            length += 1;
        } else if (GSM_EXTENDED.includes(char)) {
            length += 2;
        } else {
            gsm = false;
            break;
        }
    }

    // UCS-2 counts UTF-16 code units, which is what String.length measures (most emoji take two).
    const [single, multi] = gsm ? limits.gsm7 : limits.ucs2;
    const characters = gsm ? length : text.length;
    const segments = characters === 0 ? 0 : characters <= single ? 1 : Math.ceil(characters / multi);

    return { encoding: gsm ? 'gsm7' : 'ucs2', characters, segments, perSegment: segments > 1 ? multi : single };
}
