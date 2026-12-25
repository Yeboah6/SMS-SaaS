import { Head, Link, router, useForm } from '@inertiajs/react';

import { rowErrors, SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { Money, sumAmounts, toCents } from '@/components/finance/shared';
import { StudentPicker } from '@/components/finance/student-picker';
import { EmptyState } from '@/components/shared/empty-state';
import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { Panel } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatDate } from '@/utils/format';

/**
 * Records money received at the school. It is applied to the student's unpaid invoices, oldest first or as chosen;
 * it can never be more than what the student owes. The receipt number comes from the school's sequence.
 */
export default function RecordPayment({ student, invoices, methods, preselect, today, currency }) {
    const owed = sumAmounts(invoices.map((i) => i.balance));
    const preselected = invoices.find((i) => i.id === preselect);
    const form = useForm({
        student_id: student?.id ?? '',
        amount: preselected ? preselected.balance : '',
        payment_date: today,
        school_payment_method_id: methods[0]?.value ?? '',
        transaction_reference: '',
        payer_name: '',
        notes: '',
        mode: preselected ? 'choose' : 'oldest',
        allocations: invoices.map((i) => ({ invoice_id: i.id, amount: preselected?.id === i.id ? i.balance : '' })),
    });
    const method = methods.find((m) => m.value === form.data.school_payment_method_id);
    const chosenTotal = sumAmounts(form.data.allocations.map((a) => a.amount));
    const setAllocation = (index, value) => {
        const allocations = form.data.allocations.map((a, i) => (i === index ? { ...a, amount: value } : a));
        form.setData((data) => ({ ...data, allocations, amount: sumAmounts(allocations.map((a) => a.amount)) }));
    };

    const choose = (s) => router.get('/school/finance/payments/create', s ? { student: s.id } : {}, { preserveScroll: true });

    const submit = (event) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            mode: undefined,
            allocations: data.mode === 'choose' ? data.allocations.filter((a) => toCents(a.amount) > 0) : [],
        }));
        form.post('/school/finance/payments');
    };

    return (
        <>
            <Head title="Record payment" />
            <PageHeader
                title="Record payment"
                description="For money received at the school: cash, Mobile Money, bank transfer or cheque. Online payments are recorded automatically once the provider confirms them."
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Payments', href: '/school/finance/payments' },
                    { title: 'Record' },
                ]}
            />
            <div className="grid gap-4 lg:grid-cols-3">
                <div className="space-y-4">
                    <div className="panel">
                        <StudentPicker value={student} onChange={choose} error={form.errors.student_id} />
                    </div>
                    {student && (
                        <Panel title="Owed">
                            <p className="text-2xl font-semibold">
                                <Money value={owed} currency={currency} />
                            </p>
                            <p className="mt-1 text-xs text-muted-foreground">
                                {invoices.length} unpaid invoice{invoices.length === 1 ? '' : 's'} ·{' '}
                                <Link href={`/school/finance/accounts/${student.id}`} className="text-primary hover:underline">
                                    Account
                                </Link>
                            </p>
                        </Panel>
                    )}
                </div>

                {student && (
                    <form onSubmit={submit} className="panel space-y-5 lg:col-span-2">
                        {invoices.length === 0 ? (
                            <EmptyState
                                title="Nothing owed"
                                description="This student has no unpaid invoices, so there is nothing to apply a payment to."
                            />
                        ) : (
                            <>
                                <div className="segment" role="group" aria-label="How to apply the payment">
                                    {[
                                        ['oldest', 'Oldest invoices first'],
                                        ['choose', 'Choose invoices'],
                                    ].map(([mode, label]) => (
                                        <Button
                                            key={mode}
                                            type="button"
                                            variant="ghost"
                                            className={form.data.mode === mode ? 'active' : ''}
                                            aria-pressed={form.data.mode === mode}
                                            onClick={() => form.setData('mode', mode)}
                                        >
                                            {label}
                                        </Button>
                                    ))}
                                </div>
                                {form.data.mode === 'choose' ? (
                                    <div className="table-wrap">
                                        <table className="data-table">
                                            <thead>
                                                <tr>
                                                    <th>Invoice</th>
                                                    <th>Due</th>
                                                    <th className="text-right">Balance</th>
                                                    <th className="text-right">Apply</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {invoices.map((invoice, index) => (
                                                    <tr key={invoice.id}>
                                                        <td>
                                                            <span className="font-medium">{invoice.number}</span>
                                                            <p className="text-xs text-muted-foreground">
                                                                {invoice.kindLabel}
                                                                {invoice.term ? ` · ${invoice.term}` : ''}
                                                            </p>
                                                        </td>
                                                        <td className="text-xs">{formatDate(invoice.dueDate)}</td>
                                                        <td className="text-right">
                                                            <Money value={invoice.balance} currency={currency} />
                                                        </td>
                                                        <td className="text-right">
                                                            <Input
                                                                className="ml-auto !w-28 text-right"
                                                                inputMode="decimal"
                                                                aria-label={`Amount for ${invoice.number}`}
                                                                placeholder="0.00"
                                                                value={form.data.allocations[index]?.amount ?? ''}
                                                                onChange={(e) => setAllocation(index, e.target.value)}
                                                            />
                                                            <InputError message={rowErrors(form.errors, 'allocations', index).amount} />
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                ) : (
                                    <p className="text-xs text-muted-foreground">
                                        The payment pays the invoice due first, then the next one, until it is used up.
                                    </p>
                                )}
                                <InputError message={form.errors.allocations} />

                                <div className="grid gap-4 md:grid-cols-2">
                                    <TextField
                                        id="amount"
                                        label={`Amount received (${currency})`}
                                        required
                                        inputMode="decimal"
                                        placeholder="0.00"
                                        value={form.data.amount}
                                        onChange={(v) => form.setData('amount', v)}
                                        error={form.errors.amount}
                                        disabled={form.data.mode === 'choose'}
                                        hint={form.data.mode === 'choose' ? `Sum of the amounts applied: ${chosenTotal}` : `Up to ${owed}`}
                                    />
                                    <TextField
                                        id="payment_date"
                                        label="Date received"
                                        type="date"
                                        required
                                        max={today}
                                        value={form.data.payment_date}
                                        onChange={(v) => form.setData('payment_date', v)}
                                        error={form.errors.payment_date}
                                    />
                                    <SelectField
                                        id="method"
                                        label="Method"
                                        options={methods}
                                        value={form.data.school_payment_method_id}
                                        onChange={(v) => form.setData('school_payment_method_id', v)}
                                        error={form.errors.school_payment_method_id}
                                    />
                                    <TextField
                                        id="reference"
                                        label="Transaction reference"
                                        optional={!method?.requiresReference}
                                        maxLength={100}
                                        value={form.data.transaction_reference}
                                        onChange={(v) => form.setData('transaction_reference', v)}
                                        error={form.errors.transaction_reference}
                                        hint="Mobile Money transaction ID, bank reference or cheque number. The same reference cannot be recorded twice."
                                    />
                                    <TextField
                                        id="payer"
                                        label="Paid by"
                                        optional
                                        maxLength={150}
                                        value={form.data.payer_name}
                                        onChange={(v) => form.setData('payer_name', v)}
                                        error={form.errors.payer_name}
                                    />
                                </div>
                                <TextareaField
                                    id="notes"
                                    label="Notes"
                                    optional
                                    maxLength={500}
                                    rows={2}
                                    value={form.data.notes}
                                    onChange={(v) => form.setData('notes', v)}
                                    error={form.errors.notes}
                                />
                                <div className="flex gap-2">
                                    <Button type="submit" disabled={form.processing}>
                                        {form.processing ? 'Recording…' : 'Record payment'}
                                    </Button>
                                    <Button asChild variant="outline">
                                        <Link href="/school/finance/payments">Cancel</Link>
                                    </Button>
                                </div>
                            </>
                        )}
                    </form>
                )}
            </div>
        </>
    );
}
