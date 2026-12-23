import { useCallback, useEffect, useState } from 'react';

const STORAGE_KEY = 'sms-theme';

function readAppearance() {
    if (typeof document === 'undefined') {
        return 'light';
    }

    return document.documentElement.classList.contains('dark') ? 'dark' : 'light';
}

export function useAppearance() {
    const [appearance, setAppearanceState] = useState(readAppearance);

    useEffect(() => {
        document.documentElement.classList.toggle('dark', appearance === 'dark');
    }, [appearance]);

    const setAppearance = useCallback((value) => {
        setAppearanceState(value);

        try {
            localStorage.setItem(STORAGE_KEY, value);
        } catch {
            // Storage can be unavailable (private mode); the preference then lasts for the session only.
        }
    }, []);

    const toggle = useCallback(() => setAppearance(appearance === 'dark' ? 'light' : 'dark'), [appearance, setAppearance]);

    return { appearance, setAppearance, toggle };
}
