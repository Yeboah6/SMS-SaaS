import { Head, Link } from '@inertiajs/react';
import { FileUp, Plus } from 'lucide-react';
import { CapacityNote } from '@/components/people/capacity-note';

import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

import { formatDate } from '@/utils/format';

export default function Admissions({ applicants, recent, filters, capacity }) {
    const f = useFilters('/school/admissions', filters);

    return (
        <>
            <Head title="Admissions" />
            <PageHeader
                title="Admissions"
                description="Applicants waiting to be admitted and the latest enrolments. Admitting a student enrols them in a class and uses one of the school's permitted places."
                breadcrumbs={[{ title: 'People' }, { title: 'Admissions' }]}
                actions={
                    <>
                        <Can permission="students.import">
                            <Button variant="outline" asChild>
                                <Link href="/school/students/imports">
                                    <FileUp className="size-4" /> Import students
                                </Link>
                            </Button>
                        </Can>
                        <Can permission="students.create">
                            <Button asChild>
                                <Link href="/school/students/create?admit=1">
                                    <Plus className="size-4" /> New admission
                                </Link>
                            </Button>
                        </Can>
                    </>
                }
            />
            <div className="mb-4">
                <CapacityNote capacity={capacity} />
            </div>
            <div className="grid gap-4 lg:grid-cols-[2fr_1fr]">
                <section className="panel !p-0">
                    <div className="table-toolbar flex items-center justify-between gap-2 border-b p-4">
                        <h2 className="panel-title">Applicants</h2>
                        <SearchBox value={f.values.search} onChange={f.set('search', 300)} placeholder="Search applicants" />
                    </div>
                    {applicants.data.length === 0 ? (
                        <EmptyState title="No applicants" description="Applicants are students recorded but not yet admitted." />
                    ) : (
                        <div className="table-wrap">
                            <table className="data-table">
                                <thead>
                                    <tr>
                                        {['Admission no.', 'Name', 'Gender', 'Recorded'].map((h) => (
                                            <th key={h}>{h}</th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody>
                                    {applicants.data.map((s) => (
                                        <tr key={s.id}>
                                            <td className="font-mono text-xs">{s.admissionNumber}</td>
                                            <td>
                                                <Link href={`/school/students/${s.id}`} className="font-medium hover:text-primary">
                                                    {s.name}
                                                </Link>
                                            </td>
                                            <td>{s.gender}</td>
                                            <td className="text-muted-foreground">{s.createdAt ? formatDate(s.createdAt) : '—'}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    <Pagination meta={applicants.meta} onPage={f.goToPage} />
                </section>
                <section className="panel space-y-3">
                    <h2 className="panel-title">Latest enrolments</h2>
                    {recent.length === 0 ? (
                        <p className="text-xs text-muted-foreground">No enrolments yet.</p>
                    ) : (
                        <ul className="divide-y">
                            {recent.map((e) => (
                                <li key={e.id} className="flex items-center justify-between gap-2 py-2 text-sm">
                                    <div className="min-w-0">
                                        {e.studentId ? (
                                            <Link href={`/school/students/${e.studentId}`} className="font-medium hover:text-primary">
                                                {e.student}
                                            </Link>
                                        ) : (
                                            e.student
                                        )}
                                        <p className="text-xs text-muted-foreground">
                                            {e.class} · {e.year} · {e.enrolledOn ? formatDate(e.enrolledOn) : ''}
                                        </p>
                                    </div>
                                    <StatusBadge value={e.status} />
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </>
    );
}
