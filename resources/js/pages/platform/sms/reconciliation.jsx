import { Head } from '@inertiajs/react';

import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { StatCard } from '@/components/shared/stat-card';
import { StatusBadge } from '@/components/shared/status-badge';
import { useFilters } from '@/hooks/use-filters';
import { formatDate } from '@/utils/format';

function MessageTable({ rows, empty }) {
    if (rows.length === 0) {
        return <EmptyState title="Nothing here" description={empty} />;
    }

    return (
        <div className="table-wrap">
            <table className="data-table">
                <thead>
                    <tr>
                        <th>School</th>
                        <th>Category</th>
                        <th>Status</th>
                        <th className="text-right">Charged / returned</th>
                        <th>Reason</th>
                        <th>Last change</th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((m) => (
                        <tr key={m.id}>
                            <td>{m.school ?? '—'}</td>
                            <td className="text-xs">{m.category}</td>
                            <td>
                                <StatusBadge value={m.status} />
                                {m.attempts > 1 && <p className="text-xs text-muted-foreground">{m.attempts} attempts</p>}
                            </td>
                            <td className="text-right tabular-nums">
                                {m.charged} / {m.refunded}
                            </td>
                            <td className="max-w-xs text-xs">{m.reason ?? '—'}</td>
                            <td className="text-xs">{formatDate(m.updatedAt, true)}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

/**
 * What needs attention: texts that did not move on, reports that matched nothing or failed the signature check, and
 * wallets whose balance differs from their ledger. sms:process (every ten minutes) retries or closes stuck texts.
 */
export default function SmsReconciliation({ stuck, awaitingReports, failed, events, wallets, counts, filters, windowHours }) {
    const f = useFilters('/platform/sms/reconciliation', filters);

    return (
        <>
            <Head title="SMS reconciliation" />
            <PageHeader
                title="SMS reconciliation"
                description="Stuck texts, delivery reports that could not be applied, and wallet checks."
                breadcrumbs={[{ title: 'Platform' }, { title: 'SMS', href: '/platform/sms' }, { title: 'Reconciliation' }]}
            />
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                <StatCard label="Stuck texts" value={stuck.length} featured />
                <StatCard label={`No report after ${windowHours} h`} value={awaitingReports} />
                <StatCard label="Unmatched reports" value={counts.unmatched} />
                <StatCard label="Rejected reports" value={counts.rejected} />
                <StatCard label="Wallets out of balance" value={wallets.length} />
            </div>

            <section className="panel section-gap !p-0">
                <h2 className="panel-title p-4">Wallets that differ from their ledger</h2>
                {wallets.length === 0 ? (
                    <EmptyState title="All wallets match" description="Every cached balance equals the sum of its ledger." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>School</th>
                                    <th className="text-right">Balance / ledger</th>
                                    <th className="text-right">Included balance / ledger</th>
                                </tr>
                            </thead>
                            <tbody>
                                {wallets.map((w) => (
                                    <tr key={w.school_id}>
                                        <td>{w.school ?? w.school_id}</td>
                                        <td className="text-right tabular-nums text-destructive">
                                            {w.balance} / {w.ledger}
                                        </td>
                                        <td className="text-right tabular-nums">
                                            {w.includedBalance} / {w.includedLedger}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>

            <section className="panel section-gap !p-0">
                <h2 className="panel-title p-4">Stuck texts</h2>
                <MessageTable rows={stuck} empty="No text has been waiting too long." />
            </section>

            <section className="panel section-gap !p-0">
                <h2 className="panel-title p-4">Failed in the last 7 days</h2>
                <MessageTable rows={failed} empty="No text failed in the last 7 days." />
            </section>

            <section className="panel section-gap !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <h2 className="panel-title mr-auto">Delivery reports not applied</h2>
                    <FilterSelect
                        label="Unmatched and rejected"
                        value={f.values.event}
                        options={[
                            { value: 'unmatched', label: 'Unmatched' },
                            { value: 'rejected', label: 'Rejected' },
                        ]}
                        onChange={f.set('event')}
                    />
                </div>
                {events.data.length === 0 ? (
                    <EmptyState title="None" description="Every delivery report received so far matched a text." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Received</th>
                                    <th>Status</th>
                                    <th>Provider message</th>
                                    <th>Reported</th>
                                    <th>Reason</th>
                                    <th>From</th>
                                </tr>
                            </thead>
                            <tbody>
                                {events.data.map((e) => (
                                    <tr key={e.id}>
                                        <td className="text-xs">{formatDate(e.receivedAt, true)}</td>
                                        <td>
                                            <StatusBadge value={e.status} />
                                            {!e.signatureValid && <p className="text-xs text-destructive">Signature not valid</p>}
                                        </td>
                                        <td className="font-mono text-[11px]">{e.providerMessageId ?? '—'}</td>
                                        <td className="text-xs">{e.reportedStatus ?? '—'}</td>
                                        <td className="max-w-xs text-xs">{e.error ?? '—'}</td>
                                        <td className="font-mono text-[11px] text-muted-foreground">
                                            {e.provider} · {e.ip ?? '—'}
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
