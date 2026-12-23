import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { BillingNav } from '@/components/billing/billing-nav';
import { AttemptsTable, methodLabel, RefundsTable, WebhookEventsTable } from '@/components/billing/tables';

import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAction } from '@/hooks/use-action';
import { formatDate, formatMoney } from '@/utils/format';

function RefundDialog({ payment }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ amount: payment.refundable, reason: '' });

    const submit = (event) => {
        event.preventDefault();
        form.post(`/platform/billing/payments/${payment.id}/refunds`, { preserveScroll: true, onSuccess: () => setOpen(false) });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline">Refund</Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit}>
                    <DialogHeader>
                        <DialogTitle>Refund payment {payment.reference}</DialogTitle>
                        <DialogDescription>
                            The refund is sent to {payment.providerLabel}. At most{' '}
                            {formatMoney(payment.refundable, payment.amount.currency)} can be refunded. The school's subscription is not
                            changed automatically.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="my-4 space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="amount">Amount ({payment.amount.currency})</Label>
                            <Input
                                id="amount"
                                inputMode="decimal"
                                value={form.data.amount}
                                onChange={(e) => form.setData('amount', e.target.value)}
                            />
                            <InputError message={form.errors.amount} />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="reason">Reason</Label>
                            <Input id="reason" value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} />
                            <InputError message={form.errors.reason} />
                        </div>
                    </div>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="ghost">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button type="submit" variant="destructive" disabled={form.processing}>
                            {form.processing ? 'Sending…' : 'Send refund'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function BillingPayment({ payment, invoice, receipt, attempts, refunds, events, can }) {
    const action = useAction();
    const [verifying, setVerifying] = useState(false);

    const verify = () =>
        router.post(
            `/platform/billing/payments/${payment.id}/verify`,
            {},
            { preserveScroll: true, onStart: () => setVerifying(true), onFinish: () => setVerifying(false) },
        );

    return (
        <>
            <Head title={`Payment ${payment.reference}`} />
            <PageHeader
                title={`Payment ${payment.reference}`}
                description={payment.school ? `${payment.school.name} · ${payment.description}` : payment.description}
                breadcrumbs={[
                    { title: 'Platform' },
                    { title: 'Billing', href: '/platform/billing' },
                    { title: 'Transactions', href: '/platform/billing/payments' },
                    { title: payment.reference },
                ]}
                actions={
                    <div className="flex flex-wrap gap-2">
                        {can.reconcile && (
                            <Button variant="outline" disabled={verifying} onClick={verify}>
                                {verifying ? 'Checking…' : 'Verify with provider'}
                            </Button>
                        )}
                        {can.refund && <RefundDialog payment={payment} />}
                    </div>
                }
            />
            <BillingNav />

            {payment.reviewStatus === 'review' && (
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-md border border-destructive/40 p-3 text-xs">
                    <span className="text-destructive">Needs review: {payment.reviewReason}</span>
                    {can.reconcile && (
                        <ConfirmDialog
                            trigger={
                                <Button variant="outline" size="sm">
                                    Close review
                                </Button>
                            }
                            title="Close review"
                            description="Record what was done (for example, the duplicate payment was refunded). This does not change the payment, the invoice or the subscription."
                            confirmLabel="Close review"
                            requireReason
                            processing={action.processing}
                            error={action.error}
                            onConfirm={(note, close) => action.run(`/platform/billing/payments/${payment.id}/resolve`, { note }, close)}
                        />
                    )}
                </div>
            )}

            <div className="grid gap-4 md:grid-cols-2">
                <Panel title="Payment">
                    <Row label="Amount">{formatMoney(payment.amount.amount, payment.amount.currency)}</Row>
                    <Row label="Status">
                        <StatusBadge value={payment.status} />
                    </Row>
                    <Row label="For">{payment.purposeLabel}</Row>
                    <Row label="Provider">{payment.providerLabel ?? '—'}</Row>
                    <Row label="Method">{methodLabel(payment.method)}</Row>
                    <Row label="Provider reference">{payment.providerReference ?? '—'}</Row>
                    <Row label="Provider transaction">{payment.providerTransactionId ?? '—'}</Row>
                    <Row label="Paid">{formatDate(payment.paidAt, true)}</Row>
                    <Row label="Applied to subscription">{payment.fulfilledAt ? formatDate(payment.fulfilledAt, true) : 'No'}</Row>
                    <Row label="Refunded">{formatMoney(payment.refundedAmount, payment.amount.currency)}</Row>
                    <Row label="Last verified">{formatDate(payment.lastVerifiedAt, true)}</Row>
                </Panel>
                <Panel title="Invoice and receipt">
                    {invoice ? (
                        <>
                            <Row label="Invoice">
                                <a href={`/platform/billing/invoices/${invoice.id}/pdf`} className="text-primary hover:underline">
                                    {invoice.number}
                                </a>
                            </Row>
                            <Row label="Invoice status">
                                <StatusBadge value={invoice.status} />
                            </Row>
                            <Row label="Due">{formatDate(invoice.dueAt)}</Row>
                            <Row label="Payment request">{invoice.billingAction ?? '—'}</Row>
                        </>
                    ) : (
                        <p className="text-xs text-muted-foreground">No invoice.</p>
                    )}
                    <Row label="Receipt">
                        {receipt ? (
                            <a href={`/platform/billing/receipts/${receipt.id}/pdf`} className="text-primary hover:underline">
                                {receipt.number}
                            </a>
                        ) : (
                            'Not issued'
                        )}
                    </Row>
                    {payment.school && (
                        <Row label="School">
                            <Link href={`/platform/schools/${payment.school.id}`} className="text-primary hover:underline">
                                {payment.school.name}
                            </Link>
                        </Row>
                    )}
                </Panel>
            </div>

            <div className="section-gap grid gap-4">
                <Panel title="Attempts">
                    <AttemptsTable attempts={attempts} />
                </Panel>
                <Panel title="Refunds">
                    <RefundsTable refunds={refunds} />
                </Panel>
                <Panel title="Provider events">
                    <WebhookEventsTable events={events} />
                </Panel>
            </div>
        </>
    );
}
