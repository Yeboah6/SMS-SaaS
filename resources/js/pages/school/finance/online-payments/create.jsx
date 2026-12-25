import { Head, Link, router, useForm } from '@inertiajs/react';

import { SelectField, TextField } from '@/components/forms/fields';
import { Money, sumAmounts, toCents } from '@/components/finance/shared';
import { StudentPicker } from '@/components/finance/student-picker';
import { EmptyState } from '@/components/shared/empty-state';
import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatDate } from '@/utils/format';

/**
 * Starts a provider-hosted checkout. The payer enters card or Mobile Money details on the provider's page, never
 * here; the payment is recorded only when the provider confirms it.
 */
export default function NewCheckout({ providers, student, invoices, currency }) {
    const form = useForm({
        student_id: student?.id ?? '',
        provider: providers[0]?.value ?? '',
        email: '',
        allocations: invoices.map((i) => ({ invoice_id: i.id, amount: i.balance })),
    });
    const total = sumAmounts(form.data.allocations.map((a) => a.amount));
    const choose = (s) => router.get('/school/finance/online-payments/create', s ? { student: s.id } : {}, { preserveScroll: true });
    const setAmount = (index, value) =>
        form.setData(
            'allocations',
            form.data.allocations.map((a, i) => (i === index ? { ...a, amount: value } : a)),
        );

    const submit = (event) => {
        event.preventDefault();
        form.transform((data) => ({ ...data, allocations: data.allocations.filter((a) => toCents(a.amount) > 0) }));
        form.post('/school/finance/online-payments');
    };

    return (
        <>
            <Head title="New online checkout" />
            <PageHeader
                title="New online checkout"
                description="Creates a payment page with the provider for the amounts below. Share or open it to pay; the payment is recorded once the provider confirms it."
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Online payments', href: '/school/finance/online-payments' },
                    { title: 'New' },
                ]}
            />
            {providers.length === 0 ? (
                <div className="panel">
                    <EmptyState
                        title="Online payment is not available"
                        description="No payment provider with a school settlement account is set up for this school."
                    />
                </div>
            ) : (
                <div className="grid gap-4 lg:grid-cols-3">
                    <div className="panel">
                        <StudentPicker value={student} onChange={choose} error={form.errors.student_id} />
                    </div>
                    {student && (
                        <form onSubmit={submit} className="panel space-y-5 lg:col-span-2">
                            {invoices.length === 0 ? (
                                <EmptyState title="Nothing owed" description="This student has no unpaid invoices." />
                            ) : (
                                <>
                                    <div className="table-wrap">
                                        <table className="data-table">
                                            <thead>
                                                <tr>
                                                    <th>Invoice</th>
                                                    <th>Due</th>
                                                    <th className="text-right">Balance</th>
                                                    <th className="text-right">Pay</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {invoices.map((invoice, index) => (
                                                    <tr key={invoice.id}>
                                                        <td>
                                                            <span className="font-medium">{invoice.number}</span>
                                                            <p className="text-xs text-muted-foreground">{invoice.kindLabel}</p>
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
                                                                value={form.data.allocations[index]?.amount ?? ''}
                                                                onChange={(e) => setAmount(index, e.target.value)}
                                                            />
                                                            <InputError message={form.errors[`allocations.${index}.amount`]} />
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                    <InputError message={form.errors.allocations} />
                                    <p className="text-sm">
                                        Total to pay: <Money className="font-semibold" value={total} currency={currency} />
                                    </p>
                                    <div className="grid gap-4 md:grid-cols-2">
                                        <SelectField
                                            id="provider"
                                            label="Provider"
                                            options={providers}
                                            value={form.data.provider}
                                            onChange={(v) => form.setData('provider', v)}
                                            error={form.errors.provider}
                                        />
                                        <TextField
                                            id="email"
                                            type="email"
                                            label="Payer's email"
                                            required
                                            maxLength={255}
                                            value={form.data.email}
                                            onChange={(v) => form.setData('email', v)}
                                            error={form.errors.email}
                                            hint="The provider sends its receipt here. It is not stored on the student record."
                                        />
                                    </div>
                                    <div className="flex gap-2">
                                        <Button type="submit" disabled={form.processing || toCents(total) <= 0}>
                                            {form.processing ? 'Creating…' : 'Create checkout'}
                                        </Button>
                                        <Button asChild variant="outline">
                                            <Link href="/school/finance/online-payments">Cancel</Link>
                                        </Button>
                                    </div>
                                </>
                            )}
                        </form>
                    )}
                </div>
            )}
        </>
    );
}
