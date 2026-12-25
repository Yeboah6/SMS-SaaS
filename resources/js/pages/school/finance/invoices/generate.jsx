import { Head, router, useForm } from '@inertiajs/react';
import { Eye } from 'lucide-react';

import { CheckboxGroup, Field, TextField } from '@/components/forms/fields';
import { Money, StudentCell } from '@/components/finance/shared';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { Panel } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

/**
 * Bulk billing: one invoice per student with every active fee not yet billed for the term. The preview shows exactly
 * what would be issued; running it twice never bills a fee twice.
 */
export default function GenerateInvoices({ form: initial, preview, options, currency }) {
    const form = useForm(initial);
    const classes = options.classes.map((c) => ({ value: c.value, label: c.label }));
    const streams = options.classes
        .filter((c) => form.data.class_ids.includes(c.value))
        .flatMap((c) => c.streams.map((s) => ({ value: s.value, label: `${c.label} ${s.label}` })));

    const showPreview = (event) => {
        event?.preventDefault();
        router.get('/school/finance/invoices/generate', form.data, { preserveState: true, preserveScroll: true });
    };

    const generate = (_, close) => form.post('/school/finance/invoices/generate', { onSuccess: close });

    return (
        <>
            <Head title="Generate invoices" />
            <PageHeader
                title="Generate invoices"
                description="Bills the active fee structures for a term. Students already billed for a fee are skipped, so this is safe to run again after adding students or fees."
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Invoices', href: '/school/finance/invoices' },
                    { title: 'Generate' },
                ]}
            />
            <form onSubmit={showPreview} className="panel max-w-5xl space-y-5">
                <div className="grid gap-4 md:grid-cols-3">
                    <Field id="term" label="Term" error={form.errors.academic_term_id}>
                        <select
                            id="term"
                            className="field"
                            value={form.data.academic_term_id}
                            onChange={(e) => form.setData('academic_term_id', e.target.value)}
                        >
                            <option value="">Choose a term</option>
                            {options.terms.map((t) => (
                                <option key={t.value} value={t.value}>
                                    {t.label}
                                </option>
                            ))}
                        </select>
                    </Field>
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
                        optional
                        type="date"
                        value={form.data.due_date}
                        onChange={(v) => form.setData('due_date', v)}
                        error={form.errors.due_date}
                        hint="Leave empty to use each fee's own due date."
                    />
                </div>
                <CheckboxGroup
                    id="class_ids"
                    label="Classes (none chosen: every class)"
                    options={classes}
                    value={form.data.class_ids}
                    onChange={(v) =>
                        form.setData((d) => ({
                            ...d,
                            class_ids: v,
                            stream_ids: d.stream_ids.filter((s) => streams.some((o) => o.value === s)),
                        }))
                    }
                    error={form.errors.class_ids}
                />
                {streams.length > 0 && (
                    <CheckboxGroup
                        id="stream_ids"
                        label="Streams (none chosen: every stream)"
                        options={streams}
                        value={form.data.stream_ids}
                        onChange={(v) => form.setData('stream_ids', v)}
                        error={form.errors.stream_ids}
                    />
                )}
                <Button type="submit" variant="outline" disabled={!form.data.academic_term_id}>
                    <Eye className="size-4" /> Preview
                </Button>
            </form>

            {preview && (
                <Panel
                    title={`Preview: ${preview.count} invoice${preview.count === 1 ? '' : 's'}`}
                    actions={
                        preview.count > 0 && (
                            <ConfirmDialog
                                trigger={
                                    <Button>
                                        Issue {preview.count} invoice{preview.count === 1 ? '' : 's'}
                                    </Button>
                                }
                                title={`Issue ${preview.count} invoice${preview.count === 1 ? '' : 's'}?`}
                                description={`Total billed: ${preview.total} ${currency}. Each student gets one invoice; nothing already billed is billed again.`}
                                confirmLabel="Issue invoices"
                                processing={form.processing}
                                error={Object.values(form.errors)[0]}
                                onConfirm={generate}
                            />
                        )
                    }
                >
                    <p className="text-xs text-muted-foreground">
                        Total{' '}
                        <b>
                            <Money value={preview.total} currency={currency} />
                        </b>
                        {preview.skipped > 0 &&
                            ` · ${preview.skipped} student${preview.skipped === 1 ? '' : 's'} already billed for every fee`}
                        {preview.count > preview.bills.length && ` · showing the first ${preview.bills.length}`}
                    </p>
                    {preview.bills.length === 0 ? (
                        <EmptyState
                            title="Nothing to bill"
                            description="No active fee applies to these students for this term, or they have all been billed already."
                        />
                    ) : (
                        <div className="table-wrap mt-3">
                            <table className="data-table">
                                <thead>
                                    <tr>
                                        <th>Student</th>
                                        <th>Fees</th>
                                        <th>Due</th>
                                        <th className="text-right">Reductions</th>
                                        <th className="text-right">Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {preview.bills.map((bill) => (
                                        <tr key={bill.student.id}>
                                            <td>
                                                <StudentCell student={{ ...bill.student, class: bill.class }} link={false} />
                                            </td>
                                            <td className="text-xs">
                                                {bill.lines.map((line) => (
                                                    <div key={line.description}>
                                                        {line.description} · <Money value={line.amount} currency={currency} />
                                                        {line.reductions.map((r) => (
                                                            <div key={r.description} className="pl-3 text-muted-foreground">
                                                                {r.description} −<Money value={r.amount} currency={currency} />
                                                            </div>
                                                        ))}
                                                    </div>
                                                ))}
                                            </td>
                                            <td className="text-xs">{formatDate(bill.dueDate)}</td>
                                            <td className="text-right">
                                                <Money value={bill.reductions} currency={currency} />
                                            </td>
                                            <td className="text-right font-medium">
                                                <Money value={bill.total} currency={currency} />
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </Panel>
            )}
        </>
    );
}
