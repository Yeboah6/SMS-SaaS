export function formatDate(value, withTime = false) {
    if (!value) {
        return '—';
    }

    return new Date(value).toLocaleString(
        'en-GB',
        withTime
            ? { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }
            : { day: 'numeric', month: 'short', year: 'numeric' },
    );
}

export function formatRelative(value) {
    const seconds = Math.round((Date.now() - new Date(value).getTime()) / 1000);

    if (seconds < 60) return 'just now';
    if (seconds < 3600) return `${Math.floor(seconds / 60)}m ago`;
    if (seconds < 86400) return `${Math.floor(seconds / 3600)}h ago`;
    if (seconds < 86400 * 7) return `${Math.floor(seconds / 86400)}d ago`;

    return formatDate(value);
}

export function titleCase(value) {
    return value.replace(/[_-]+/g, ' ').replace(/^\w/, (c) => c.toUpperCase());
}

/** Formats a decimal string amount without converting it to a float, e.g. ("1234.5", "GHS") -> "GHS 1,234.50". */
export function formatMoney(amount, currency = 'GHS') {
    if (amount === null || amount === undefined || amount === '') {
        return '—';
    }

    const negative = amount.startsWith('-');
    const [whole, fraction = ''] = amount.replace('-', '').split('.');
    const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',');

    return `${negative ? '-' : ''}${currency} ${grouped}.${fraction.padEnd(2, '0').slice(0, 2)}`;
}

export function fileSize(bytes) {
    return bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`;
}
