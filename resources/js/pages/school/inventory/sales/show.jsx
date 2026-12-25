import { Head, Link } from '@inertiajs/react';
import { Download } from 'lucide-react';

import { ActionButton, Money, SimpleTable, StudentCell } from '@/components/finance/shared';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

export default function Sale({ sale, can }) {
    const currency = sale.currency;

    return (
        <>
            <Head title={`Sale ${sale.reference}`} />
            <PageHeader
                title={`Sale ${sale.reference}`}
                description={sale.student?.name}
                breadcrumbs={[
                    { title: 'Inventory', href: '/school/inventory/items' },
                    { title: 'Sales', href: '/school/inventory/sales' },
                    { title: sale.reference },
                ]}
                actions={
                    <>
                        <Button asChild variant="outline">
                            <a href={`/school/inventory/sales/${sale.id}/receipt`} target="_blank" rel="noreferrer">
                                <Download className="size-4" /> Receipt
                            </a>
                        </Button>
                        {can.pay && sale.invoice && (
                            <Button asChild variant="outline">
                                <Link href={`/school/finance/payments/create?student=${sale.student?.id}&invoice=${sale.invoice.id}`}>
                                    Take payment
                                </Link>
                            </Button>
                        )}
                        {can.void && (
                            <ActionButton
                                url={`/school/inventory/sales/${sale.id}/void`}
                                label="Void sale"
                                size="default"
                                destructive
                                title={`Void sale ${sale.reference}?`}
                                description="The items go back into stock, the sale invoice is cancelled and any payment taken with it is reversed. The sale stays on record as voided."
                            />
                        )}
                    </>
                }
            />
            <div className="grid gap-4 lg:grid-cols-3">
                <Panel title="Sale" actions={<StatusBadge value={sale.status} />}>
                    <div className="mb-3">
                        <StudentCell student={sale.student} />
                    </div>
                    <Row label="Date">{formatDate(sale.date)}</Row>
                    <Row label="Sold by">{sale.soldBy ?? '—'}</Row>
                    <Row label="Invoice">
                        {sale.invoice ? (
                            <Link href={`/school/finance/invoices/${sale.invoice.id}`} className="text-primary hover:underline">
                                {sale.invoice.number}
                            </Link>
                        ) : (
                            '—'
                        )}
                    </Row>
                    <Row label="Payment">
                        {sale.payment ? (
                            <Link href={`/school/finance/payments/${sale.payment.id}`} className="text-primary hover:underline">
                                {sale.payment.receipt}
                            </Link>
                        ) : (
                            'On credit'
                        )}
                    </Row>
                    <Row label="Paid">
                        <Money value={sale.paid} currency={currency} />
                    </Row>
                    <Row label="Owing">
                        <Money value={sale.balance} currency={currency} />
                    </Row>
                    {sale.notes && <p className="mt-3 text-xs text-muted-foreground">{sale.notes}</p>}
                    {sale.voidedAt && (
                        <p className="mt-3 text-xs text-destructive">
                            Voided {formatDate(sale.voidedAt, true)} by {sale.voidedBy ?? '—'}: {sale.voidReason}
                        </p>
                    )}
                </Panel>
                <div className="lg:col-span-2">
                    <Panel title="Items">
                        <SimpleTable
                            rows={sale.lines}
                            rowKey="_"
                            columns={[
                                {
                                    key: 'item',
                                    label: 'Item',
                                    render: (l) =>
                                        l.item ? (
                                            <Link href={`/school/inventory/items/${l.item.id}`} className="font-medium hover:text-primary">
                                                {l.item.name} <span className="text-xs text-muted-foreground">{l.item.sku}</span>
                                            </Link>
                                        ) : (
                                            '—'
                                        ),
                                },
                                { key: 'quantity', label: 'Quantity', align: 'right' },
                                {
                                    key: 'unitPrice',
                                    label: 'Price',
                                    align: 'right',
                                    render: (l) => <Money value={l.unitPrice} currency={currency} />,
                                },
                                {
                                    key: 'total',
                                    label: 'Total',
                                    align: 'right',
                                    render: (l) => <Money value={l.total} currency={currency} />,
                                },
                            ]}
                            footer={
                                <>
                                    <tr>
                                        <td colSpan={3} className="text-right">
                                            Subtotal
                                        </td>
                                        <td className="text-right">
                                            <Money value={sale.subtotal} currency={currency} />
                                        </td>
                                    </tr>
                                    {sale.discount !== '0.00' && (
                                        <tr>
                                            <td colSpan={3} className="text-right">
                                                Discount
                                            </td>
                                            <td className="text-right">
                                                -<Money value={sale.discount} currency={currency} />
                                            </td>
                                        </tr>
                                    )}
                                    <tr>
                                        <td colSpan={3} className="text-right font-medium">
                                            Total
                                        </td>
                                        <td className="text-right font-semibold">
                                            <Money value={sale.total} currency={currency} />
                                        </td>
                                    </tr>
                                </>
                            }
                        />
                    </Panel>
                </div>
            </div>
        </>
    );
}
