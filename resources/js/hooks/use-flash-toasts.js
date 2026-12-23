import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from 'sonner';

/** Turns server flash messages (`->with('success', ...)`) into toast notifications. */
export function useFlashToasts() {
    const { flash } = usePage().props;

    useEffect(() => {
        if (flash.success) toast.success(flash.success, { id: 'flash-success' });
        if (flash.error) toast.error(flash.error, { id: 'flash-error' });
    }, [flash]);
}
