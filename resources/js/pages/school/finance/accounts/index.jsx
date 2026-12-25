import { Head, Link } from '@inertiajs/react';

import { Money } from '@/components/finance/shared';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatusBadge } from '@/components/shared/status-badge';
import { useFilters } from '@/hooks/use-filters';

const BALANCES = [
    { value: 'owing', label: 'Owing' },
    { value: 'overdue', label: 'Overdue' },
    { value: 'clear', label: 'Nothing owed' },
];

export default function Accounts({ students, filters, options, currency }) {
    const f = useFilters('/school/finance/accounts', filters);

    return (
        <>
            <Head title="Student accounts" />
            <PageHeader
                title="Student accounts"
                description="What each student owes. An account keeps its full history when the student changes class, transfers or leaves."
                breadcrumbs={[{ title: 'School finance', href: '/school/finance' }, { title: 'Student accounts' }]}
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.search} onChange={f.set('search', 300)} placeholder="Name or admission number" />
                    <FilterSelect label="All classes" value={f.values.class} options={options.classes} onChange={f.set('class')} />
                    <FilterSelect
                        label="Any student status"
                        value={f.values.status}
                        options={options.statuses}
                        onChange={f.set('status')}
                    />
                    <FilterSelect label="Any balance" value={f.values.balance} options={BALANCES} onChange={f.set('balance')} />
                </div>
                {students.data.length === 0 ? (
                    <EmptyState title="No students found" description="Try a different search or filter." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Student</th>
                                    <th>Class</th>
                                    <th>Status</th>
                                    <th className="text-right">Owed</th>
                                    <th className="text-right">Overdue</th>
                                </tr>
                            </thead>
                            <tbody>
                                {students.data.map((s) => (
                                    <tr key={s.id}>
                                        <td>
                                            <Link href={`/school/finance/accounts/${s.id}`} className="font-medium hover:text-primary">
                                                {s.name}
                                            </Link>
                                            <p className="text-xs text-muted-foreground">{s.admissionNumber}</p>
                                        </td>
                                        <td className="text-xs">{s.class ?? '—'}</td>
                                        <td>
                                            <StatusBadge value={s.status} />
                                        </td>
                                        <td className="text-right">
                                            <Money value={s.balance} currency={currency} />
                                        </td>
                                        <td className={`text-right ${s.overdue !== '0.00' ? 'text-destructive' : ''}`}>
                                            <Money value={s.overdue} currency={currency} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={students.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
