import { Head, router } from '@inertiajs/react';
import { useEffect } from 'react';

import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { StatCard } from '@/components/shared/stat-card';
import { StatusBadge } from '@/components/shared/status-badge';
import { formatDate } from '@/utils/format';

/**
 * One bulk send: its text, audience and progress. "Accepted" means the provider took the text; delivery is counted only
 * from the provider's reports. The page refreshes itself while the send is still being queued.
 */
export default function BulkSmsShow({ batch, counts, problems }) {
    const running = batch.status === 'queued' || batch.status === 'sending';

    useEffect(() => {
        if (!running) {
            return undefined;
        }
        const timer = setInterval(() => router.reload({ only: ['batch', 'counts', 'problems'] }), 10000);

        return () => clearInterval(timer);
    }, [running]);

    return (
        <>
            <Head title={batch.title} />
            <PageHeader
                title={batch.title}
                description={`${batch.category} · confirmed ${formatDate(batch.confirmedAt, true)}${batch.createdBy ? ` by ${batch.createdBy}` : ''}`}
                breadcrumbs={[{ title: 'Communication' }, { title: 'Bulk SMS', href: '/school/sms/bulk' }, { title: batch.title }]}
            />
            <div className="mb-4 flex items-center gap-2">
                <StatusBadge value={batch.status} />
                {running && <span className="text-xs text-muted-foreground">Being sent; this page updates every few seconds.</span>}
            </div>
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                <StatCard label="Numbers" value={batch.recipients} featured />
                <StatCard label="Accepted by the provider" value={counts.status.submitted} />
                <StatCard label="Reported delivered" value={counts.delivery.delivered} />
                <StatCard label="Failed" value={counts.status.failed} />
                <StatCard label="Credits used" value={counts.credits} hint={`Estimated ${batch.estimatedCredits}`} />
            </div>

            <div className="section-gap grid gap-4 lg:grid-cols-[1fr_320px]">
                <section className="panel">
                    <h2 className="panel-title">Text</h2>
                    <p className="mt-2 text-sm whitespace-pre-line">{batch.body}</p>
                    <p className="mt-3 text-xs text-muted-foreground">
                        {batch.segments} {batch.segments === 1 ? 'segment' : 'segments'} · {batch.encoding}
                    </p>
                </section>
                <section className="panel text-sm">
                    <h2 className="panel-title">Audience</h2>
                    <p className="mt-2">{batch.audiences.join(', ')}</p>
                    {batch.classes.length > 0 && <p className="mt-1 text-xs text-muted-foreground">Only: {batch.classes.join(', ')}</p>}
                    <p className="mt-3 text-xs text-muted-foreground">
                        Waiting: {counts.status.queued + counts.status.sending} · Skipped: {counts.status.skipped} · Awaiting a delivery
                        report: {counts.delivery.pending}
                    </p>
                </section>
            </div>

            <section className="panel section-gap !p-0">
                <h2 className="panel-title p-4">Failed and skipped numbers</h2>
                {problems.data.length === 0 ? (
                    <EmptyState title="None" description="Every number so far was accepted or is still waiting." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Recipient</th>
                                    <th>Status</th>
                                    <th>Reason</th>
                                    <th className="text-right">Credits returned</th>
                                </tr>
                            </thead>
                            <tbody>
                                {problems.data.map((m) => (
                                    <tr key={m.id}>
                                        <td>
                                            <p className="font-medium">{m.recipient ?? '—'}</p>
                                            <p className="font-mono text-xs text-muted-foreground">{m.phone}</p>
                                        </td>
                                        <td>
                                            <StatusBadge value={m.status} />
                                        </td>
                                        <td className="max-w-sm text-xs">{m.reason ?? '—'}</td>
                                        <td className="text-right tabular-nums">{m.refunded}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination
                    meta={problems.meta}
                    onPage={(page) => router.get(`/school/sms/bulk/${batch.id}`, { page }, { preserveScroll: true, preserveState: true })}
                />
            </section>
        </>
    );
}
