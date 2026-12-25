import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';

import { SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { StudentPicker } from '@/components/finance/student-picker';
import { Button } from '@/components/ui/button';

const EMPTY = {
    name: '',
    discount_type: 'percentage',
    value: '',
    target: 'student',
    student_id: '',
    school_class_id: '',
    fee_category_id: '',
    academic_year_id: '',
    academic_term_id: '',
    reason: '',
};

/** Create and edit form for a discount. A discount is for one student or a whole class, for a year or one term. */
export function DiscountForm({ initial, student: initialStudent, options, currency, url, method = 'post', cancelHref, submitLabel }) {
    const form = useForm({ ...EMPTY, academic_year_id: options.years[0]?.value ?? '', ...initial });
    const year = options.years.find((y) => y.value === form.data.academic_year_id);
    const [student, setStudent] = useState(initialStudent ?? null);

    const submit = (event) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            student_id: data.target === 'student' ? data.student_id : '',
            school_class_id: data.target === 'class' ? data.school_class_id : '',
        }));
        form[method](url);
    };

    return (
        <form onSubmit={submit} className="panel max-w-3xl space-y-5">
            <TextField
                id="name"
                label="Name"
                required
                maxLength={150}
                value={form.data.name}
                onChange={(v) => form.setData('name', v)}
                error={form.errors.name}
                hint="For example: Staff child discount, Sibling discount."
            />
            <div className="grid gap-4 md:grid-cols-2">
                <SelectField
                    id="discount_type"
                    label="Type"
                    options={options.types}
                    value={form.data.discount_type}
                    onChange={(v) => form.setData('discount_type', v)}
                    error={form.errors.discount_type}
                />
                <TextField
                    id="value"
                    label={form.data.discount_type === 'percentage' ? 'Percentage' : `Amount (${currency})`}
                    required
                    inputMode="decimal"
                    value={form.data.value}
                    onChange={(v) => form.setData('value', v)}
                    error={form.errors.value}
                    hint={
                        form.data.discount_type === 'percentage'
                            ? 'Of each fee it applies to, up to 100.'
                            : 'Taken off once per invoice, never more than the fees it applies to.'
                    }
                />
            </div>
            <fieldset className="space-y-3">
                <legend className="text-sm font-medium">For</legend>
                <div className="flex gap-4 text-sm">
                    {[
                        ['student', 'One student'],
                        ['class', 'A whole class'],
                    ].map(([value, label]) => (
                        <label key={value} className="inline-flex items-center gap-2">
                            <input
                                type="radio"
                                name="target"
                                className="accent-[var(--primary)]"
                                checked={form.data.target === value}
                                onChange={() => form.setData('target', value)}
                            />
                            {label}
                        </label>
                    ))}
                </div>
                {form.data.target === 'student' ? (
                    <StudentPicker
                        value={student}
                        onChange={(s) => {
                            setStudent(s);
                            form.setData('student_id', s?.id ?? '');
                        }}
                        error={form.errors.student_id}
                    />
                ) : (
                    <SelectField
                        id="school_class_id"
                        label="Class"
                        placeholder="Choose a class"
                        options={options.classes}
                        value={form.data.school_class_id}
                        onChange={(v) => form.setData('school_class_id', v)}
                        error={form.errors.school_class_id}
                    />
                )}
            </fieldset>
            <div className="grid gap-4 md:grid-cols-3">
                <SelectField
                    id="academic_year_id"
                    label="Academic year"
                    options={options.years}
                    value={form.data.academic_year_id}
                    onChange={(v) => form.setData((d) => ({ ...d, academic_year_id: v, academic_term_id: '' }))}
                    error={form.errors.academic_year_id}
                />
                <SelectField
                    id="academic_term_id"
                    label="Term"
                    placeholder="Whole year"
                    options={year?.terms ?? []}
                    value={form.data.academic_term_id}
                    onChange={(v) => form.setData('academic_term_id', v)}
                    error={form.errors.academic_term_id}
                />
                <SelectField
                    id="fee_category_id"
                    label="Fee category"
                    placeholder="All fees"
                    options={options.categories}
                    value={form.data.fee_category_id}
                    onChange={(v) => form.setData('fee_category_id', v)}
                    error={form.errors.fee_category_id}
                />
            </div>
            <TextareaField
                id="reason"
                label="Reason"
                maxLength={500}
                rows={3}
                value={form.data.reason}
                onChange={(v) => form.setData('reason', v)}
                error={form.errors.reason}
                hint="Seen by whoever approves it, and kept in the audit log."
            />
            <div className="flex gap-2">
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : submitLabel}
                </Button>
                <Button asChild variant="outline">
                    <Link href={cancelHref}>Cancel</Link>
                </Button>
            </div>
        </form>
    );
}
