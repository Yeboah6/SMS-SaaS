import { router } from '@inertiajs/react';
import { useState } from 'react';

/**
 * Posts a confirmation-style action (cancel, suspend, remove…) and keeps the first validation error, whatever field the
 * server reported it against, so it can be shown in the dialog.
 */
export function useAction() {
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState();

    const run = (url, data, close, method = 'post') => {
        router[method](url, data, {
            preserveScroll: true,
            onStart: () => {
                setProcessing(true);
                setError(undefined);
            },
            onSuccess: close,
            onError: (errors) => setError(errors.reason ?? Object.values(errors)[0]),
            onFinish: () => setProcessing(false),
        });
    };

    return { processing, error, run };
}
