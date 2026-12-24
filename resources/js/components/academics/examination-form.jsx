import { Link, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';

import { TermSelect } from '@/components/academics/term-select';
import { Field, rowErrors, SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { Button } from '@/components/ui/button';

const DEFAULT_COMPONENTS = [
    { name: 'Class work', max_score: '100', weight: '30' },
    { name: 'Examination', max_score: '100', weight: '70' },
];

/**
 * An examination: type, term, grading system, dates and its weighted assessment components (continuous assessment and
 * examination parts). Weights must add up to 100; the server checks this again.
 */
export function ExaminationForm({ examination, types, gradingSystems, years, maxComponents, defaults = {}, locked = false }) {
    const form = useForm(
        examination?.form ?? {
            examination_type_id: types[0]?.value ?? '',
            academic_term_id: defaults.academic_term_id ?? '',
            grading_system_id: defaults.grading_system_id ?? gradingSystems[0]?.value ?? '',
            name: '',
            description: '',
            starts_on: '',
            ends_on: '',
            components: DEFAULT_COMPONENTS,
        },
    );
    const set = (key) => (value) => form.setData(key, value);
    const total = form.data.components.reduce((sum, c) => sum + (Number(c.weight) || 0), 0);
    const setComponent = (i, patch) =>
        form.setData(
            'components',
            form.data.components.map((c, j) => (j === i ? { ...c, ...patch } : c)),
        );

    const submit = (e) => {
        e.preventDefault();

        if (examination) {
            form.put(`/school/examinations/${examination.id}`);
        } else {
            form.post('/school/examinations');
        }
    };

    return (
        <form className="space-y-6" onSubmit={submit}>
            {locked && (
                <p className="rounded-xl border bg-muted p-3 text-xs text-muted-foreground">
                    Marks entry is open, so only the name, description and dates can change. Return the examination to draft to change
                    anything else.
                </p>
            )}
            <div className="grid gap-4 md:grid-cols-2">
                <TextField
                    id="name"
                    label="Name"
                    required
                    maxLength={150}
                    placeholder="End of Term 2 Examination"
                    value={form.data.name}
                    onChange={set('name')}
                    error={form.errors.name}
                />
                <SelectField
                    id="examination_type_id"
                    label="Type"
                    options={types}
                    value={form.data.examination_type_id}
                    onChange={set('examination_type_id')}
                    error={form.errors.examination_type_id}
                    hint={types.length === 0 ? 'Add examination types first.' : undefined}
                />
                <Field id="academic_term_id" label="Term" error={form.errors.academic_term_id}>
                    <TermSelect id="academic_term_id" years={years} value={form.data.academic_term_id} onChange={set('academic_term_id')} />
                </Field>
                <SelectField
                    id="grading_system_id"
                    label="Grading system"
                    options={gradingSystems}
                    value={form.data.grading_system_id}
                    onChange={set('grading_system_id')}
                    error={form.errors.grading_system_id}
                    hint="Grades, descriptions, points and remarks come from this system (Settings → Grading)."
                />
                <TextField
                    id="starts_on"
                    label="Starts on"
                    type="date"
                    required
                    value={form.data.starts_on}
                    onChange={set('starts_on')}
                    error={form.errors.starts_on}
                />
                <TextField
                    id="ends_on"
                    label="Ends on"
                    type="date"
                    required
                    value={form.data.ends_on}
                    onChange={set('ends_on')}
                    error={form.errors.ends_on}
                />
            </div>
            <TextareaField
                id="description"
                label="Description"
                optional
                maxLength={500}
                rows={2}
                value={form.data.description}
                onChange={set('description')}
                error={form.errors.description}
            />

            <fieldset className="space-y-3" disabled={locked}>
                <div className="flex items-center justify-between">
                    <div>
                        <legend className="text-sm font-medium">Assessment components</legend>
                        <p className="text-xs text-muted-foreground">
                            Each subject's final score is the weighted sum of these parts (for example class work 30% and the examination
                            70%).
                        </p>
                    </div>
                    <span className={`text-sm font-semibold ${Math.abs(total - 100) < 0.001 ? 'text-success' : 'text-destructive'}`}>
                        {total}% of 100%
                    </span>
                </div>
                {form.data.components.map((component, i) => {
                    const errors = rowErrors(form.errors, 'components', i);

                    return (
                        <div key={i} className="grid items-start gap-3 rounded-xl border p-3 sm:grid-cols-[1fr_120px_120px_auto]">
                            <TextField
                                id={`component-${i}-name`}
                                label="Name"
                                maxLength={60}
                                value={component.name}
                                onChange={(v) => setComponent(i, { name: v })}
                                error={errors.name}
                            />
                            <TextField
                                id={`component-${i}-max`}
                                label="Out of"
                                type="number"
                                min="0.01"
                                step="0.01"
                                value={component.max_score}
                                onChange={(v) => setComponent(i, { max_score: v })}
                                error={errors.max_score}
                            />
                            <TextField
                                id={`component-${i}-weight`}
                                label="Weight %"
                                type="number"
                                min="0.01"
                                max="100"
                                step="0.01"
                                value={component.weight}
                                onChange={(v) => setComponent(i, { weight: v })}
                                error={errors.weight}
                            />
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                className="mt-7"
                                aria-label={`Remove ${component.name || 'component'}`}
                                disabled={form.data.components.length === 1}
                                onClick={() =>
                                    form.setData(
                                        'components',
                                        form.data.components.filter((_, j) => j !== i),
                                    )
                                }
                            >
                                <Trash2 className="size-4" />
                            </Button>
                        </div>
                    );
                })}
                {form.errors.components && <p className="text-xs text-destructive">{form.errors.components}</p>}
                {form.data.components.length < maxComponents && (
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => form.setData('components', [...form.data.components, { name: '', max_score: '100', weight: '' }])}
                    >
                        <Plus className="size-4" /> Add component
                    </Button>
                )}
            </fieldset>

            <div className="flex justify-end gap-2">
                <Button variant="outline" asChild>
                    <Link href={examination ? `/school/examinations/${examination.id}` : '/school/examinations'}>Cancel</Link>
                </Button>
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : examination ? 'Save examination' : 'Create examination'}
                </Button>
            </div>
        </form>
    );
}
