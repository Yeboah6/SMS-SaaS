import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';

import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatusBadge } from '@/components/shared/status-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';
import { formatDate } from '@/utils/format';

/** Announcements written at the school: drafts, scheduled, published and archived. */
export default function AnnouncementsIndex({ announcements, filters, statuses, canCreate }) {
    const f = useFilters('/school/communication/announcements', filters);

    return (
        <>
            <Head title="Send announcements" />
            <PageHeader
                title="Send announcements"
                description="Write, schedule and publish announcements to staff, teachers, parents and students."
                breadcrumbs={[{ title: 'Communication' }, { title: 'Announcements' }]}
                actions={
                    canCreate && (
                        <Button asChild>
                            <Link href="/school/communication/announcements/create">
                                <Plus className="size-4" /> New announcement
                            </Link>
                        </Button>
                    )
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.search} onChange={f.set('search', 300)} placeholder="Search titles" />
                    <FilterSelect label="All statuses" value={f.values.status} options={statuses} onChange={f.set('status')} />
                </div>
                {announcements.data.length === 0 ? (
                    <EmptyState title="No announcements" description="Announcements you write appear here, starting as drafts." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Announcement</th>
                                    <th>Audience</th>
                                    <th>Status</th>
                                    <th>Date</th>
                                    <th className="text-right">Recipients</th>
                                </tr>
                            </thead>
                            <tbody>
                                {announcements.data.map((a) => (
                                    <tr key={a.id}>
                                        <td>
                                            <Link
                                                href={`/school/communication/announcements/${a.id}`}
                                                className="font-medium hover:text-primary"
                                            >
                                                {a.title}
                                            </Link>
                                            <p className="flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground">
                                                {a.categoryLabel}
                                                {a.important && <Badge variant="danger">Important</Badge>}
                                                {a.sendEmail && <Badge variant="muted">Email</Badge>}
                                            </p>
                                        </td>
                                        <td className="text-xs">{a.audienceLabel}</td>
                                        <td>
                                            <StatusBadge value={a.status} />
                                        </td>
                                        <td className="text-xs">
                                            {a.status === 'scheduled'
                                                ? `For ${formatDate(a.publishAt, true)}`
                                                : a.publishedAt
                                                  ? formatDate(a.publishedAt, true)
                                                  : `Created ${formatDate(a.createdAt)}`}
                                            {a.createdBy && <p className="text-muted-foreground">{a.createdBy}</p>}
                                        </td>
                                        <td className="text-right tabular-nums">
                                            {a.status === 'published' || a.status === 'archived' ? a.recipients : '—'}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={announcements.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
