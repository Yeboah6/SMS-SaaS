import { Head, Link } from '@inertiajs/react';
import { EntityCell } from '@/components/shared/entity-cell';
import { Download, FileUp, Plus } from 'lucide-react';
import { CapacityNote } from '@/components/people/capacity-note';

import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';

import { useFilters } from '@/hooks/use-filters';

export default function Students({ students, filters, options, capacity }) {
    const f = useFilters('/school/students', filters);
    const streams = options.classes.find((c) => c.value === f.values.class)?.streams ?? [];
    const exportUrl = (format) =>
        `/school/students/export?${new URLSearchParams({ ...Object.fromEntries(Object.entries(f.values).filter(([k, v]) => v !== '' && k !== 'page')), format })}`;

    return (
        <>
            <Head title="Students" />
            <PageHeader
                title="Students"
                description="Every student record of the school, with their current class. Search and filters run on the server."
                breadcrumbs={[{ title: 'People' }, { title: 'Students' }]}
                actions={
                    <>
                        <Can permission="students.import">
                            <Button variant="outline" asChild>
                                <Link href="/school/students/imports">
                                    <FileUp className="size-4" /> Import
                                </Link>
                            </Button>
                        </Can>
                        <Can permission="students.export">
                            <Button variant="outline" asChild>
                                <a href={exportUrl('csv')}>
                                    <Download className="size-4" /> CSV
                                </a>
                            </Button>
                            <Button variant="outline" asChild>
                                <a href={exportUrl('xlsx')}>
                                    <Download className="size-4" /> Excel
                                </a>
                            </Button>
                        </Can>
                        <Can permission="students.create">
                            <Button asChild>
                                <Link href="/school/students/create?admit=1">
                                    <Plus className="size-4" /> Add student
                                </Link>
                            </Button>
                        </Can>
                    </>
                }
            />
            <div className="mb-4">
                <CapacityNote capacity={capacity} />
            </div>
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox
                        value={f.values.search}
                        onChange={f.set('search', 300)}
                        placeholder="Search name, admission number or phone"
                    />
                    <FilterSelect label="All statuses" value={f.values.status} options={options.statuses} onChange={f.set('status')} />
                    <FilterSelect
                        label="All classes"
                        value={f.values.class}
                        options={options.classes}
                        onChange={(v) => f.setMany({ class: v, stream: '' })}
                    />
                    {streams.length > 0 && (
                        <FilterSelect label="All streams" value={f.values.stream} options={streams} onChange={f.set('stream')} />
                    )}
                    <FilterSelect label="Any gender" value={f.values.gender} options={options.genders} onChange={f.set('gender')} />
                    <FilterSelect label="Current enrolment" value={f.values.year} options={options.years} onChange={f.set('year')} />
                </div>
                {students.data.length === 0 ? (
                    <EmptyState title="No students found" description="Add a student, import a list, or clear the filters.">
                        <Button variant="outline" onClick={f.reset}>
                            Clear filters
                        </Button>
                    </EmptyState>
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    {['Admission no.', 'Name', 'Gender', 'Class', 'Status'].map((h) => (
                                        <th key={h}>{h}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {students.data.map((s) => (
                                    <tr key={s.id}>
                                        <td className="whitespace-nowrap font-mono text-xs">{s.admissionNumber}</td>
                                        <td>
                                            <EntityCell name={s.name} href={`/school/students/${s.id}`} />
                                        </td>
                                        <td>{s.gender}</td>
                                        <td>{s.class ? `${s.class}${s.stream ? ` ${s.stream}` : ''}` : '—'}</td>
                                        <td>
                                            <StatusBadge value={s.status} />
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
