import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';

import { Money, StudentCell } from '@/components/finance/shared';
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

export default function Sales({ sales, filters, statuses, currency }) {
    const f = useFilters('/school/inventory/sales', filters);

    return (
        <>
            <Head title="Sales" />
            <PageHeader
                title="Sales"
                description="Books and supplies sold to students. Voided sales stay on record and their stock is put back."
                breadcrumbs={[{ title: 'Inventory', href: '/school/inventory/items' }, { title: 'Sales' }]}
                actions={
                    <Can permission="inventory.sales.manage">
                        <Button asChild>
                            <Link href="/school/inventory/sales/create">
                                <Plus className="size-4" /> New sale
                            </Link>
                        </Button>
                    </Can>
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.search} onChange={f.set('search', 300)} placeholder="Reference or student" />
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
                {sales.data.length === 0 ? (
                    <EmptyState title="No sales" description="Sales to students appear here with what they paid." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Sale</th>
                                    <th>Student</th>
                                    <th>Date</th>
                                    <th className="text-right">Units</th>
                                    <th className="text-right">Total</th>
                                    <th className="text-right">Owing</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {sales.data.map((s) => (
                                    <tr key={s.id}>
                                        <td>
                                            <Link href={`/school/inventory/sales/${s.id}`} className="font-medium hover:text-primary">
                                                {s.reference}
                                            </Link>
                                            {s.soldBy && <p className="text-xs text-muted-foreground">{s.soldBy}</p>}
                                        </td>
                                        <td>
                                            <StudentCell student={s.student} />
                                        </td>
                                        <td className="text-xs">{formatDate(s.date)}</td>
                                        <td className="text-right tabular-nums">{s.units}</td>
                                        <td className="text-right">
                                            <Money value={s.total} currency={s.currency ?? currency} />
                                        </td>
                                        <td className="text-right">
                                            <Money value={s.balance} currency={s.currency ?? currency} />
                                        </td>
                                        <td>
                                            <StatusBadge value={s.status} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={sales.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
