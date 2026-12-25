import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';

import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

export default function Suppliers({ suppliers, filters, statuses, canManage }) {
    const f = useFilters('/school/suppliers', filters);

    return (
        <>
            <Head title="Suppliers" />
            <PageHeader
                title="Suppliers"
                description="Who the school buys stock from and pays expenses to."
                breadcrumbs={[{ title: 'Suppliers' }]}
                actions={
                    canManage && (
                        <Button asChild>
                            <Link href="/school/suppliers/create">
                                <Plus className="size-4" /> New supplier
                            </Link>
                        </Button>
                    )
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.search} onChange={f.set('search', 300)} placeholder="Name, contact or phone" />
                    <FilterSelect label="All statuses" value={f.values.status} options={statuses} onChange={f.set('status')} />
                </div>
                {suppliers.data.length === 0 ? (
                    <EmptyState title="No suppliers" description="Add the businesses the school buys from." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Supplier</th>
                                    <th>Contact</th>
                                    <th className="text-right">Purchases</th>
                                    <th className="text-right">Expenses</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {suppliers.data.map((s) => (
                                    <tr key={s.id}>
                                        <td>
                                            <Link href={`/school/suppliers/${s.id}`} className="font-medium hover:text-primary">
                                                {s.name}
                                            </Link>
                                        </td>
                                        <td className="text-xs">
                                            {s.contactPerson ?? '—'}
                                            {s.phone && <p className="text-muted-foreground">{s.phone}</p>}
                                        </td>
                                        <td className="text-right">{s.purchases}</td>
                                        <td className="text-right">{s.expenses}</td>
                                        <td>
                                            <StatusBadge value={s.status} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={suppliers.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
