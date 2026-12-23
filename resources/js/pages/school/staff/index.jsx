import { Head, Link } from '@inertiajs/react';
import { EntityCell } from '@/components/shared/entity-cell';
import { Plus } from 'lucide-react';

import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

export default function StaffIndex({ category, staff, filters, options }) {
    const f = useFilters(category.base, filters);
    const teaching = category.value === 'teaching';

    return (
        <>
            <Head title={category.plural} />
            <PageHeader
                title={category.plural}
                description={
                    teaching
                        ? 'Teaching staff and their internal school identities. Identities are identifiers, not email inboxes.'
                        : 'Non-teaching staff of the school.'
                }
                breadcrumbs={[{ title: 'People' }, { title: category.plural }]}
                actions={
                    <Can permission={`${category.permission}.create`}>
                        <Button asChild>
                            <Link href={`${category.base}/create`}>
                                <Plus className="size-4" /> Add {category.singular}
                            </Link>
                        </Button>
                    </Can>
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox
                        value={f.values.search}
                        onChange={f.set('search', 300)}
                        placeholder="Search name, staff ID, identity or phone"
                    />
                    <FilterSelect label="All statuses" value={f.values.status} options={options.statuses} onChange={f.set('status')} />
                    {options.departments.length > 0 && (
                        <FilterSelect
                            label="All departments"
                            value={f.values.department}
                            options={options.departments.map((d) => ({ value: d, label: d }))}
                            onChange={f.set('department')}
                        />
                    )}
                </div>
                {staff.data.length === 0 ? (
                    <EmptyState title={`No ${category.plural.toLowerCase()} found`} description="Add a record or clear the filters." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    {['Staff ID', 'Name', teaching ? 'Internal identity' : 'Job title', 'Phone', 'Account', 'Status'].map(
                                        (h) => (
                                            <th key={h}>{h}</th>
                                        ),
                                    )}
                                </tr>
                            </thead>
                            <tbody>
                                {staff.data.map((s) => (
                                    <tr key={s.id}>
                                        <td className="font-mono text-xs">{s.staffNumber}</td>
                                        <td>
                                            <EntityCell
                                                name={s.name}
                                                subtitle={teaching ? s.jobTitle : undefined}
                                                href={`${category.base}/${s.id}`}
                                            />
                                        </td>
                                        <td className={teaching ? 'font-mono text-xs' : undefined}>
                                            {(teaching ? s.identity : s.jobTitle) ?? '—'}
                                        </td>
                                        <td>{s.phone ?? '—'}</td>
                                        <td>{s.hasAccount ? 'Yes' : 'No'}</td>
                                        <td>
                                            <StatusBadge value={s.employmentStatus} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={staff.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
