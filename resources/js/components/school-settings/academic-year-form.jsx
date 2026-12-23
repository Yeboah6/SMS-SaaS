import { Link, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';

import { rowErrors, TextField, Toggle } from '@/components/forms/fields';
import { InputError } from '@/components/shared/input-error';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';

const blankTerm = (sequence) => ({ id: null, name: `Term ${sequence}`, code: `T${sequence}`, sequence, start_date: '', end_date: '' });

/**
 * An academic year with any number of terms (the school decides how many). Dates and overlaps are checked on the
 * server; terms keep their order as their sequence number.
 */
export function AcademicYearForm({ year, returnTo, cancelHref }) {
    const form = useForm({
        name: year?.name ?? '',
        code: year?.code ?? '',
        start_date: year?.startDate ?? '',
        end_date: year?.endDate ?? '',
        make_current: false,
        return_to: returnTo ?? '',
        terms: year?.terms.map((t) => ({
            id: t.id,
            name: t.name,
            code: t.code ?? '',
            sequence: t.sequence,
            start_date: t.startDate,
            end_date: t.endDate,
            status: t.status,
        })) ?? [blankTerm(1)],
    });
    const errors = form.errors;

    const setTerm = (index, key, value) =>
        form.setData(
            'terms',
            form.data.terms.map((term, i) => (i === index ? { ...term, [key]: value } : term)),
        );
    const renumber = (terms) => terms.map((term, i) => ({ ...term, sequence: i + 1 }));

    const submit = (event) => {
        event.preventDefault();
        const options = { preserveScroll: true };

        if (year) {
            form.put(`/school/settings/academic-years/${year.id}`, options);
        } else {
            form.post('/school/settings/academic-years', options);
        }
    };

    return (
        <form className="space-y-6" onSubmit={submit}>
            <div className="grid gap-4 md:grid-cols-2">
                <TextField
                    id="name"
                    label="Academic year name"
                    required
                    maxLength={50}
                    placeholder="2026/2027"
                    value={form.data.name}
                    onChange={(v) => form.setData('name', v)}
                    error={errors.name}
                />
                <TextField
                    id="code"
                    label="Code"
                    required
                    maxLength={20}
                    placeholder="AY2026"
                    hint="Short unique code for this school."
                    value={form.data.code}
                    onChange={(v) => form.setData('code', v.toUpperCase())}
                    error={errors.code}
                />
                <TextField
                    id="start_date"
                    label="Start date"
                    required
                    type="date"
                    value={form.data.start_date}
                    onChange={(v) => form.setData('start_date', v)}
                    error={errors.start_date}
                />
                <TextField
                    id="end_date"
                    label="End date"
                    required
                    type="date"
                    value={form.data.end_date}
                    onChange={(v) => form.setData('end_date', v)}
                    error={errors.end_date}
                />
            </div>
            {!year && (
                <Toggle
                    id="make_current"
                    label="Make this the current academic year"
                    description="Leave off for a future year. A school has at most one current year."
                    checked={form.data.make_current}
                    onChange={(v) => form.setData('make_current', v)}
                    error={errors.status}
                />
            )}

            <div className="space-y-3">
                <div className="flex items-center justify-between gap-3">
                    <h3 className="text-sm font-semibold">Terms</h3>
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={form.data.terms.length >= 12}
                        onClick={() => form.setData('terms', [...form.data.terms, blankTerm(form.data.terms.length + 1)])}
                    >
                        <Plus />
                        Add term
                    </Button>
                </div>
                <p className="text-xs text-muted-foreground">
                    Use as many terms (or semesters) as your calendar has. Terms must fall inside the year and must not overlap.
                </p>
                <InputError message={errors.terms} />
                {form.data.terms.map((term, index) => {
                    const termErrors = rowErrors(errors, 'terms', index);
                    const locked = term.status !== undefined && term.status !== 'planned';

                    return (
                        <div key={index} className="rounded-xl border p-4">
                            <div className="mb-3 flex items-center justify-between gap-2">
                                <span className="text-xs font-medium text-muted-foreground">
                                    Sequence {term.sequence} {term.status && <StatusBadge value={term.status} />}
                                </span>
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    aria-label={`Remove ${term.name || 'term'}`}
                                    disabled={form.data.terms.length === 1 || locked}
                                    onClick={() => form.setData('terms', renumber(form.data.terms.filter((_, i) => i !== index)))}
                                >
                                    <Trash2 />
                                </Button>
                            </div>
                            <div className="grid gap-3 md:grid-cols-4">
                                <TextField
                                    id={`term-${index}-name`}
                                    label="Name"
                                    required
                                    maxLength={50}
                                    value={term.name}
                                    onChange={(v) => setTerm(index, 'name', v)}
                                    error={termErrors.name}
                                />
                                <TextField
                                    id={`term-${index}-code`}
                                    label="Code"
                                    required
                                    maxLength={20}
                                    value={term.code}
                                    onChange={(v) => setTerm(index, 'code', v.toUpperCase())}
                                    error={termErrors.code ?? termErrors.sequence}
                                />
                                <TextField
                                    id={`term-${index}-start`}
                                    label="Start date"
                                    required
                                    type="date"
                                    value={term.start_date}
                                    onChange={(v) => setTerm(index, 'start_date', v)}
                                    error={termErrors.start_date}
                                />
                                <TextField
                                    id={`term-${index}-end`}
                                    label="End date"
                                    required
                                    type="date"
                                    value={term.end_date}
                                    onChange={(v) => setTerm(index, 'end_date', v)}
                                    error={termErrors.end_date}
                                />
                            </div>
                        </div>
                    );
                })}
            </div>

            <div className="flex justify-end gap-2">
                {cancelHref && (
                    <Button asChild variant="outline">
                        <Link href={cancelHref}>Cancel</Link>
                    </Button>
                )}
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : year ? 'Save academic year' : 'Create academic year'}
                </Button>
            </div>
        </form>
    );
}
