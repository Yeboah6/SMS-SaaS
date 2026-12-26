import { Head } from '@inertiajs/react';

import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatCard } from '@/components/shared/stat-card';
import { StatusBadge } from '@/components/shared/status-badge';
import { useFilters } from '@/hooks/use-filters';
import { formatDate } from '@/utils/format';

/** The delivery log: every in-app notice and email per person, with what happened to it. */
export default function Deliveries({ deliveries, counts, filters, statuses, channels }) {
    const f = useFilters('/school/communication/deliveries', filters);

    return (
        <>
            <Head title="Delivery log" />
            <PageHeader
                title="Delivery log"
                description="Each message per person and channel. An email is sent only when the mail server accepted it; failures show the reason."
                breadcrumbs={[{ title: 'Communication' }, { title: 'Delivery log' }]}
            />
            <div className="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard label="Sent (30 days)" value={counts.sent} featured />
                <StatCard label="Waiting in the queue" value={counts.queued} />
                <StatCard label="Failed" value={counts.failed} />
                <StatCard label="Skipped" value={counts.skipped} />
            </div>
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.search} onChange={f.set('search', 300)} placeholder="Search subjects" />
                    <FilterSelect label="All channels" value={f.values.channel} options={channels} onChange={f.set('channel')} />
                    <FilterSelect label="All statuses" value={f.values.status} options={statuses} onChange={f.set('status')} />
                </div>
                {deliveries.data.length === 0 ? (
                    <EmptyState title="Nothing sent yet" description="Announcements, alerts and reminders appear here as they are sent." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Message</th>
                                    <th>Recipient</th>
                                    <th>Channel</th>
                                    <th>Status</th>
                                    <th>When</th>
                                </tr>
                            </thead>
                            <tbody>
                                {deliveries.data.map((d) => (
                                    <tr key={d.id}>
                                        <td>
                                            <p className="max-w-sm truncate font-medium">{d.subject}</p>
                                            <p className="text-xs text-muted-foreground">{d.category}</p>
                                        </td>
                                        <td>
                                            {d.recipient ?? '—'}
                                            {d.email && <p className="text-xs text-muted-foreground">{d.email}</p>}
                                        </td>
                                        <td>{d.channelLabel}</td>
                                        <td>
                                            <StatusBadge value={d.status} />
                                            {d.error && <p className="mt-1 max-w-xs text-xs text-destructive">{d.error}</p>}
                                            {d.attempts > 1 && <p className="text-xs text-muted-foreground">{d.attempts} attempts</p>}
                                        </td>
                                        <td className="text-xs">{formatDate(d.sentAt ?? d.failedAt ?? d.queuedAt, true)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={deliveries.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
