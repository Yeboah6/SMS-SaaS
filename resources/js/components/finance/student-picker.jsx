import { X } from 'lucide-react';
import { useEffect, useState } from 'react';

import { Field } from '@/components/forms/fields';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';

/**
 * Finds a student by name or admission number (minimal details only) and shows the one chosen. The server checks
 * again that the student belongs to the school when the form is submitted.
 */
export function StudentPicker({ value, onChange, error, label = 'Student', hint }) {
    const [query, setQuery] = useState('');
    // Results remember the search they answer, so a stale or short query shows nothing without resetting state.
    const [found, setFound] = useState({ term: '', results: [] });
    const term = query.trim();
    const searching = !value && term.length >= 2;
    const results = searching && found.term === term ? found.results : [];
    const loading = searching && found.term !== term;

    useEffect(() => {
        if (!searching) {
            return undefined;
        }

        const timer = setTimeout(() => {
            fetch(`/school/finance/students/lookup?q=${encodeURIComponent(term)}`, { headers: { Accept: 'application/json' } })
                .then((response) => (response.ok ? response.json() : { results: [] }))
                .then((data) => setFound({ term, results: data.results ?? [] }))
                .catch(() => setFound({ term, results: [] }));
        }, 300);

        return () => clearTimeout(timer);
    }, [term, searching]);

    if (value) {
        return (
            <Field id="student" label={label} error={error} hint={hint}>
                <div className="flex items-center justify-between gap-3 rounded-xl border p-3">
                    <div className="min-w-0">
                        <p className="text-sm font-medium">{value.name}</p>
                        <p className="text-xs text-muted-foreground">
                            {value.admissionNumber}
                            {value.class ? ` · ${value.class}` : ''}
                        </p>
                    </div>
                    <Button type="button" variant="ghost" size="sm" aria-label="Choose another student" onClick={() => onChange(null)}>
                        <X className="size-4" />
                    </Button>
                </div>
            </Field>
        );
    }

    return (
        <Field id="student-search" label={label} error={error} hint={hint ?? 'Type at least two letters of the name or admission number.'}>
            <Input
                id="student-search"
                value={query}
                onChange={(event) => setQuery(event.target.value)}
                placeholder="Search students"
                autoComplete="off"
            />
            {searching && (
                <ul className="max-h-56 divide-y overflow-y-auto rounded-xl border">
                    {results.map((student) => (
                        <li key={student.id}>
                            <button
                                type="button"
                                className="w-full px-3 py-2 text-left text-sm hover:bg-accent"
                                onClick={() => {
                                    onChange(student);
                                    setQuery('');
                                }}
                            >
                                {student.name}{' '}
                                <span className="text-xs text-muted-foreground">
                                    {student.admissionNumber}
                                    {student.class ? ` · ${student.class}` : ''}
                                </span>
                            </button>
                        </li>
                    ))}
                    {!loading && results.length === 0 && <li className="px-3 py-2 text-xs text-muted-foreground">No student found.</li>}
                    {loading && <li className="px-3 py-2 text-xs text-muted-foreground">Searching…</li>}
                </ul>
            )}
        </Field>
    );
}
