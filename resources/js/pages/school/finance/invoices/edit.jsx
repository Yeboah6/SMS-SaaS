import { Head, Link, useForm } from '@inertiajs/react';

import { TextareaField, TextField } from '@/components/forms/fields';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';

/** Only the due date and notes of an open invoice can change; amounts never do (cancel and re-issue instead). */
export default function EditInvoice({ invoice }) {
    const form = useForm({ due_date: invoice.dueDate, notes: invoice.notes });

    const submit = (event) => {
        event.preventDefault();
        form.put(`/school/finance/invoices/${invoice.id}`);
    };

    return (
        <>
            <Head title={`Edit ${invoice.number}`} />
            <PageHeader
                title={`Edit invoice ${invoice.number}`}
                description="Amounts cannot be changed. To correct an amount, cancel the invoice (if nothing has been paid) and bill again."
                breadcrumbs={[
                    { title: 'Invoices', href: '/school/finance/invoices' },
                    { title: invoice.number, href: `/school/finance/invoices/${invoice.id}` },
                    { title: 'Edit' },
                ]}
            />
            <form onSubmit={submit} className="panel max-w-xl space-y-4">
                <TextField
                    id="due_date"
                    label="Due date"
                    type="date"
                    required
                    value={form.data.due_date}
                    onChange={(v) => form.setData('due_date', v)}
                    error={form.errors.due_date}
                />
                <TextareaField
                    id="notes"
                    label="Notes"
                    optional={invoice.kind !== 'additional'}
                    maxLength={500}
                    rows={3}
                    value={form.data.notes}
                    onChange={(v) => form.setData('notes', v)}
                    error={form.errors.notes}
                />
                <div className="flex gap-2">
                    <Button type="submit" disabled={form.processing}>
                        Save
                    </Button>
                    <Button asChild variant="outline">
                        <Link href={`/school/finance/invoices/${invoice.id}`}>Cancel</Link>
                    </Button>
                </div>
            </form>
        </>
    );
}
