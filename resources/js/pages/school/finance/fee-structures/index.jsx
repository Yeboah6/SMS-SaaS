import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';

import { Money } from '@/components/finance/shared';
import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

export default function FeeStructures({ structures, filters, options }) {
    const f = useFilters('/school/finance/fee-structures', filters);

    return (
        <>
            <Head title="Fee structures" />
            <PageHeader
                title="Fee structures"
                description="What each fee costs, for which classes and period. Only active structures are billed."
                breadcrumbs={[{ title: 'School finance', href: '/school/finance' }, { title: 'Fee structures' }]}
                actions={
                    <>
                        <Can permission="finance.fee_categories.view">
                            <Button asChild variant="outline">
                                <Link href="/school/finance/fee-categories">Categories</Link>
                            </Button>
                        </Can>
                        <Can permission="finance.fee_structures.manage">
                            <Button asChild>
                                <Link href="/school/finance/fee-structures/create">
                                    <Plus className="size-4" /> New fee structure
                                </Link>
                            </Button>
                        </Can>
                    </>
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <FilterSelect
                        label="All years"
                        value={f.values.year}
                        options={options.years.map((y) => ({ value: y.value, label: y.label }))}
                        onChange={f.set('year')}
                    />
                    <FilterSelect
                        label="All categories"
                        value={f.values.category}
                        options={options.categories}
                        onChange={f.set('category')}
                    />
                    <FilterSelect label="All statuses" value={f.values.status} options={options.statuses} onChange={f.set('status')} />
                </div>
                {structures.data.length === 0 ? (
                    <EmptyState
                        title="No fee structures"
                        description="Create the fees the school charges for the year, then activate them."
                    />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Fee</th>
                                    <th>Category</th>
                                    <th>Period</th>
                                    <th>Classes</th>
                                    <th className="text-right">Amount</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {structures.data.map((s) => (
                                    <tr key={s.id}>
                                        <td>
                                            <Link
                                                href={`/school/finance/fee-structures/${s.id}`}
                                                className="font-medium hover:text-primary"
                                            >
                                                {s.name}
                                            </Link>
                                            <p className="text-xs text-muted-foreground">
                                                {s.frequencyLabel} · {s.mandatory ? 'Mandatory' : 'Optional'}
                                            </p>
                                        </td>
                                        <td>{s.category}</td>
                                        <td className="text-xs">
                                            {s.year}
                                            {s.term ? ` · ${s.term}` : ''}
                                        </td>
                                        <td className="text-xs">{s.allClasses ? 'All classes' : s.classes.join(', ') || '—'}</td>
                                        <td className="text-right">
                                            <Money value={s.amount} currency={s.currency} />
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
                <Pagination meta={structures.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
