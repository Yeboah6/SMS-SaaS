import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';

import { Money } from '@/components/finance/shared';
import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/hooks/use-filters';
import { formatDate } from '@/utils/format';

export default function Purchases({ purchases, filters, statuses, currency }) {
    const f = useFilters('/school/inventory/purchases', filters);

    return (
        <>
            <Head title="Purchases" />
            <PageHeader
                title="Purchases"
                description="Stock bought from suppliers. Stock goes up only when a purchase is received."
                breadcrumbs={[{ title: 'Inventory', href: '/school/inventory/items' }, { title: 'Purchases' }]}
                actions={
                    <Can permission="inventory.purchases.manage">
                        <Button asChild>
                            <Link href="/school/inventory/purchases/create">
                                <Plus className="size-4" /> New purchase
                            </Link>
                        </Button>
                    </Can>
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.search} onChange={f.set('search', 300)} placeholder="Reference, supplier or invoice" />
                    <FilterSelect label="All statuses" value={f.values.status} options={statuses} onChange={f.set('status')} />
                    <Input
                        type="date"
                        aria-label="From"
                        className="!w-auto"
                        value={f.values.from}
                        onChange={(e) => f.set('from')(e.target.value)}
                    />
                    <Input
                        type="date"
                        aria-label="To"
                        className="!w-auto"
                        value={f.values.to}
                        onChange={(e) => f.set('to')(e.target.value)}
                    />
                </div>
                {purchases.data.length === 0 ? (
                    <EmptyState
                        title="No purchases"
                        description="Record a purchase when you order stock, then receive it when the goods arrive."
                    />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Purchase</th>
                                    <th>Supplier</th>
                                    <th>Date</th>
                                    <th className="text-right">Units</th>
                                    <th className="text-right">Total</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {purchases.data.map((p) => (
                                    <tr key={p.id}>
                                        <td>
                                            <Link href={`/school/inventory/purchases/${p.id}`} className="font-medium hover:text-primary">
                                                {p.reference}
                                            </Link>
                                            {p.supplierInvoice && (
                                                <p className="text-xs text-muted-foreground">Invoice {p.supplierInvoice}</p>
                                            )}
                                        </td>
                                        <td className="text-xs">{p.supplierName ?? '—'}</td>
                                        <td className="text-xs">{formatDate(p.date)}</td>
                                        <td className="text-right tabular-nums">{p.units}</td>
                                        <td className="text-right">
                                            <Money value={p.total} currency={p.currency ?? currency} />
                                        </td>
                                        <td>
                                            <StatusBadge value={p.status} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={purchases.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
