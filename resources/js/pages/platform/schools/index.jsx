import { Head, Link } from '@inertiajs/react';
import { EntityCell } from '@/components/shared/entity-cell';
import { Plus } from 'lucide-react';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/hooks/use-filters';

import { formatDate, titleCase } from '@/utils/format';

const columns = [
    { label: 'School', sort: 'name' },
    { label: 'Code', sort: 'code' },
    { label: 'Subdomain' },
    { label: 'Contact' },
    { label: 'Onboarding' },
    { label: 'Plan' },
    { label: 'Registered', sort: 'created_at' },
    { label: 'Status', sort: 'status' },
];

export default function SchoolsIndex({ schools, filters, options, can }) {
    const f = useFilters('/platform/schools', filters);

    const sortBy = (key) => f.setMany({ sort: key, dir: f.values.sort === key && f.values.dir === 'asc' ? 'desc' : 'asc' });

    return (
        <>
            <Head title="Schools" />
            <PageHeader
                title="Schools"
                description="Every school registered on the platform."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Schools' }]}
                actions={
                    can.create && (
                        <Button asChild>
                            <Link href="/platform/schools/create">
                                <Plus />
                                Add school
                            </Link>
                        </Button>
                    )
                }
            />

            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.q} onChange={f.set('q', 300)} placeholder="Search name, code, subdomain or email" />
                    <FilterSelect label="Status" value={f.values.status} options={options.statuses} onChange={f.set('status')} />
                    <FilterSelect label="Type" value={f.values.type} options={options.types} onChange={f.set('type')} />
                    <FilterSelect
                        label="Onboarding"
                        value={f.values.onboarding}
                        options={options.onboarding}
                        onChange={f.set('onboarding')}
                    />
                    <FilterSelect
                        label="Subscription"
                        value={f.values.subscription}
                        options={options.subscriptions}
                        onChange={f.set('subscription')}
                    />
                    <Input
                        type="date"
                        aria-label="Registered from"
                        className="!w-auto"
                        value={f.values.from}
                        onChange={(e) => f.set('from')(e.target.value)}
                    />
                    <Input
                        type="date"
                        aria-label="Registered to"
                        className="!w-auto"
                        value={f.values.to}
                        onChange={(e) => f.set('to')(e.target.value)}
                    />
                </div>

                {schools.data.length === 0 ? (
                    <EmptyState title="No schools found" description="Try a different search or clear the filters.">
                        <Button variant="outline" onClick={f.reset}>
                            Clear filters
                        </Button>
                    </EmptyState>
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    {columns.map((column) => (
                                        <th key={column.label}>
                                            {column.sort ? (
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    className="!h-auto !p-0 font-normal text-muted-foreground"
                                                    onClick={() => sortBy(column.sort)}
                                                >
                                                    {column.label}
                                                    {f.values.sort === column.sort ? (f.values.dir === 'asc' ? ' ↑' : ' ↓') : ''}
                                                </Button>
                                            ) : (
                                                column.label
                                            )}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {schools.data.map((school) => (
                                    <tr key={school.publicId}>
                                        <td>
                                            <EntityCell
                                                name={school.name}
                                                subtitle={titleCase(school.type)}
                                                href={`/platform/schools/${school.publicId}`}
                                            />
                                        </td>
                                        <td>{school.code ?? '—'}</td>
                                        <td className="text-muted-foreground">{school.domain ?? '—'}</td>
                                        <td>
                                            <p>{school.email ?? '—'}</p>
                                            <p className="mt-1 text-[10px] text-muted-foreground">{school.phone ?? ''}</p>
                                        </td>
                                        <td>
                                            {school.onboarding ? (
                                                <>
                                                    <StatusBadge value={school.onboarding.status} />
                                                    <p className="mt-1 text-[10px] text-muted-foreground">
                                                        {school.onboarding.progress}% ·{' '}
                                                        {school.onboarding.source === 'platform' ? 'Platform' : 'Self-registered'}
                                                    </p>
                                                </>
                                            ) : (
                                                <span className="text-muted-foreground">—</span>
                                            )}
                                        </td>
                                        <td>
                                            <p>{school.plan ?? '—'}</p>
                                            {school.subscriptionStatus && (
                                                <p className="mt-1 text-[10px] text-muted-foreground">
                                                    {titleCase(school.subscriptionStatus)}
                                                </p>
                                            )}
                                        </td>
                                        <td className="text-muted-foreground">{formatDate(school.createdAt)}</td>
                                        <td>
                                            <StatusBadge value={school.status} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={schools.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
