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
import { useFilters } from '@/hooks/use-filters';

import { formatDate } from '@/utils/format';

export default function PlatformUsersIndex({ users, filters, options, can }) {
    const f = useFilters('/platform/users', filters);

    return (
        <>
            <Head title="Platform users" />
            <PageHeader
                title="Platform users"
                description="KEKStudios administrators who can sign in to this console."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Platform users' }]}
                actions={
                    can.create && (
                        <Button asChild>
                            <Link href="/platform/users/create">
                                <Plus />
                                Add administrator
                            </Link>
                        </Button>
                    )
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.q} onChange={f.set('q', 300)} placeholder="Search by name or email" />
                    <FilterSelect
                        label="Role"
                        value={f.values.role}
                        options={options.roles.map((r) => ({ value: r, label: r }))}
                        onChange={f.set('role')}
                    />
                    <FilterSelect label="Status" value={f.values.status} options={options.statuses} onChange={f.set('status')} />
                </div>
                {users.data.length === 0 ? (
                    <EmptyState title="No platform users found" description="Try a different search or clear the filters.">
                        <Button variant="outline" onClick={f.reset}>
                            Clear filters
                        </Button>
                    </EmptyState>
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    {['User', 'Role', 'Status', 'Last login', 'Created'].map((h) => (
                                        <th key={h}>{h}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {users.data.map((user) => (
                                    <tr key={user.id}>
                                        <td>
                                            <EntityCell name={user.name} subtitle={user.email} href={`/platform/users/${user.id}`} />
                                        </td>
                                        <td>{user.roles.join(', ') || '—'}</td>
                                        <td>
                                            <StatusBadge value={user.status} />
                                        </td>
                                        <td className="text-muted-foreground">{formatDate(user.lastLoginAt, true)}</td>
                                        <td className="text-muted-foreground">{formatDate(user.createdAt)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={users.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
