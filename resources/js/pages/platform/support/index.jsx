import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

import { formatDate, titleCase } from '@/utils/format';

export default function SupportIndex({ tickets, filters, options, assignees, can }) {
    const f = useFilters('/platform/support', filters);

    return (
        <>
            <Head title="Support" />
            <PageHeader
                title="Support"
                description="Support tickets raised for schools."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Support' }]}
                actions={
                    can.create && (
                        <Button asChild>
                            <Link href="/platform/support/create">
                                <Plus />
                                New ticket
                            </Link>
                        </Button>
                    )
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.q} onChange={f.set('q', 300)} placeholder="Search reference or subject" />
                    <FilterSelect label="Status" value={f.values.status} options={options.statuses} onChange={f.set('status')} />
                    <FilterSelect label="Priority" value={f.values.priority} options={options.priorities} onChange={f.set('priority')} />
                    <FilterSelect label="Category" value={f.values.category} options={options.categories} onChange={f.set('category')} />
                    <FilterSelect
                        label="Assignee"
                        value={f.values.assignee}
                        options={[
                            { value: 'unassigned', label: 'Unassigned' },
                            ...assignees.map((a) => ({ value: String(a.id), label: a.name })),
                        ]}
                        onChange={f.set('assignee')}
                    />
                </div>
                {tickets.data.length === 0 ? (
                    <EmptyState title="No tickets found" description="Create a ticket or change the filters." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    {['Reference', 'Subject', 'School', 'Category', 'Priority', 'Status', 'Assigned to', 'Created'].map(
                                        (h) => (
                                            <th key={h}>{h}</th>
                                        ),
                                    )}
                                </tr>
                            </thead>
                            <tbody>
                                {tickets.data.map((ticket) => (
                                    <tr key={ticket.publicId}>
                                        <td>
                                            <Link href={`/platform/support/${ticket.publicId}`} className="font-medium text-primary">
                                                {ticket.reference}
                                            </Link>
                                        </td>
                                        <td className="max-w-64 truncate">{ticket.subject}</td>
                                        <td>{ticket.school?.name ?? '—'}</td>
                                        <td>{titleCase(ticket.category)}</td>
                                        <td>
                                            <StatusBadge value={ticket.priority} />
                                        </td>
                                        <td>
                                            <StatusBadge value={ticket.status} />
                                        </td>
                                        <td>{ticket.assignee?.name ?? <span className="text-muted-foreground">Unassigned</span>}</td>
                                        <td className="text-muted-foreground">{formatDate(ticket.createdAt)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={tickets.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
