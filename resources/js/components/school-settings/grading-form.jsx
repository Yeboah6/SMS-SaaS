import { Link, useForm } from '@inertiajs/react';
import { Plus, Sparkles, Trash2 } from 'lucide-react';

import { rowErrors, TextareaField, TextField, Toggle } from '@/components/forms/fields';
import { InputError } from '@/components/shared/input-error';
import { Button } from '@/components/ui/button';

/**
 * An example scale the school can load and then change. It is never applied automatically: nothing is saved until the
 * school reviews it and presses save.
 */
const EXAMPLE = [
    ['A1', '80', '100', 'Excellent', true],
    ['B2', '70', '79.99', 'Very good', true],
    ['B3', '65', '69.99', 'Good', true],
    ['C4', '60', '64.99', 'Credit', true],
    ['C5', '55', '59.99', 'Credit', true],
    ['C6', '50', '54.99', 'Credit', true],
    ['D7', '45', '49.99', 'Pass', true],
    ['E8', '40', '44.99', 'Pass', true],
    ['F9', '0', '39.99', 'Fail', false],
].map(([code, min, max, remark, pass]) => ({
    code: code,
    description: '',
    min_score: min,
    max_score: max,
    remark: remark,
    grade_point: '',
    is_pass: pass,
}));

const blankBand = () => ({ code: '', description: '', min_score: '', max_score: '', remark: '', grade_point: '', is_pass: true });

/** A grading scale: grades with inclusive percentage ranges that must not overlap. Checked again on the server. */
export function GradingForm({ system, returnTo, cancelHref }) {
    const form = useForm({
        name: system?.name ?? '',
        description: system?.description ?? '',
        is_default: system?.isDefault ?? false,
        return_to: returnTo ?? '',
        bands: system?.bands.map((b) => ({
            code: b.code,
            description: b.description ?? '',
            min_score: b.minScore,
            max_score: b.maxScore,
            remark: b.remark ?? '',
            grade_point: b.gradePoint ?? '',
            is_pass: b.isPass,
        })) ?? [blankBand()],
    });
    const errors = form.errors;

    const setBand = (index, key, value) =>
        form.setData(
            'bands',
            form.data.bands.map((band, i) => (i === index ? { ...band, [key]: value } : band)),
        );

    const submit = (event) => {
        event.preventDefault();

        if (system) {
            form.put(`/school/settings/grading/${system.publicId}`, { preserveScroll: true });
        } else {
            form.post('/school/settings/grading', { preserveScroll: true });
        }
    };

    return (
        <form className="space-y-6" onSubmit={submit}>
            <div className="grid gap-4 md:grid-cols-2">
                <TextField
                    id="name"
                    label="Grading system name"
                    required
                    maxLength={100}
                    placeholder="e.g. Basic school scale"
                    value={form.data.name}
                    onChange={(v) => form.setData('name', v)}
                    error={errors.name}
                />
                <Toggle
                    id="is_default"
                    label="Default grading system"
                    description="Used unless another scale is chosen. The first scale becomes the default."
                    checked={form.data.is_default}
                    onChange={(v) => form.setData('is_default', v)}
                />
                <TextareaField
                    id="description"
                    label="Description"
                    optional
                    maxLength={500}
                    rows={3}
                    value={form.data.description}
                    onChange={(v) => form.setData('description', v)}
                    error={errors.description}
                    className="md:col-span-2"
                />
            </div>

            <div className="space-y-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h3 className="text-sm font-semibold">Grades</h3>
                    <div className="flex gap-2">
                        <Button size="sm" variant="ghost" onClick={() => form.setData('bands', EXAMPLE)}>
                            <Sparkles />
                            Load example (A1–F9)
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={form.data.bands.length >= 20}
                            onClick={() => form.setData('bands', [...form.data.bands, blankBand()])}
                        >
                            <Plus />
                            Add grade
                        </Button>
                    </div>
                </div>
                <p className="text-xs text-muted-foreground">
                    Scores are percentages. Ranges include both ends and must not overlap. Grade points are optional (used for a grade point
                    average on report cards). The example is only a starting point: change it to match your school.
                </p>
                <InputError message={errors.bands} />
                <div className="table-wrap">
                    <table className="data-table">
                        <thead>
                            <tr>
                                <th>Code</th>
                                <th>Min %</th>
                                <th>Max %</th>
                                <th>Remark</th>
                                <th>Description</th>
                                <th>Points</th>
                                <th>Pass</th>
                                <th className="sr-only">Remove</th>
                            </tr>
                        </thead>
                        <tbody>
                            {form.data.bands.map((band, index) => {
                                const e = rowErrors(errors, 'bands', index);

                                return (
                                    <tr key={index} className="align-top">
                                        <td>
                                            <input
                                                aria-label="Grade code"
                                                className="field w-20"
                                                maxLength={10}
                                                value={band.code}
                                                onChange={(event) => setBand(index, 'code', event.target.value.toUpperCase())}
                                            />
                                            <InputError message={e.code} />
                                        </td>
                                        <td>
                                            <input
                                                aria-label="Minimum percentage"
                                                className="field w-24"
                                                inputMode="decimal"
                                                value={band.min_score}
                                                onChange={(event) => setBand(index, 'min_score', event.target.value)}
                                            />
                                            <InputError message={e.min_score} />
                                        </td>
                                        <td>
                                            <input
                                                aria-label="Maximum percentage"
                                                className="field w-24"
                                                inputMode="decimal"
                                                value={band.max_score}
                                                onChange={(event) => setBand(index, 'max_score', event.target.value)}
                                            />
                                            <InputError message={e.max_score} />
                                        </td>
                                        <td>
                                            <input
                                                aria-label="Remark"
                                                className="field min-w-28"
                                                maxLength={100}
                                                value={band.remark}
                                                onChange={(event) => setBand(index, 'remark', event.target.value)}
                                            />
                                        </td>
                                        <td>
                                            <input
                                                aria-label="Description"
                                                className="field min-w-32"
                                                maxLength={100}
                                                value={band.description}
                                                onChange={(event) => setBand(index, 'description', event.target.value)}
                                            />
                                        </td>
                                        <td>
                                            <input
                                                aria-label="Grade point (optional)"
                                                className="field w-20"
                                                inputMode="decimal"
                                                placeholder="—"
                                                value={band.grade_point}
                                                onChange={(event) => setBand(index, 'grade_point', event.target.value)}
                                            />
                                            <InputError message={e.grade_point} />
                                        </td>
                                        <td>
                                            <input
                                                aria-label="Counts as a pass"
                                                type="checkbox"
                                                className="mt-3 size-4 accent-[var(--primary)]"
                                                checked={band.is_pass}
                                                onChange={(event) => setBand(index, 'is_pass', event.target.checked)}
                                            />
                                        </td>
                                        <td>
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                aria-label="Remove grade"
                                                disabled={form.data.bands.length === 1}
                                                onClick={() =>
                                                    form.setData(
                                                        'bands',
                                                        form.data.bands.filter((_, i) => i !== index),
                                                    )
                                                }
                                            >
                                                <Trash2 />
                                            </Button>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            </div>

            <div className="flex justify-end gap-2">
                {cancelHref && (
                    <Button asChild variant="outline">
                        <Link href={cancelHref}>Cancel</Link>
                    </Button>
                )}
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : system ? 'Save grading system' : 'Create grading system'}
                </Button>
            </div>
        </form>
    );
}
