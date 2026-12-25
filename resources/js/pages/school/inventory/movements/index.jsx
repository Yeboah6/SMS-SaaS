import { Head, Link } from '@inertiajs/react';
import { SlidersHorizontal } from 'lucide-react';

import { Money } from '@/components/finance/shared';
import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/hooks/use-filters';
import { formatDate } from '@/utils/format';

/** The stock ledger: append-only, every change with the quantity before and after. */
export default function Movements({ movements, filters, types, items, currency }) {
    const f = useFilters('/school/inventory/movements', filters);

    return (
        <>
            <Head title="Stock movements" />
            <PageHeader
                title="Stock movements"
                description="Every change to stock: purchases received, sales, voided sales and adjustments. Entries are never edited or deleted."
                breadcrumbs={[{ title: 'Inventory', href: '/school/inventory/items' }, { title: 'Stock movements' }]}
                actions={
                    <Can permission="inventory.stock.adjust">
                        <Button asChild>
                            <Link href="/school/inventory/adjustments/create">
                                <SlidersHorizontal className="size-4" /> Adjust stock
                            </Link>
                        </Button>
                    </Can>
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <FilterSelect label="All items" value={f.values.item} options={items} onChange={f.set('item')} />
                    <FilterSelect label="All movement types" value={f.values.type} options={types} onChange={f.set('type')} />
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
                {movements.data.length === 0 ? (
                    <EmptyState title="No movements" description="Stock received, sold or adjusted appears here." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>When</th>
                                    <th>Item</th>
                                    <th>Movement</th>
                                    <th className="text-right">Change</th>
                                    <th className="text-right">Before</th>
                                    <th className="text-right">After</th>
                                    <th className="text-right">Unit cost</th>
                                    <th>By</th>
                                </tr>
                            </thead>
                            <tbody>
                                {movements.data.map((m, index) => (
                                    <tr key={index}>
                                        <td className="text-xs">{formatDate(m.date, true)}</td>
                                        <td>
                                            {m.link ? (
                                                <Link href={m.link} className="font-medium hover:text-primary">
                                                    {m.item}
                                                </Link>
                                            ) : (
                                                (m.item ?? '—')
                                            )}
                                        </td>
                                        <td>
                                            {m.type}
                                            {(m.source || m.reason) && (
                                                <p className="max-w-xs text-xs text-muted-foreground">
                                                    {[m.source, m.reason].filter(Boolean).join(' · ')}
                                                </p>
                                            )}
                                        </td>
                                        <td
                                            className={`text-right tabular-nums ${String(m.quantity).startsWith('-') ? 'text-destructive' : 'text-success'}`}
                                        >
                                            {m.quantity}
                                        </td>
                                        <td className="text-right tabular-nums">{m.before}</td>
                                        <td className="text-right tabular-nums">{m.after}</td>
                                        <td className="text-right">
                                            <Money value={m.cost} currency={currency} />
                                        </td>
                                        <td className="text-xs">{m.by ?? '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={movements.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
