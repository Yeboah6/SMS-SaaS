import { Head, Link } from '@inertiajs/react';
import { EntityCell } from '@/components/shared/entity-cell';
import { Plus } from 'lucide-react';

import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

export default function Parents({ guardians, filters }) {
    const f = useFilters('/school/parents', filters);

    return (
        <>
            <Head title="Parents and guardians" />
            <PageHeader
                title="Parents and guardians"
                description="Contact records of parents and guardians. One parent can be linked to several students; no account is created for them."
                breadcrumbs={[{ title: 'People' }, { title: 'Parents/Guardians' }]}
                actions={
                    <Can permission="parents.create">
                        <Button asChild>
                            <Link href="/school/parents/create">
                                <Plus className="size-4" /> Add parent
                            </Link>
                        </Button>
                    </Can>
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.search} onChange={f.set('search', 300)} placeholder="Search name, phone or email" />
                </div>
                {guardians.data.length === 0 ? (
                    <EmptyState title="No parents found" description="Parents are added here or from a student's record." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    {['Name', 'Phone', 'Email', 'Occupation', 'Students'].map((h) => (
                                        <th key={h}>{h}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {guardians.data.map((g) => (
                                    <tr key={g.id}>
                                        <td>
                                            <EntityCell name={g.name} href={`/school/parents/${g.id}`} />
                                        </td>
                                        <td>{g.phone ?? '—'}</td>
                                        <td>{g.email ?? '—'}</td>
                                        <td>{g.occupation ?? '—'}</td>
                                        <td>{g.students ?? 0}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={guardians.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
