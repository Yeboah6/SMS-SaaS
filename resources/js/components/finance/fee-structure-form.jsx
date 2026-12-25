import { Link, useForm } from '@inertiajs/react';

import { CheckboxGroup, SelectField, TextareaField, TextField, Toggle } from '@/components/forms/fields';
import { Button } from '@/components/ui/button';

/** Create or edit a fee structure. Once billed, only the name, description and due dates can be changed. */
export function FeeStructureForm({ structure, options, currency }) {
    const locked = structure?.locked ?? false;
    const form = useForm(
        structure?.form ?? {
            fee_category_id: options.categories[0]?.value ?? '',
            academic_year_id: options.years.find((y) => y.status === 'active')?.value ?? options.years[0]?.value ?? '',
            academic_term_id: '',
            name: '',
            description: '',
            amount: '',
            frequency: 'termly',
            is_mandatory: true,
            applies_to_all_classes: true,
            class_ids: [],
            due_date: '',
            due_days: '',
        },
    );
    const set = (key) => (value) => form.setData(key, value);
    const year = options.years.find((y) => y.value === form.data.academic_year_id);
    const terms = year?.terms ?? [];

    const submit = (event) => {
        event.preventDefault();

        if (structure) {
            form.put(`/school/finance/fee-structures/${structure.id}`);
        } else {
            form.post('/school/finance/fee-structures');
        }
    };

    return (
        <form className="space-y-6" onSubmit={submit}>
            {locked && (
                <p className="rounded-xl border border-warning/40 bg-warning-soft p-3 text-xs">
                    This fee has been billed, so its amount, period, frequency and classes are fixed. To charge a different amount,
                    deactivate it and create a new fee structure.
                </p>
            )}
            <div className="grid gap-4 md:grid-cols-2">
                <TextField
                    id="name"
                    label="Name"
                    required
                    maxLength={150}
                    placeholder="JHS 1 tuition, Term 1"
                    value={form.data.name}
                    onChange={set('name')}
                    error={form.errors.name}
                />
                <SelectField
                    id="fee_category_id"
                    label="Fee category"
                    options={options.categories}
                    value={form.data.fee_category_id}
                    onChange={set('fee_category_id')}
                    error={form.errors.fee_category_id}
                    placeholder={options.categories.length ? undefined : 'Add a fee category first'}
                />
                <SelectField
                    id="academic_year_id"
                    label="Academic year"
                    options={options.years.map((y) => ({ value: y.value, label: y.label }))}
                    value={form.data.academic_year_id}
                    onChange={(v) => form.setData((data) => ({ ...data, academic_year_id: v, academic_term_id: '' }))}
                    error={form.errors.academic_year_id}
                />
                <SelectField
                    id="frequency"
                    label="How often"
                    options={options.frequencies}
                    value={form.data.frequency}
                    onChange={set('frequency')}
                    error={form.errors.frequency}
                    hint="Termly fees are billed each term; annual and one-time fees once for the year."
                />
                <SelectField
                    id="academic_term_id"
                    label="Term"
                    optional
                    placeholder={form.data.frequency === 'termly' ? 'Every term of the year' : 'Whichever term it is first billed in'}
                    options={terms}
                    value={form.data.academic_term_id}
                    onChange={set('academic_term_id')}
                    error={form.errors.academic_term_id}
                />
                <TextField
                    id="amount"
                    label={`Amount (${currency})`}
                    required
                    inputMode="decimal"
                    placeholder="0.00"
                    value={form.data.amount}
                    onChange={set('amount')}
                    error={form.errors.amount}
                    disabled={locked}
                />
                <TextField
                    id="due_date"
                    label="Due date"
                    optional
                    type="date"
                    value={form.data.due_date}
                    onChange={set('due_date')}
                    error={form.errors.due_date}
                />
                <TextField
                    id="due_days"
                    label="Or days after the invoice date"
                    optional
                    type="number"
                    min={0}
                    max={365}
                    value={form.data.due_days}
                    onChange={set('due_days')}
                    error={form.errors.due_days}
                    hint="Leave both empty to use the school's default number of days."
                />
            </div>
            <div className="grid gap-3 md:grid-cols-2">
                <Toggle
                    id="is_mandatory"
                    label="Mandatory"
                    description="Mandatory fees are billed to every student of the classes. Optional fees only to students you assign."
                    checked={form.data.is_mandatory}
                    onChange={set('is_mandatory')}
                    error={form.errors.is_mandatory}
                />
                <Toggle
                    id="applies_to_all_classes"
                    label="All classes"
                    description="Turn off to choose the classes this fee applies to."
                    checked={form.data.applies_to_all_classes}
                    onChange={set('applies_to_all_classes')}
                    error={form.errors.applies_to_all_classes}
                />
            </div>
            {!form.data.applies_to_all_classes && (
                <CheckboxGroup
                    id="class_ids"
                    label="Classes"
                    options={options.classes}
                    value={form.data.class_ids}
                    onChange={set('class_ids')}
                    error={form.errors.class_ids}
                />
            )}
            <TextareaField
                id="description"
                label="Description"
                optional
                maxLength={500}
                rows={3}
                value={form.data.description}
                onChange={set('description')}
                error={form.errors.description}
            />
            <div className="flex gap-2">
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : structure ? 'Save changes' : 'Save as draft'}
                </Button>
                <Button asChild variant="outline">
                    <Link href={structure ? `/school/finance/fee-structures/${structure.id}` : '/school/finance/fee-structures'}>
                        Cancel
                    </Link>
                </Button>
            </div>
        </form>
    );
}
