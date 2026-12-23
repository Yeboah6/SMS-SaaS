import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';

import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { SearchBox } from '@/components/shared/search-box';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

export default function Subjects({ subjects, filters, options }) {
    const f = useFilters('/school/subjects', filters);

    return (
        <>
            <Head title="Subjects" />
            <PageHeader
                title="Subjects"
                description="The subjects taught in the school. Link them to classes from each class's page."
                breadcrumbs={[{ title: 'Academics' }, { title: 'Subjects' }]}
                actions={
                    <Can permission="subjects.create">
                        <Button asChild>
                            <Link href="/school/subjects/create">
                                <Plus className="size-4" /> Add subject
                            </Link>
                        </Button>
                    </Can>
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.search} onChange={f.set('search', 300)} placeholder="Search name or code" />
                    <FilterSelect
                        label="All categories"
                        value={f.values.category}
                        options={options.categories}
                        onChange={f.set('category')}
                    />
                    <FilterSelect label="All statuses" value={f.values.status} options={options.statuses} onChange={f.set('status')} />
                </div>
                {subjects.length === 0 ? (
                    <EmptyState title="No subjects found" description="Add the subjects the school teaches." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    {['Subject', 'Code', 'Category', 'Group', 'Classes', 'Status'].map((h) => (
                                        <th key={h}>{h}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {subjects.map((s) => (
                                    <tr key={s.id}>
                                        <td>
                                            <Link href={`/school/subjects/${s.id}`} className="font-medium hover:text-primary">
                                                {s.name}
                                            </Link>
                                        </td>
                                        <td className="font-mono text-xs">{s.code}</td>
                                        <td>{s.categoryLabel}</td>
                                        <td>{s.subjectGroup ?? '—'}</td>
                                        <td>{s.classes}</td>
                                        <td>
                                            <StatusBadge value={s.status} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>
        </>
    );
}
