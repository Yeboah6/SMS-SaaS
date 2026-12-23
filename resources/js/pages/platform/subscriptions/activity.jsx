import { Head, Link } from '@inertiajs/react';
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

export default function SubscriptionActivity({ events, filters, types }) {
    const f = useFilters('/platform/subscriptions/activity', filters);

    return (
        <>
            <Head title="Subscription activity" />
            <PageHeader
                title="Subscription activity"
                description="The append-only history of every subscription: trials, plan changes, payments recorded, renewals, grace periods and add-ons."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Subscriptions', href: '/platform/subscriptions' }, { title: 'Activity' }]}
            />

            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.q} onChange={f.set('q', 300)} placeholder="Search school" />
                    <FilterSelect label="Event" value={f.values.type} options={types} onChange={f.set('type')} />
                    <Input
                        type="date"
                        aria-label="From"
                        className="!w-auto"
                        value={f.values.from}
                        onChange={(e) => f.set('from')(e.target.value)}
                    />
                    <Input
                        type="date"
                        aria-label="To"
                        className="!w-auto"
                        value={f.values.to}
                        onChange={(e) => f.set('to')(e.target.value)}
                    />
                </div>

                {events.data.length === 0 ? (
                    <EmptyState title="No subscription activity" description="Events appear as subscriptions are created and change.">
                        <Button variant="outline" onClick={f.reset}>
                            Clear filters
                        </Button>
                    </EmptyState>
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>When</th>
                                    <th>School</th>
                                    <th>Event</th>
                                    <th>Status change</th>
                                    <th>By</th>
                                    <th>Details</th>
                                </tr>
                            </thead>
                            <tbody>
                                {events.data.map((event) => (
                                    <tr key={event.id}>
                                        <td className="whitespace-nowrap text-muted-foreground">{formatDate(event.at, true)}</td>
                                        <td>
                                            {event.subscription ? (
                                                <Link
                                                    href={`/platform/subscriptions/${event.subscription}`}
                                                    className="font-medium hover:text-primary"
                                                >
                                                    {event.school?.name ?? '—'}
                                                </Link>
                                            ) : (
                                                (event.school?.name ?? '—')
                                            )}
                                        </td>
                                        <td>{event.label}</td>
                                        <td>
                                            {event.toStatus ? (
                                                <span className="flex items-center gap-1">
                                                    {event.fromStatus && <StatusBadge value={event.fromStatus} />}
                                                    {event.fromStatus && '→'}
                                                    <StatusBadge value={event.toStatus} />
                                                </span>
                                            ) : (
                                                '—'
                                            )}
                                        </td>
                                        <td>{event.actor ?? 'System'}</td>
                                        <td className="text-[10px] text-muted-foreground">
                                            {Object.entries(event.data)
                                                .map(([key, value]) => `${titleCase(key)}: ${value}`)
                                                .join(' · ') || '—'}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={events.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
