import { Head, Link, useForm } from '@inertiajs/react';

import { AttemptsTable, methodLabel } from '@/components/billing/tables';

import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { formatDate, formatMoney } from '@/utils/format';

/**
 * One invoice and how to pay it. The school picks a provider and a method; the amount is the invoice's and is never
 * sent from here. Payment happens on the provider's own checkout page.
 */
export default function SchoolInvoice({ invoice, payment, attempts, providers, can }) {
    const pending = attempts.find((attempt) => attempt.status === 'pending');
    const form = useForm({
        provider: pending?.provider ?? providers.find((p) => p.isDefault)?.name ?? providers[0]?.name ?? '',
        method: '',
    });
    const provider = providers.find((p) => p.name === form.data.provider);
    const errors = form.errors;

    const submit = (event) => {
        event.preventDefault();
        form.transform((data) => (data.method ? data : { provider: data.provider }));
        form.post(`/school/billing/invoices/${invoice.id}/pay`, { preserveScroll: true });
    };

    return (
        <>
            <Head title={`Invoice ${invoice.number}`} />
            <PageHeader
                title={`Invoice ${invoice.number}`}
                description={invoice.description}
                breadcrumbs={[{ title: 'School' }, { title: 'Billing', href: '/school/billing' }, { title: invoice.number }]}
                actions={
                    <Button asChild variant="outline">
                        <a href={`/school/billing/invoices/${invoice.id}/pdf`}>Download PDF</a>
                    </Button>
                }
            />

            <div className="grid gap-4 md:grid-cols-2">
                <Panel title="Invoice">
                    <Row label="Amount">{formatMoney(invoice.amount.amount, invoice.amount.currency)}</Row>
                    <Row label="For">{invoice.purposeLabel}</Row>
                    <Row label="Issued">{formatDate(invoice.issuedAt)}</Row>
                    <Row label="Due">{formatDate(invoice.dueAt)}</Row>
                    <Row label="Status">
                        <StatusBadge value={invoice.status} />
                    </Row>
                    {invoice.paidAt && <Row label="Paid">{formatDate(invoice.paidAt)}</Row>}
                    {invoice.receiptId && (
                        <Row label="Receipt">
                            <a href={`/school/billing/receipts/${invoice.receiptId}/pdf`} className="text-primary hover:underline">
                                Download receipt
                            </a>
                        </Row>
                    )}
                </Panel>

                <Panel title="Pay online">
                    {!invoice.payable ? (
                        <p className="text-xs text-muted-foreground">
                            {invoice.status === 'paid' ? 'This invoice has been paid. Thank you.' : 'This invoice can no longer be paid.'}
                        </p>
                    ) : providers.length === 0 ? (
                        <p className="text-xs text-muted-foreground">
                            Online payment is not available at the moment. The platform team will contact you about this invoice.
                        </p>
                    ) : !can.pay ? (
                        <p className="text-xs text-muted-foreground">
                            Ask your school's accountant, bursar or proprietor to pay this invoice.
                        </p>
                    ) : (
                        <form onSubmit={submit} className="space-y-4">
                            {pending && (
                                <p className="rounded-xl border border-dashed p-3 text-xs text-muted-foreground">
                                    A payment with {pending.providerLabel} was started on {formatDate(pending.startedAt, true)} and is not
                                    finished yet. Continue it with the same provider, or wait until it expires before choosing another one.
                                </p>
                            )}
                            <div className="space-y-2">
                                <Label htmlFor="provider">Payment provider</Label>
                                <select
                                    id="provider"
                                    className="field"
                                    value={form.data.provider}
                                    onChange={(e) => form.setData({ provider: e.target.value, method: '' })}
                                >
                                    {providers.map((p) => (
                                        <option key={p.name} value={p.name}>
                                            {p.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.provider} />
                            </div>
                            {provider && provider.methods.length > 1 && (
                                <div className="space-y-2">
                                    <Label htmlFor="method">Pay with</Label>
                                    <select
                                        id="method"
                                        className="field"
                                        value={form.data.method}
                                        onChange={(e) => form.setData('method', e.target.value)}
                                    >
                                        <option value="">Any available method</option>
                                        {provider.methods.map((m) => (
                                            <option key={m} value={m}>
                                                {methodLabel(m)}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError message={errors.method} />
                                </div>
                            )}
                            <InputError message={errors.payment} />
                            <Button type="submit" disabled={form.processing || !form.data.provider}>
                                {form.processing
                                    ? 'Opening checkout…'
                                    : pending && pending.provider === form.data.provider
                                      ? 'Continue payment'
                                      : `Pay ${formatMoney(invoice.amount.amount, invoice.amount.currency)}`}
                            </Button>
                            <p className="text-[11px] text-muted-foreground">
                                You will be taken to {provider?.label ?? 'the provider'}'s secure checkout. Card and Mobile Money details
                                are entered there, never on this site.
                            </p>
                        </form>
                    )}
                </Panel>
            </div>

            {payment && (
                <div className="section-gap grid gap-4">
                    <Panel
                        title="Payment attempts"
                        actions={
                            <Button asChild variant="ghost" size="sm">
                                <Link href={`/school/billing/payments/${payment.id}`}>Payment status</Link>
                            </Button>
                        }
                    >
                        <AttemptsTable attempts={attempts} />
                    </Panel>
                </div>
            )}
        </>
    );
}
