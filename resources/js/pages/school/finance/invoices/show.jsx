import { Head, Link } from '@inertiajs/react';
import { Download, HandCoins, Pencil } from 'lucide-react';

import { ActionButton, Money, SimpleTable, StudentCell } from '@/components/finance/shared';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

export default function Invoice({ invoice, can }) {
    const base = `/school/finance/invoices/${invoice.id}`;
    const currency = invoice.currency;

    return (
        <>
            <Head title={`Invoice ${invoice.number}`} />
            <PageHeader
                title={`Invoice ${invoice.number}`}
                description={`${invoice.kindLabel}${invoice.term ? ` · ${invoice.term}` : ''}`}
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Invoices', href: '/school/finance/invoices' },
                    { title: invoice.number },
                ]}
                actions={
                    <>
                        <Button asChild variant="outline">
                            <a href={`${base}/pdf`} target="_blank" rel="noreferrer">
                                <Download className="size-4" /> PDF
                            </a>
                        </Button>
                        {can.manage && (
                            <Button asChild variant="outline">
                                <Link href={`${base}/edit`}>
                                    <Pencil className="size-4" /> Edit
                                </Link>
                            </Button>
                        )}
                        {can.cancel && (
                            <ActionButton
                                url={`${base}/cancel`}
                                label="Cancel invoice"
                                size="default"
                                destructive
                                title={`Cancel invoice ${invoice.number}?`}
                                description="The invoice stays on record as cancelled and its fees can be billed again. An invoice with money paid on it cannot be cancelled."
                            />
                        )}
                        {can.pay && invoice.kind !== 'sale' && (
                            <Button asChild>
                                <Link href={`/school/finance/payments/create?student=${invoice.student.id}&invoice=${invoice.id}`}>
                                    <HandCoins className="size-4" /> Record payment
                                </Link>
                            </Button>
                        )}
                    </>
                }
            />
            <div className="grid gap-4 lg:grid-cols-3">
                <div className="space-y-4">
                    <Panel title="Invoice" actions={<StatusBadge value={invoice.status} />}>
                        <div className="mb-3">
                            <StudentCell student={{ ...invoice.student, class: invoice.class }} />
                        </div>
                        <Row label="Issued">{formatDate(invoice.issueDate)}</Row>
                        <Row label="Due">{formatDate(invoice.dueDate)}</Row>
                        <Row label="Issued by">{invoice.issuedBy ?? '—'}</Row>
                        {invoice.paidAt && <Row label="Paid in full">{formatDate(invoice.paidAt)}</Row>}
                        {invoice.sale && (
                            <Row label="Sale">
                                <Link href={`/school/inventory/sales/${invoice.sale.id}`} className="text-primary hover:underline">
                                    {invoice.sale.reference}
                                </Link>
                            </Row>
                        )}
                        {invoice.notes && <p className="mt-3 text-xs text-muted-foreground">{invoice.notes}</p>}
                    </Panel>
                    {invoice.cancelledAt && (
                        <Panel title="Cancelled">
                            <Row label="When">{formatDate(invoice.cancelledAt, true)}</Row>
                            <Row label="By">{invoice.cancelledBy ?? '—'}</Row>
                            <p className="mt-3 text-xs">{invoice.cancellationReason}</p>
                        </Panel>
                    )}
                </div>
                <div className="space-y-4 lg:col-span-2">
                    <Panel title="Items">
                        <SimpleTable
                            rows={invoice.items}
                            columns={[
                                {
                                    key: 'description',
                                    label: 'Description',
                                    render: (i) => (
                                        <span className={i.reduction ? 'pl-4 text-muted-foreground' : undefined}>
                                            {i.description}
                                            {i.optional && <span className="ml-1 text-xs text-muted-foreground">(optional)</span>}
                                        </span>
                                    ),
                                },
                                { key: 'quantity', label: 'Qty', align: 'right', render: (i) => (i.reduction ? '' : i.quantity) },
                                {
                                    key: 'unitAmount',
                                    label: 'Unit',
                                    align: 'right',
                                    render: (i) => (i.reduction ? '' : <Money value={i.unitAmount} currency={currency} />),
                                },
                                {
                                    key: 'amount',
                                    label: 'Amount',
                                    align: 'right',
                                    render: (i) => <Money value={i.amount} currency={currency} />,
                                },
                            ]}
                        />
                        <div className="mt-3 ml-auto max-w-xs">
                            <Row label="Subtotal">
                                <Money value={invoice.subtotal} currency={currency} />
                            </Row>
                            {invoice.reductions !== '0.00' && (
                                <Row label="Discounts and scholarships">
                                    -<Money value={invoice.reductions} currency={currency} />
                                </Row>
                            )}
                            <Row label="Total">
                                <Money value={invoice.total} currency={currency} />
                            </Row>
                            <Row label="Paid">
                                <Money value={invoice.paid} currency={currency} />
                            </Row>
                            <Row label="Balance">
                                <b>
                                    <Money value={invoice.balance} currency={currency} />
                                </b>
                            </Row>
                        </div>
                    </Panel>
                    <Panel title="Payments">
                        <SimpleTable
                            rows={invoice.payments}
                            rowKey="receipt"
                            empty={{ title: 'No payments yet' }}
                            columns={[
                                {
                                    key: 'receipt',
                                    label: 'Receipt',
                                    render: (p) => (
                                        <Link href={`/school/finance/payments/${p.id}`} className="font-medium hover:text-primary">
                                            {p.receipt}
                                        </Link>
                                    ),
                                },
                                { key: 'date', label: 'Date', render: (p) => formatDate(p.date) },
                                { key: 'method', label: 'Method' },
                                {
                                    key: 'amount',
                                    label: 'Applied',
                                    align: 'right',
                                    render: (p) => <Money value={p.amount} currency={currency} />,
                                },
                                {
                                    key: 'refunded',
                                    label: 'Refunded',
                                    align: 'right',
                                    render: (p) => <Money value={p.refunded} currency={currency} />,
                                },
                                { key: 'status', label: 'Status', render: (p) => <StatusBadge value={p.status} /> },
                            ]}
                        />
                    </Panel>
                </div>
            </div>
        </>
    );
}
