import { Head, Link } from '@inertiajs/react';
import { Pencil } from 'lucide-react';

import { Money, SimpleTable } from '@/components/finance/shared';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

export default function Supplier({ supplier, purchases, expenses, totals, canManage, currency }) {
    return (
        <>
            <Head title={supplier.name} />
            <PageHeader
                title={supplier.name}
                breadcrumbs={[{ title: 'Suppliers', href: '/school/suppliers' }, { title: supplier.name }]}
                actions={
                    canManage && (
                        <Button asChild variant="outline">
                            <Link href={`/school/suppliers/${supplier.id}/edit`}>
                                <Pencil className="size-4" /> Edit
                            </Link>
                        </Button>
                    )
                }
            />
            <div className="grid gap-4 lg:grid-cols-3">
                <Panel title="Supplier" actions={<StatusBadge value={supplier.status} />}>
                    <Row label="Contact">{supplier.contactPerson ?? '—'}</Row>
                    <Row label="Phone">{supplier.phone ?? '—'}</Row>
                    <Row label="Email">{supplier.email ?? '—'}</Row>
                    <Row label="Address">{supplier.address ?? '—'}</Row>
                    {purchases && (
                        <Row label="Stock received">
                            <Money value={totals.received} currency={currency} />
                        </Row>
                    )}
                    {expenses && (
                        <Row label="Approved expenses">
                            <Money value={totals.approvedExpenses} currency={currency} />
                        </Row>
                    )}
                    {supplier.notes && <p className="mt-3 text-xs text-muted-foreground">{supplier.notes}</p>}
                </Panel>
                <div className="space-y-4 lg:col-span-2">
                    {purchases && (
                        <Panel title="Recent purchases">
                            <SimpleTable
                                rows={purchases}
                                empty={{ title: 'No purchases' }}
                                columns={[
                                    {
                                        key: 'reference',
                                        label: 'Purchase',
                                        render: (p) => (
                                            <Link href={`/school/inventory/purchases/${p.id}`} className="font-medium hover:text-primary">
                                                {p.reference}
                                            </Link>
                                        ),
                                    },
                                    { key: 'date', label: 'Date', render: (p) => formatDate(p.date) },
                                    {
                                        key: 'total',
                                        label: 'Total',
                                        align: 'right',
                                        render: (p) => <Money value={p.total} currency={currency} />,
                                    },
                                    { key: 'status', label: 'Status', render: (p) => <StatusBadge value={p.status} /> },
                                ]}
                            />
                        </Panel>
                    )}
                    {expenses && (
                        <Panel title="Recent expenses">
                            <SimpleTable
                                rows={expenses}
                                empty={{ title: 'No expenses' }}
                                columns={[
                                    {
                                        key: 'reference',
                                        label: 'Expense',
                                        render: (e) => (
                                            <Link href={`/school/finance/expenses/${e.id}`} className="font-medium hover:text-primary">
                                                {e.reference}
                                            </Link>
                                        ),
                                    },
                                    { key: 'description', label: 'Description' },
                                    { key: 'date', label: 'Date', render: (e) => formatDate(e.date) },
                                    {
                                        key: 'amount',
                                        label: 'Amount',
                                        align: 'right',
                                        render: (e) => <Money value={e.amount} currency={currency} />,
                                    },
                                    { key: 'status', label: 'Status', render: (e) => <StatusBadge value={e.status} /> },
                                ]}
                            />
                        </Panel>
                    )}
                </div>
            </div>
        </>
    );
}
