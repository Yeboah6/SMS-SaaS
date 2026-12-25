import { Head, Link } from '@inertiajs/react';
import { Pencil, ShoppingCart, SlidersHorizontal } from 'lucide-react';

import { Money, SimpleTable } from '@/components/finance/shared';
import { PageHeader } from '@/components/shared/page-header';
import { StatCard } from '@/components/shared/stat-card';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

export default function Item({ item, movements, totals, can, currency }) {
    return (
        <>
            <Head title={item.name} />
            <PageHeader
                title={item.name}
                description={`${item.sku} · ${item.category ?? 'No category'}`}
                breadcrumbs={[{ title: 'Inventory', href: '/school/inventory/items' }, { title: item.name }]}
                actions={
                    <>
                        {can.manage && (
                            <Button asChild variant="outline">
                                <Link href={`/school/inventory/items/${item.id}/edit`}>
                                    <Pencil className="size-4" /> Edit
                                </Link>
                            </Button>
                        )}
                        {can.adjust && (
                            <Button asChild variant="outline">
                                <Link href={`/school/inventory/adjustments/create?item=${item.id}`}>
                                    <SlidersHorizontal className="size-4" /> Adjust stock
                                </Link>
                            </Button>
                        )}
                        {can.sell && item.quantity > 0 && (
                            <Button asChild>
                                <Link href={`/school/inventory/sales/create?item=${item.id}`}>
                                    <ShoppingCart className="size-4" /> Sell
                                </Link>
                            </Button>
                        )}
                    </>
                }
            />
            <div className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <StatCard label="On hand" value={item.quantity} hint={item.unit} featured />
                <StatCard label="Stock value" value={<Money value={item.value} currency={currency} />} hint="At weighted average cost" />
                <StatCard label="Received" value={totals.purchased} hint="From purchases" />
                <StatCard label="Sold" value={totals.sold} hint="Completed sales" />
            </div>
            <div className="grid gap-4 lg:grid-cols-3">
                <div className="space-y-4">
                    {item.hasImage && (
                        <div className="panel">
                            <img
                                src={`/school/inventory/items/${item.id}/image`}
                                alt={item.name}
                                className="mx-auto max-h-56 rounded-xl object-contain"
                            />
                        </div>
                    )}
                    <Panel title="Item" actions={<StatusBadge value={item.stock} />}>
                        <Row label="Selling price">
                            <Money value={item.sellingPrice} currency={currency} />
                        </Row>
                        <Row label="Usual purchase price">
                            <Money value={item.purchasePrice} currency={currency} />
                        </Row>
                        <Row label="Average cost">{`${currency} ${item.averageCost}`}</Row>
                        <Row label="Minimum stock">{item.minimumStock}</Row>
                        <Row label="Reorder level">{item.reorderLevel}</Row>
                        <Row label="Usual supplier">
                            {item.supplier ? (
                                <Link href={`/school/suppliers/${item.supplier.id}`} className="text-primary hover:underline">
                                    {item.supplier.name}
                                </Link>
                            ) : (
                                '—'
                            )}
                        </Row>
                        <Row label="Status">
                            <StatusBadge value={item.status} />
                        </Row>
                        {item.description && <p className="mt-3 text-xs text-muted-foreground">{item.description}</p>}
                    </Panel>
                </div>
                <div className="lg:col-span-2">
                    <Panel title="Stock movements" actions={<span className="text-xs text-muted-foreground">Latest 50</span>}>
                        <SimpleTable
                            rows={movements}
                            rowKey="_"
                            empty={{
                                title: 'No movements yet',
                                description: 'Stock received, sold or adjusted appears here with the quantity before and after.',
                            }}
                            columns={[
                                { key: 'date', label: 'When', render: (m) => formatDate(m.date, true) },
                                {
                                    key: 'type',
                                    label: 'Movement',
                                    render: (m) => (
                                        <>
                                            {m.type}
                                            {(m.source || m.reason) && (
                                                <p className="max-w-xs text-xs text-muted-foreground">{m.source ?? m.reason}</p>
                                            )}
                                        </>
                                    ),
                                },
                                { key: 'quantity', label: 'Change', align: 'right' },
                                { key: 'before', label: 'Before', align: 'right' },
                                { key: 'after', label: 'After', align: 'right' },
                                { key: 'by', label: 'By' },
                            ]}
                        />
                    </Panel>
                </div>
            </div>
        </>
    );
}
