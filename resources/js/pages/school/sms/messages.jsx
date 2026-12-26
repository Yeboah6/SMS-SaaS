import { Head } from '@inertiajs/react';

import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatusBadge } from '@/components/shared/status-badge';
import { useFilters } from '@/hooks/use-filters';
import { formatDate } from '@/utils/format';

/**
 * Every text the school sent, one row per number. "Accepted by provider" is not delivery: delivery is shown only when
 * the provider reported it. The text itself is shown to people who may send SMS.
 */
export default function SmsMessages({ messages, filters, statuses, deliveryStatuses, categories, withContent }) {
    const f = useFilters('/school/sms/messages', filters);

    return (
        <>
            <Head title="SMS log" />
            <PageHeader
                title="SMS log"
                description="Each text per number: status at the provider, the delivery report when one arrived, and the credits charged."
                breadcrumbs={[{ title: 'Communication' }, { title: 'SMS', href: '/school/sms' }, { title: 'Log' }]}
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.search} onChange={f.set('search', 300)} placeholder="Search recipient names" />
                    <FilterSelect label="All categories" value={f.values.category} options={categories} onChange={f.set('category')} />
                    <FilterSelect label="All statuses" value={f.values.status} options={statuses} onChange={f.set('status')} />
                    <FilterSelect
                        label="All delivery reports"
                        value={f.values.delivery}
                        options={deliveryStatuses}
                        onChange={f.set('delivery')}
                    />
                </div>
                {messages.data.length === 0 ? (
                    <EmptyState title="No texts yet" description="Texts sent by the school appear here." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Recipient</th>
                                    <th>Message</th>
                                    <th>Status</th>
                                    <th>Delivery report</th>
                                    <th className="text-right">Credits</th>
                                    <th>When</th>
                                </tr>
                            </thead>
                            <tbody>
                                {messages.data.map((m) => (
                                    <tr key={m.id}>
                                        <td>
                                            <p className="font-medium">{m.recipient ?? '—'}</p>
                                            <p className="text-xs text-muted-foreground">
                                                {m.recipientType} · <span className="font-mono">{m.phone}</span>
                                            </p>
                                        </td>
                                        <td>
                                            <p className="text-xs text-muted-foreground">
                                                {m.category} · {m.segments} {m.segments === 1 ? 'segment' : 'segments'} ({m.encoding})
                                            </p>
                                            {withContent && m.body && <p className="mt-1 max-w-md text-xs whitespace-pre-line">{m.body}</p>}
                                        </td>
                                        <td>
                                            <StatusBadge value={m.status} />
                                            <p className="mt-1 text-xs text-muted-foreground">{m.statusLabel}</p>
                                            {m.reason && <p className="mt-1 max-w-xs text-xs text-destructive">{m.reason}</p>}
                                            {m.attempts > 1 && <p className="text-xs text-muted-foreground">{m.attempts} attempts</p>}
                                        </td>
                                        <td>
                                            {m.provider && <p className="text-xs text-muted-foreground">{m.provider}</p>}
                                            {m.deliveryStatus ? (
                                                <>
                                                    <StatusBadge value={m.deliveryStatus} />
                                                    <p className="mt-1 text-xs text-muted-foreground">{m.deliveryLabel}</p>
                                                </>
                                            ) : (
                                                '—'
                                            )}
                                        </td>
                                        <td className="text-right text-xs tabular-nums">
                                            {m.charged - m.refunded}
                                            {m.refunded > 0 && <p className="text-muted-foreground">{m.refunded} returned</p>}
                                        </td>
                                        <td className="text-xs">
                                            {formatDate(m.deliveredAt ?? m.submittedAt ?? m.failedAt ?? m.queuedAt, true)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={messages.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
