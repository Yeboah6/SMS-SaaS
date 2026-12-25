import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';

import { reductionLabel, StudentCell } from '@/components/finance/shared';
import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

export default function Discounts({ discounts, filters, options, currency }) {
    const f = useFilters('/school/finance/discounts', filters);

    return (
        <>
            <Head title="Discounts" />
            <PageHeader
                title="Discounts"
                description="Fixed or percentage reductions for a student or a class. Each one needs approval before it applies."
                breadcrumbs={[{ title: 'School finance', href: '/school/finance' }, { title: 'Discounts' }]}
                actions={
                    <Can permission="finance.discounts.manage">
                        <Button asChild>
                            <Link href="/school/finance/discounts/create">
                                <Plus className="size-4" /> New discount
                            </Link>
                        </Button>
                    </Can>
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <FilterSelect label="All statuses" value={f.values.status} options={options.statuses} onChange={f.set('status')} />
                    <FilterSelect label="All years" value={f.values.year} options={options.years} onChange={f.set('year')} />
                </div>
                {discounts.data.length === 0 ? (
                    <EmptyState title="No discounts" description="Discounts recorded for students or classes appear here." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Discount</th>
                                    <th>For</th>
                                    <th>Period</th>
                                    <th className="text-right">Value</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {discounts.data.map((d) => (
                                    <tr key={d.id}>
                                        <td>
                                            <Link href={`/school/finance/discounts/${d.id}`} className="font-medium hover:text-primary">
                                                {d.name}
                                            </Link>
                                            <p className="text-xs text-muted-foreground">{d.category ?? 'All fees'}</p>
                                        </td>
                                        <td>
                                            {d.student ? (
                                                <StudentCell student={d.student} />
                                            ) : (
                                                <span className="text-sm">{d.class} (class)</span>
                                            )}
                                        </td>
                                        <td className="text-xs">
                                            {d.term ?? 'Whole year'} · {d.year}
                                        </td>
                                        <td className="text-right tabular-nums">{reductionLabel(d.type, d.value, currency)}</td>
                                        <td>
                                            <StatusBadge value={d.status} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={discounts.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
