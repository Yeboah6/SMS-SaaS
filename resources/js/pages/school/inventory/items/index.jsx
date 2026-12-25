import { Head, Link } from '@inertiajs/react';
import { FolderTree, Plus, TriangleAlert } from 'lucide-react';

import { Money } from '@/components/finance/shared';
import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

const STOCK = [
    { value: 'low', label: 'Low stock' },
    { value: 'out', label: 'Out of stock' },
];

export default function Items({ items, filters, options, lowStock, currency }) {
    const f = useFilters('/school/inventory/items', filters);

    return (
        <>
            <Head title="Items and stock" />
            <PageHeader
                title="Items and stock"
                description="Books and supplies the school sells to students. This is not a library: items are sold, not lent."
                breadcrumbs={[{ title: 'Inventory' }]}
                actions={
                    <>
                        <Button asChild variant="outline">
                            <Link href="/school/inventory/categories">
                                <FolderTree className="size-4" /> Categories
                            </Link>
                        </Button>
                        <Can permission="inventory.manage">
                            <Button asChild>
                                <Link href="/school/inventory/items/create">
                                    <Plus className="size-4" /> New item
                                </Link>
                            </Button>
                        </Can>
                    </>
                }
            />
            {lowStock > 0 && f.values.stock !== 'low' && (
                <button
                    type="button"
                    onClick={() => f.setMany({ stock: 'low' })}
                    className="panel mb-4 flex w-full items-center gap-3 text-left text-sm"
                >
                    <TriangleAlert className="size-4 text-warning" />
                    <span>
                        {lowStock} item{lowStock === 1 ? ' is' : 's are'} at or below the reorder level.{' '}
                        <span className="text-primary">Show them</span>
                    </span>
                </button>
            )}
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.search} onChange={f.set('search', 300)} placeholder="Name or code" />
                    <FilterSelect
                        label="All categories"
                        value={f.values.category}
                        options={options.categories}
                        onChange={f.set('category')}
                    />
                    <FilterSelect label="Any stock level" value={f.values.stock} options={STOCK} onChange={f.set('stock')} />
                    <FilterSelect label="All statuses" value={f.values.status} options={options.statuses} onChange={f.set('status')} />
                </div>
                {items.data.length === 0 ? (
                    <EmptyState
                        title="No items found"
                        description="Add the items the school stocks, then receive purchases to bring them into stock."
                    />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Item</th>
                                    <th>Category</th>
                                    <th className="text-right">On hand</th>
                                    <th className="text-right">Reorder at</th>
                                    <th className="text-right">Price</th>
                                    <th>Stock</th>
                                </tr>
                            </thead>
                            <tbody>
                                {items.data.map((i) => (
                                    <tr key={i.id}>
                                        <td>
                                            <Link href={`/school/inventory/items/${i.id}`} className="font-medium hover:text-primary">
                                                {i.name}
                                            </Link>
                                            <p className="text-xs text-muted-foreground">{i.sku}</p>
                                        </td>
                                        <td className="text-xs">{i.category ?? '—'}</td>
                                        <td className="text-right tabular-nums">
                                            {i.quantity} <span className="text-xs text-muted-foreground">{i.unit}</span>
                                        </td>
                                        <td className="text-right tabular-nums">{Math.max(i.reorderLevel, i.minimumStock)}</td>
                                        <td className="text-right">
                                            <Money value={i.sellingPrice} currency={currency} />
                                        </td>
                                        <td>
                                            <StatusBadge value={i.stock} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={items.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
