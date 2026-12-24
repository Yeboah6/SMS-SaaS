import { usePage } from '@inertiajs/react';
import { AlertCircle } from 'lucide-react';

/**
 * Validation messages returned by an action that has no form field to show them on (publish, open, submit…). Pass
 * `only` to limit it to some keys, or `except` to leave out keys a form on the page shows itself.
 */
export function PageErrors({ only, except = [] }) {
    const { errors = {} } = usePage().props;
    const messages = Object.entries(errors)
        .filter(([key]) =>
            only ? only.some((k) => key === k || key.startsWith(`${k}.`)) : !except.some((k) => key === k || key.startsWith(`${k}.`)),
        )
        .map(([, message]) => message);

    if (messages.length === 0) {
        return null;
    }

    return (
        <div role="alert" className="mb-4 flex gap-3 rounded-xl border border-destructive/30 bg-danger-soft p-4 text-sm text-destructive">
            <AlertCircle className="mt-0.5 size-4 shrink-0" />
            <ul className="space-y-1">
                {[...new Set(messages)].slice(0, 8).map((message) => (
                    <li key={message}>{message}</li>
                ))}
            </ul>
        </div>
    );
}
