import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { AttemptsTable, methodLabel } from '@/components/billing/tables';

import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { formatDate, formatMoney } from '@/utils/format';

/** What the provider has confirmed. Reaching this page from the checkout does not by itself mean the payment succeeded. */
function Outcome({ payment, invoicePayable }) {
    if (['successful', 'partially_refunded', 'refunded'].includes(payment.status)) {
        return (
            <p className="rounded-xl bg-success-soft p-3 text-xs">
                Payment confirmed by {payment.providerLabel} on {formatDate(payment.paidAt, true)}.
                {payment.reviewStatus === 'review'
                    ? ' Our billing team is reviewing it and will contact you.'
                    : ' Your subscription has been updated.'}
            </p>
        );
    }

    if (['pending', 'processing'].includes(payment.status)) {
        return (
            <p className="rounded-xl border border-dashed p-3 text-xs text-muted-foreground">
                We are waiting for {payment.providerLabel ?? 'the provider'} to confirm this payment. Mobile Money payments can take a few
                minutes after you approve them on your phone. This page does not change anything by itself: your subscription is updated
                only when the provider confirms the payment.
            </p>
        );
    }

    return (
        <p className="rounded-xl bg-danger-soft p-3 text-xs text-destructive">
            This payment was not completed{payment.status === 'expired' ? ' in time' : ''}. No money was taken for it.
            {invoicePayable ? ' You can try again from the invoice.' : ''}
        </p>
    );
}

export default function SchoolPayment({ payment, attempts, returned, invoicePayable }) {
    const [checking, setChecking] = useState(false);
    const open = ['pending', 'processing'].includes(payment.status);

    const refresh = () =>
        router.post(
            `/school/billing/payments/${payment.id}/refresh`,
            {},
            { preserveScroll: true, onStart: () => setChecking(true), onFinish: () => setChecking(false) },
        );

    return (
        <>
            <Head title={`Payment ${payment.reference}`} />
            <PageHeader
                title={returned ? 'Payment status' : `Payment ${payment.reference}`}
                description={payment.description}
                breadcrumbs={[{ title: 'School' }, { title: 'Billing', href: '/school/billing' }, { title: payment.reference }]}
                actions={
                    open && (
                        <Button variant="outline" disabled={checking} onClick={refresh}>
                            {checking ? 'Checking…' : 'Check status'}
                        </Button>
                    )
                }
            />

            <div className="mb-4">
                <Outcome payment={payment} invoicePayable={invoicePayable} />
            </div>

            <div className="grid gap-4 md:grid-cols-2">
                <Panel title="Payment">
                    <Row label="Reference">{payment.reference}</Row>
                    <Row label="Amount">{formatMoney(payment.amount.amount, payment.amount.currency)}</Row>
                    <Row label="For">{payment.purposeLabel}</Row>
                    <Row label="Status">
                        <StatusBadge value={payment.status} />
                    </Row>
                    <Row label="Provider">{payment.providerLabel ?? '—'}</Row>
                    <Row label="Method">{methodLabel(payment.method)}</Row>
                    {payment.paidAt && <Row label="Paid">{formatDate(payment.paidAt, true)}</Row>}
                </Panel>
                <Panel title="Documents">
                    {payment.invoiceId && (
                        <Row label="Invoice">
                            <Link href={`/school/billing/invoices/${payment.invoiceId}`} className="text-primary hover:underline">
                                {payment.invoiceNumber}
                            </Link>
                        </Row>
                    )}
                    <Row label="Receipt">
                        {payment.receiptId ? (
                            <a href={`/school/billing/receipts/${payment.receiptId}/pdf`} className="text-primary hover:underline">
                                Download receipt
                            </a>
                        ) : (
                            'Issued once the payment is confirmed'
                        )}
                    </Row>
                </Panel>
            </div>

            <div className="section-gap grid gap-4">
                <Panel title="Attempts">
                    <AttemptsTable attempts={attempts} />
                </Panel>
            </div>
        </>
    );
}
