import { Head, Link, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';

import { rowErrors, SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { lineTotal, Money, sumAmounts } from '@/components/finance/shared';
import { StudentPicker } from '@/components/finance/student-picker';
import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';

const emptyLine = { description: '', fee_category_id: '', quantity: '1', unit_amount: '' };

/**
 * An extra charge for one student (a lost book, a trip, a re-sit). It is a separate, authorised invoice and is never
 * mixed up with the fees billed from fee structures. A reason is required.
 */
export default function CreateInvoice({ student: initialStudent, options, defaults, currency }) {
    const [student, setStudent] = useState(initialStudent);
    const form = useForm({
        student_id: initialStudent?.id ?? '',
        academic_term_id: defaults.term,
        issue_date: defaults.issueDate,
        due_date: defaults.issueDate,
        notes: '',
        lines: [{ ...emptyLine }],
    });
    const lines = form.data.lines;
    const setLine = (index, key, value) =>
        form.setData(
            'lines',
            lines.map((l, i) => (i === index ? { ...l, [key]: value } : l)),
        );
    const total = sumAmounts(lines.map((l) => lineTotal(l.quantity, l.unit_amount)));

    const submit = (event) => {
        event.preventDefault();
        form.post('/school/finance/invoices');
    };

    return (
        <>
            <Head title="Extra charge" />
            <PageHeader
                title="Extra charge"
                description="Bill one student for something that is not a regular fee. Regular fees are billed with Generate invoices."
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Invoices', href: '/school/finance/invoices' },
                    { title: 'Extra charge' },
                ]}
            />
            <form onSubmit={submit} className="panel max-w-5xl space-y-6">
                <StudentPicker
                    value={student}
                    onChange={(s) => {
                        setStudent(s);
                        form.setData('student_id', s?.id ?? '');
                    }}
                    error={form.errors.student_id}
                />
                <div className="grid gap-4 md:grid-cols-3">
                    <SelectField
                        id="term"
                        label="Term"
                        optional
                        placeholder="No term"
                        options={options.terms}
                        value={form.data.academic_term_id}
                        onChange={(v) => form.setData('academic_term_id', v)}
                        error={form.errors.academic_term_id}
                    />
                    <TextField
                        id="issue_date"
                        label="Invoice date"
                        type="date"
                        required
                        value={form.data.issue_date}
                        onChange={(v) => form.setData('issue_date', v)}
                        error={form.errors.issue_date}
                    />
                    <TextField
                        id="due_date"
                        label="Due date"
                        type="date"
                        required
                        value={form.data.due_date}
                        onChange={(v) => form.setData('due_date', v)}
                        error={form.errors.due_date}
                    />
                </div>

                <div className="space-y-3">
                    <h2 className="text-sm font-semibold">Charges</h2>
                    {lines.map((line, index) => {
                        const errors = rowErrors(form.errors, 'lines', index);

                        return (
                            <div key={index} className="grid items-end gap-3 rounded-xl border p-3 md:grid-cols-[2fr_1fr_80px_1fr_auto]">
                                <TextField
                                    id={`line-${index}-description`}
                                    label="Description"
                                    required
                                    maxLength={255}
                                    value={line.description}
                                    onChange={(v) => setLine(index, 'description', v)}
                                    error={errors.description}
                                />
                                <SelectField
                                    id={`line-${index}-category`}
                                    label="Category"
                                    optional
                                    placeholder="None"
                                    options={options.categories}
                                    value={line.fee_category_id}
                                    onChange={(v) => setLine(index, 'fee_category_id', v)}
                                    error={errors.fee_category_id}
                                />
                                <TextField
                                    id={`line-${index}-quantity`}
                                    label="Qty"
                                    type="number"
                                    min={1}
                                    value={line.quantity}
                                    onChange={(v) => setLine(index, 'quantity', v)}
                                    error={errors.quantity}
                                />
                                <TextField
                                    id={`line-${index}-amount`}
                                    label={`Unit (${currency})`}
                                    inputMode="decimal"
                                    placeholder="0.00"
                                    value={line.unit_amount}
                                    onChange={(v) => setLine(index, 'unit_amount', v)}
                                    error={errors.unit_amount}
                                />
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    aria-label="Remove line"
                                    disabled={lines.length === 1}
                                    onClick={() =>
                                        form.setData(
                                            'lines',
                                            lines.filter((_, i) => i !== index),
                                        )
                                    }
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            </div>
                        );
                    })}
                    <InputError message={form.errors.lines} />
                    <div className="flex items-center justify-between">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={lines.length >= 20}
                            onClick={() => form.setData('lines', [...lines, { ...emptyLine }])}
                        >
                            <Plus className="size-4" /> Add line
                        </Button>
                        <p className="text-sm">
                            Total{' '}
                            <b>
                                <Money value={total} currency={currency} />
                            </b>
                        </p>
                    </div>
                </div>

                <TextareaField
                    id="notes"
                    label="Reason for this charge"
                    maxLength={500}
                    rows={3}
                    value={form.data.notes}
                    onChange={(v) => form.setData('notes', v)}
                    error={form.errors.notes}
                    hint="Recorded on the invoice and in the audit log."
                />
                <div className="flex gap-2">
                    <Button type="submit" disabled={form.processing || !student}>
                        {form.processing ? 'Issuing…' : 'Issue invoice'}
                    </Button>
                    <Button asChild variant="outline">
                        <Link href="/school/finance/invoices">Cancel</Link>
                    </Button>
                </div>
            </form>
        </>
    );
}
