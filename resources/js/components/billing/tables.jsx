import { Link } from '@inertiajs/react';

import { EmptyState } from '@/components/shared/empty-state';
import { StatusBadge } from '@/components/shared/status-badge';
import { Badge } from '@/components/ui/badge';
import { formatDate, formatMoney, titleCase } from '@/utils/format';

export const methodLabel = (method) => (method ? titleCase(method) : '—');

/** Base path of billing pages for the current side of the application. */

const base = (side) => (side === 'school' ? '/school/billing' : '/platform/billing');

export function InvoicesTable({ invoices, side, empty }) {
    if (invoices.length === 0) {
        return (
            <EmptyState
                title="No invoices"
                description={empty ?? 'Invoices are issued for subscriptions, renewals, upgrades and add-ons.'}
            />
        );
    }

    return (
        <div className="table-wrap">
            <table className="data-table">
                <thead>
                    <tr>
                        <th>Invoice</th>
                        {side === 'platform' && <th>School</th>}
                        <th>For</th>
                        <th>Amount</th>
                        <th>Due</th>
                        <th>Status</th>
                        <th className="text-right">Documents</th>
                    </tr>
                </thead>
                <tbody>
                    {invoices.map((invoice) => (
                        <tr key={invoice.id}>
                            <td className="font-mono text-[11px]">
                                {side === 'school' ? (
                                    <Link href={`/school/billing/invoices/${invoice.id}`} className="hover:text-primary">
                                        {invoice.number}
                                    </Link>
                                ) : invoice.paymentId ? (
                                    <Link href={`/platform/billing/payments/${invoice.paymentId}`} className="hover:text-primary">
                                        {invoice.number}
                                    </Link>
                                ) : (
                                    invoice.number
                                )}
                            </td>
                            {side === 'platform' && <td>{invoice.school?.name ?? '—'}</td>}
                            <td>
                                <p>{invoice.description}</p>
                                <p className="mt-1 text-[10px] text-muted-foreground">{invoice.purposeLabel}</p>
                            </td>
                            <td>{formatMoney(invoice.amount.amount, invoice.amount.currency)}</td>
                            <td className="text-muted-foreground">
                                {invoice.paidAt ? `Paid ${formatDate(invoice.paidAt)}` : formatDate(invoice.dueAt)}
                            </td>
                            <td>
                                <StatusBadge value={invoice.status} />
                            </td>
                            <td className="space-x-3 text-right text-xs">
                                <a href={`${base(side)}/invoices/${invoice.id}/pdf`} className="text-primary hover:underline">
                                    Invoice PDF
                                </a>
                                {invoice.receiptId && (
                                    <a href={`${base(side)}/receipts/${invoice.receiptId}/pdf`} className="text-primary hover:underline">
                                        Receipt
                                    </a>
                                )}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

export function PaymentsTable({ payments, side }) {
    if (payments.length === 0) {
        return <EmptyState title="No payments" description="Payments appear here once an invoice is paid online." />;
    }

    return (
        <div className="table-wrap">
            <table className="data-table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        {side === 'platform' && <th>School</th>}
                        <th>For</th>
                        <th>Amount</th>
                        <th>Provider</th>
                        <th>Date</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    {payments.map((payment) => (
                        <tr key={payment.id}>
                            <td className="font-mono text-[11px]">
                                <Link href={`${base(side)}/payments/${payment.id}`} className="hover:text-primary">
                                    {payment.reference}
                                </Link>
                            </td>
                            {side === 'platform' && <td>{payment.school?.name ?? '—'}</td>}
                            <td>{payment.purposeLabel}</td>
                            <td>
                                {formatMoney(payment.amount.amount, payment.amount.currency)}
                                {Number(payment.refundedAmount) > 0 && (
                                    <p className="mt-1 text-[10px] text-muted-foreground">
                                        Refunded {formatMoney(payment.refundedAmount, payment.amount.currency)}
                                    </p>
                                )}
                            </td>
                            <td>
                                {payment.providerLabel ?? '—'}
                                {payment.method && <p className="mt-1 text-[10px] text-muted-foreground">{methodLabel(payment.method)}</p>}
                            </td>
                            <td className="text-muted-foreground">{formatDate(payment.paidAt ?? payment.createdAt)}</td>
                            <td className="space-x-1">
                                <StatusBadge value={payment.status} />
                                {payment.reviewStatus === 'review' && <Badge variant="danger">Needs review</Badge>}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

export function AttemptsTable({ attempts }) {
    if (attempts.length === 0) {
        return <EmptyState title="No payment attempts" description="Each checkout started with a provider is listed here." />;
    }

    return (
        <div className="table-wrap">
            <table className="data-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Provider reference</th>
                        <th>Provider</th>
                        <th>Started</th>
                        <th>Last checked</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    {attempts.map((attempt) => (
                        <tr key={attempt.reference}>
                            <td>{attempt.number}</td>
                            <td className="font-mono text-[11px]">
                                {attempt.reference}
                                {attempt.providerTransactionId && (
                                    <p className="mt-1 text-[10px] text-muted-foreground">Transaction {attempt.providerTransactionId}</p>
                                )}
                            </td>
                            <td>
                                {attempt.providerLabel ?? attempt.provider}
                                {attempt.method && <p className="mt-1 text-[10px] text-muted-foreground">{methodLabel(attempt.method)}</p>}
                            </td>
                            <td className="text-muted-foreground">{formatDate(attempt.startedAt, true)}</td>
                            <td className="text-muted-foreground">{formatDate(attempt.lastCheckedAt, true)}</td>
                            <td>
                                <StatusBadge value={attempt.status} />
                                {attempt.failureReason && <p className="mt-1 text-[10px] text-muted-foreground">{attempt.failureReason}</p>}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

export function ReceiptsTable({ receipts, side }) {
    if (receipts.length === 0) {
        return <EmptyState title="No receipts" description="A receipt is issued for every confirmed payment." />;
    }

    return (
        <div className="table-wrap">
            <table className="data-table">
                <thead>
                    <tr>
                        <th>Receipt</th>
                        <th>Payment</th>
                        <th>Invoice</th>
                        <th>Amount</th>
                        <th>Issued</th>
                        <th className="text-right">Download</th>
                    </tr>
                </thead>
                <tbody>
                    {receipts.map((receipt) => (
                        <tr key={receipt.id}>
                            <td className="font-mono text-[11px]">{receipt.number}</td>
                            <td className="font-mono text-[11px]">{receipt.paymentReference ?? '—'}</td>
                            <td className="font-mono text-[11px]">{receipt.invoiceNumber ?? '—'}</td>
                            <td>{formatMoney(receipt.amount.amount, receipt.amount.currency)}</td>
                            <td className="text-muted-foreground">{formatDate(receipt.issuedAt)}</td>
                            <td className="text-right text-xs">
                                <a href={`${base(side)}/receipts/${receipt.id}/pdf`} className="text-primary hover:underline">
                                    PDF
                                </a>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

export function RefundsTable({ refunds, withSchool = false, renderAction }) {
    if (refunds.length === 0) {
        return <EmptyState title="No refunds" description="Refunds requested by the billing team appear here." />;
    }

    return (
        <div className="table-wrap">
            <table className="data-table">
                <thead>
                    <tr>
                        <th>Refund</th>
                        {withSchool && <th>School</th>}
                        <th>Payment</th>
                        <th>Amount</th>
                        <th>Reason</th>
                        <th>Requested</th>
                        <th>Status</th>
                        {renderAction && <th />}
                    </tr>
                </thead>
                <tbody>
                    {refunds.map((refund) => (
                        <tr key={refund.id}>
                            <td className="font-mono text-[11px]">
                                {refund.reference}
                                {refund.providerRefundReference && (
                                    <p className="mt-1 text-[10px] text-muted-foreground">
                                        {refund.providerLabel} {refund.providerRefundReference}
                                    </p>
                                )}
                            </td>
                            {withSchool && <td>{refund.school?.name ?? '—'}</td>}
                            <td className="font-mono text-[11px]">
                                {refund.payment ? (
                                    <Link href={`/platform/billing/payments/${refund.payment.id}`} className="hover:text-primary">
                                        {refund.payment.reference}
                                    </Link>
                                ) : (
                                    '—'
                                )}
                            </td>
                            <td>{formatMoney(refund.amount.amount, refund.amount.currency)}</td>
                            <td className="max-w-[240px] text-muted-foreground">{refund.reason}</td>
                            <td className="text-muted-foreground">
                                {formatDate(refund.createdAt)}
                                {refund.requestedBy && <p className="mt-1 text-[10px]">{refund.requestedBy}</p>}
                            </td>
                            <td>
                                <StatusBadge value={refund.status} />
                                {refund.failureReason && <p className="mt-1 text-[10px] text-muted-foreground">{refund.failureReason}</p>}
                            </td>
                            {renderAction && <td className="text-right">{renderAction(refund)}</td>}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

export function WebhookEventsTable({ events, renderAction }) {
    if (events.length === 0) {
        return <EmptyState title="No provider events" description="Webhook notifications from payment providers are listed here." />;
    }

    return (
        <div className="table-wrap">
            <table className="data-table">
                <thead>
                    <tr>
                        <th>Received</th>
                        <th>Provider</th>
                        <th>Event</th>
                        <th>Reference</th>
                        <th>Signature</th>
                        <th>Status</th>
                        {renderAction && <th />}
                    </tr>
                </thead>
                <tbody>
                    {events.map((event) => (
                        <tr key={event.id}>
                            <td className="text-muted-foreground">{formatDate(event.receivedAt, true)}</td>
                            <td>{event.providerLabel ?? event.provider}</td>
                            <td className="font-mono text-[11px]">
                                {event.eventType ?? '—'}
                                {event.providerStatus && <p className="mt-1 text-[10px] text-muted-foreground">{event.providerStatus}</p>}
                            </td>
                            <td className="font-mono text-[11px]">{event.reference ?? '—'}</td>
                            <td>
                                {event.signatureValid ? <Badge variant="success">Valid</Badge> : <Badge variant="danger">Invalid</Badge>}
                            </td>
                            <td>
                                <StatusBadge value={event.status} />
                                {event.error && <p className="mt-1 text-[10px] text-muted-foreground">{event.error}</p>}
                            </td>
                            {renderAction && <td className="text-right">{renderAction(event)}</td>}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
