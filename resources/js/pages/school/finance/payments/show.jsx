import { Head, Link, useForm } from '@inertiajs/react';
import { Download } from 'lucide-react';

import { SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { ActionButton, Money, SimpleTable, StudentCell } from '@/components/finance/shared';
import { FormDialog } from '@/components/people/form-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

function RefundDialog({ payment, methods, today, throughProvider }) {
    const providerName = payment.checkout?.providerName ?? 'the payment provider';
    const form = useForm({
        amount: payment.refundable,
        channel: 'school',
        school_payment_method_id: methods[0]?.value ?? '',
        transaction_reference: '',
        refunded_on: today,
        reason: '',
    });
    const viaProvider = form.data.channel === 'provider';

    return (
        <FormDialog
            trigger={<Button variant="outline">Refund</Button>}
            title={`Refund from ${payment.receipt}`}
            description={
                viaProvider
                    ? `Records the refund as awaiting ${providerName}. Nothing changes on the account until you make the refund in the ${providerName} dashboard and confirm it here with its reference.`
                    : 'Record money the school has given back to the payer. The invoices it paid become due again by that amount.'
            }
            submitLabel={viaProvider ? 'Record refund request' : 'Record refund'}
            destructive
            processing={form.processing}
            onSubmit={(close) => {
                form.transform((data) =>
                    data.channel === 'provider' ? { amount: data.amount, channel: data.channel, reason: data.reason } : data,
                );
                form.post(`/school/finance/payments/${payment.id}/refunds`, { preserveScroll: true, onSuccess: close });
            }}
        >
            {throughProvider && (
                <SelectField
                    id="refund-channel"
                    label="How is the money returned?"
                    options={[
                        { value: 'school', label: 'Paid back by the school (cash, Mobile Money, transfer…)' },
                        { value: 'provider', label: `Through ${providerName} (refund in its dashboard)` },
                    ]}
                    value={form.data.channel}
                    onChange={(v) => form.setData('channel', v)}
                    error={form.errors.channel}
                />
            )}
            <TextField
                id="refund-amount"
                label={`Amount (up to ${payment.refundable})`}
                inputMode="decimal"
                required
                value={form.data.amount}
                onChange={(v) => form.setData('amount', v)}
                error={form.errors.amount}
            />
            {!viaProvider && (
                <>
                    <SelectField
                        id="refund-method"
                        label="Paid back by"
                        options={methods}
                        value={form.data.school_payment_method_id}
                        onChange={(v) => form.setData('school_payment_method_id', v)}
                        error={form.errors.school_payment_method_id}
                    />
                    <TextField
                        id="refund-reference"
                        label="Reference"
                        optional
                        maxLength={100}
                        value={form.data.transaction_reference}
                        onChange={(v) => form.setData('transaction_reference', v)}
                        error={form.errors.transaction_reference}
                    />
                    <TextField
                        id="refund-date"
                        label="Date"
                        type="date"
                        max={today}
                        required
                        value={form.data.refunded_on}
                        onChange={(v) => form.setData('refunded_on', v)}
                        error={form.errors.refunded_on}
                    />
                </>
            )}
            <TextareaField
                id="refund-reason"
                label="Reason"
                maxLength={500}
                rows={3}
                value={form.data.reason}
                onChange={(v) => form.setData('reason', v)}
                error={form.errors.reason}
            />
        </FormDialog>
    );
}

/** Phase 11.1: confirms that the provider has actually returned the money, with its own reference for the refund. */
function ConfirmRefundDialog({ payment, refund, today }) {
    const providerName = payment.checkout?.providerName ?? 'the payment provider';
    const form = useForm({ external_reference: '', completed_on: today, note: '' });

    return (
        <FormDialog
            trigger={<Button size="sm">Confirm</Button>}
            title={`Confirm refund ${refund.reference}`}
            description={`Only confirm once ${providerName} shows the refund as completed. The refund is then taken off the payment and the invoices it paid become due again by that amount.`}
            submitLabel="Confirm refund"
            processing={form.processing}
            onSubmit={(close) =>
                form.post(`/school/finance/payments/${payment.id}/refunds/${refund.id}/confirm`, { preserveScroll: true, onSuccess: close })
            }
        >
            <TextField
                id={`confirm-reference-${refund.id}`}
                label={`${providerName} refund reference`}
                required
                maxLength={100}
                value={form.data.external_reference}
                onChange={(v) => form.setData('external_reference', v)}
                error={form.errors.external_reference}
                hint="The refund's own ID or reference from the provider's dashboard, not the original payment reference."
            />
            <TextField
                id={`confirm-date-${refund.id}`}
                label="Completed on"
                type="date"
                max={today}
                required
                value={form.data.completed_on}
                onChange={(v) => form.setData('completed_on', v)}
                error={form.errors.completed_on}
            />
            <TextareaField
                id={`confirm-note-${refund.id}`}
                label="Note"
                maxLength={500}
                rows={2}
                value={form.data.note}
                onChange={(v) => form.setData('note', v)}
                error={form.errors.note}
            />
        </FormDialog>
    );
}

export default function Payment({ payment, can, methods, today }) {
    const currency = payment.currency;

    return (
        <>
            <Head title={`Receipt ${payment.receipt}`} />
            <PageHeader
                title={`Payment ${payment.receipt}`}
                description={`${payment.sourceLabel} · ${payment.method}`}
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Payments', href: '/school/finance/payments' },
                    { title: payment.receipt },
                ]}
                actions={
                    <>
                        <Button asChild variant="outline">
                            <a href={`/school/finance/payments/${payment.id}/receipt`} target="_blank" rel="noreferrer">
                                <Download className="size-4" /> Receipt
                            </a>
                        </Button>
                        {can.refund && (
                            <RefundDialog payment={payment} methods={methods} today={today} throughProvider={can.refundThroughProvider} />
                        )}
                        {can.reverse && (
                            <ActionButton
                                url={`/school/finance/payments/${payment.id}/reverse`}
                                label="Reverse"
                                size="default"
                                destructive
                                title={`Reverse payment ${payment.receipt}?`}
                                description="Use this for a payment recorded by mistake. It stays on record as reversed and the invoices it paid become due again."
                            />
                        )}
                    </>
                }
            />
            <div className="grid gap-4 lg:grid-cols-3">
                <div className="space-y-4">
                    <Panel title="Payment" actions={<StatusBadge value={payment.status} />}>
                        <div className="mb-3">
                            <StudentCell student={payment.student} />
                        </div>
                        <Row label="Amount">
                            <Money value={payment.amount} currency={currency} />
                        </Row>
                        {payment.refunded !== '0.00' && (
                            <Row label="Refunded">
                                <Money value={payment.refunded} currency={currency} />
                            </Row>
                        )}
                        {payment.awaitingProvider !== '0.00' && (
                            <Row label="Refund awaiting the provider">
                                <Money value={payment.awaitingProvider} currency={currency} />
                            </Row>
                        )}
                        <Row label="Date">{formatDate(payment.date)}</Row>
                        <Row label="Method">{payment.method}</Row>
                        <Row label="Reference">{payment.reference ?? '—'}</Row>
                        <Row label="Paid by">{payment.payer ?? '—'}</Row>
                        <Row label="Received by">
                            {payment.receivedBy ?? (payment.source === 'online' ? 'Online, verified with the provider' : '—')}
                        </Row>
                        <Row label="Recorded">{formatDate(payment.recordedAt, true)}</Row>
                        {payment.checkout && (
                            <Row label="Online checkout">
                                <Link
                                    href={`/school/finance/online-payments/${payment.checkout.id}`}
                                    className="text-primary hover:underline"
                                >
                                    {payment.checkout.reference}
                                </Link>
                            </Row>
                        )}
                        {payment.sale && (
                            <Row label="Sale">
                                <Link href={`/school/inventory/sales/${payment.sale.id}`} className="text-primary hover:underline">
                                    {payment.sale.reference}
                                </Link>
                            </Row>
                        )}
                        {payment.notes && <p className="mt-3 text-xs text-muted-foreground">{payment.notes}</p>}
                    </Panel>
                    {payment.reversedAt && (
                        <Panel title="Reversed">
                            <Row label="When">{formatDate(payment.reversedAt, true)}</Row>
                            <Row label="By">{payment.reversedBy ?? '—'}</Row>
                            <p className="mt-3 text-xs">{payment.reversalReason}</p>
                        </Panel>
                    )}
                </div>
                <div className="space-y-4 lg:col-span-2">
                    <Panel title="Applied to">
                        <SimpleTable
                            rows={payment.allocations}
                            rowKey="invoice"
                            columns={[
                                {
                                    key: 'invoice',
                                    label: 'Invoice',
                                    render: (a) =>
                                        a.invoice ? (
                                            <Link
                                                href={`/school/finance/invoices/${a.invoice.id}`}
                                                className="font-medium hover:text-primary"
                                            >
                                                {a.invoice.number}
                                            </Link>
                                        ) : (
                                            '—'
                                        ),
                                },
                                { key: 'kind', label: 'Kind', render: (a) => a.invoice?.kind ?? '—' },
                                {
                                    key: 'amount',
                                    label: 'Amount',
                                    align: 'right',
                                    render: (a) => <Money value={a.amount} currency={currency} />,
                                },
                                {
                                    key: 'refunded',
                                    label: 'Refunded',
                                    align: 'right',
                                    render: (a) => <Money value={a.refunded} currency={currency} />,
                                },
                                { key: 'reversed', label: '', render: (a) => (a.reversed ? <StatusBadge value="reversed" /> : null) },
                            ]}
                        />
                    </Panel>
                    <Panel title="Refunds">
                        <SimpleTable
                            rows={payment.refunds}
                            rowKey="reference"
                            empty={{ title: 'No refunds' }}
                            columns={[
                                { key: 'reference', label: 'Reference' },
                                {
                                    key: 'date',
                                    label: 'Date',
                                    render: (r) => (r.date ? formatDate(r.date) : <span className="text-muted-foreground">Not yet</span>),
                                },
                                {
                                    key: 'method',
                                    label: 'How',
                                    render: (r) =>
                                        r.channel === 'provider' ? (
                                            <div className="text-xs">
                                                <p>{r.channelLabel}</p>
                                                {r.externalReference && <p className="text-muted-foreground">Ref. {r.externalReference}</p>}
                                            </div>
                                        ) : (
                                            `${r.method ?? '—'}${r.transactionReference ? ` · ${r.transactionReference}` : ''}`
                                        ),
                                },
                                {
                                    key: 'reason',
                                    label: 'Reason',
                                    render: (r) => (
                                        <div className="max-w-xs text-xs">
                                            <p>{r.reason}</p>
                                            <p className="text-muted-foreground">
                                                Recorded by {r.by ?? '—'}
                                                {r.confirmedBy ? ` · confirmed by ${r.confirmedBy} ${formatDate(r.confirmedAt, true)}` : ''}
                                                {r.cancelledBy ? ` · cancelled by ${r.cancelledBy}` : ''}
                                            </p>
                                            {r.confirmationNote && <p className="text-muted-foreground">Note: {r.confirmationNote}</p>}
                                            {r.cancellationReason && (
                                                <p className="text-muted-foreground">Cancelled: {r.cancellationReason}</p>
                                            )}
                                        </div>
                                    ),
                                },
                                { key: 'status', label: 'Status', render: (r) => <StatusBadge value={r.status} /> },
                                {
                                    key: 'amount',
                                    label: 'Amount',
                                    align: 'right',
                                    render: (r) => <Money value={r.amount} currency={currency} />,
                                },
                                {
                                    key: 'actions',
                                    label: '',
                                    render: (r) =>
                                        can.confirmRefunds && r.status === 'awaiting_provider' ? (
                                            <div className="flex justify-end gap-2">
                                                <ConfirmRefundDialog payment={payment} refund={r} today={today} />
                                                <ActionButton
                                                    url={`/school/finance/payments/${payment.id}/refunds/${r.id}/cancel`}
                                                    label="Cancel"
                                                    destructive
                                                    title={`Cancel refund ${r.reference}?`}
                                                    description="Use this when the refund was not made with the provider. It stays on record as cancelled."
                                                />
                                            </div>
                                        ) : null,
                                },
                            ]}
                        />
                    </Panel>
                </div>
            </div>
        </>
    );
}
