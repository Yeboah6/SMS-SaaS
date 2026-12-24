import { Head, Link } from '@inertiajs/react';
import { Plus, Tags } from 'lucide-react';

import { TermSelect } from '@/components/academics/term-select';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';
import { formatDate } from '@/utils/format';

export default function Examinations({ examinations, filters, years, statuses, can }) {
    const f = useFilters('/school/examinations', filters);

    return (
        <>
            <Head title="Examinations" />
            <PageHeader
                title="Examinations"
                description="Examinations by term: set up, schedule papers, enter marks, publish results and report cards."
                breadcrumbs={[{ title: 'Assessment' }, { title: 'Examinations' }]}
                actions={
                    can.manage && (
                        <>
                            <Button variant="outline" asChild>
                                <Link href="/school/examinations/types">
                                    <Tags className="size-4" /> Types
                                </Link>
                            </Button>
                            <Button asChild>
                                <Link href="/school/examinations/create">
                                    <Plus className="size-4" /> New examination
                                </Link>
                            </Button>
                        </>
                    )
                }
            />
            <section className="panel !p-0">
                <div className="flex flex-wrap items-center gap-2 border-b p-4">
                    <TermSelect
                        years={years}
                        value={f.values.term}
                        onChange={f.set('term')}
                        placeholder="All terms"
                        className="field !w-auto"
                    />
                    <FilterSelect label="All statuses" value={f.values.status} options={statuses} onChange={f.set('status')} />
                </div>
                {examinations.data.length === 0 ? (
                    <EmptyState
                        title="No examinations"
                        description={
                            can.manage
                                ? 'Create an examination to schedule papers and enter marks.'
                                : 'Examinations open for marks entry appear here.'
                        }
                    />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Examination</th>
                                    <th>Type</th>
                                    <th>Term</th>
                                    <th>Dates</th>
                                    <th>Papers submitted</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {examinations.data.map((e) => (
                                    <tr key={e.id}>
                                        <td>
                                            <Link href={`/school/examinations/${e.id}`} className="font-medium hover:text-primary">
                                                {e.name}
                                            </Link>
                                        </td>
                                        <td>{e.type}</td>
                                        <td>{e.term}</td>
                                        <td className="whitespace-nowrap">
                                            {formatDate(e.startsOn)} – {formatDate(e.endsOn)}
                                        </td>
                                        <td>
                                            {e.submitted} / {e.papers}
                                        </td>
                                        <td>
                                            <StatusBadge value={e.status} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={examinations.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
