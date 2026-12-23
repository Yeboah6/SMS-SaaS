import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

/**
 * Server-side list filters: keeps the controlled values locally, then issues an Inertia GET so Laravel does the
 * filtering, sorting and pagination. Text search is debounced; selects apply immediately.
 */
export function useFilters(url, initial) {
    const [values, setValues] = useState(initial);
    const latest = useRef(values);
    const timer = useRef(null);

    useEffect(
        () => () => {
            if (timer.current) clearTimeout(timer.current);
        },
        [],
    );

    const visit = (next, delay = 0) => {
        latest.current = next;
        setValues(next);

        if (timer.current) clearTimeout(timer.current);

        const go = () => {
            const params = Object.fromEntries(Object.entries(latest.current).filter(([, value]) => value !== ''));
            router.get(url, params, { preserveState: true, preserveScroll: true, replace: true });
        };

        if (delay) timer.current = setTimeout(go, delay);
        else go();
    };

    const set =
        (key, delay = 0) =>
        (value) =>
            visit({ ...latest.current, [key]: value, page: '' }, delay);
    const setMany = (patch) => visit({ ...latest.current, ...patch, page: '' });
    const goToPage = (page) => visit({ ...latest.current, page: String(page) });
    const reset = () => visit(Object.fromEntries(Object.keys(latest.current).map((key) => [key, ''])));

    return { values, set, setMany, goToPage, reset };
}
