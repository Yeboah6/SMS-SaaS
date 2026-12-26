import { Head, Link, router } from '@inertiajs/react';

import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

/** Bulk SMS sends of the school, newest first, with how many were accepted, failed or skipped. */
export default function BulkSmsIndex({ batches }) {
    return (
        <>
            <Head title="Bulk SMS" />
            <PageHeader
                title="Bulk SMS"
                description="Texts sent to a whole audience. Each send was previewed and confirmed before it was queued."
                breadcrumbs={[{ title: 'Communication' }, { title: 'SMS', href: '/school/sms' }, { title: 'Bulk SMS' }]}
                actions={
                    <Button asChild>
                        <Link href="/school/sms/bulk/create">New bulk SMS</Link>
                    </Button>
                }
            />
            <section className="panel !p-0">
                {batches.data.length === 0 ? (
                    <EmptyState title="No bulk SMS yet" description="Sends you confirm appear here with their progress." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Send</th>
                                    <th>Status</th>
                                    <th className="text-right">Numbers</th>
                                    <th className="text-right">Accepted</th>
                                    <th className="text-right">Failed / skipped</th>
                                    <th className="text-right">Credits (estimate)</th>
                                    <th>Confirmed</th>
                                </tr>
                            </thead>
                            <tbody>
                                {batches.data.map((b) => (
                                    <tr key={b.id}>
                                        <td>
                                            <Link href={`/school/sms/bulk/${b.id}`} className="font-medium text-primary hover:underline">
                                                {b.title}
                                            </Link>
                                            <p className="text-xs text-muted-foreground">
                                                {b.category}
                                                {b.createdBy ? ` · ${b.createdBy}` : ''}
                                            </p>
                                        </td>
                                        <td>
                                            <StatusBadge value={b.status} />
                                        </td>
                                        <td className="text-right tabular-nums">{b.recipients}</td>
                                        <td className="text-right tabular-nums">{b.submitted}</td>
                                        <td className="text-right tabular-nums">
                                            {b.failed} / {b.skipped}
                                        </td>
                                        <td className="text-right tabular-nums">{b.estimatedCredits}</td>
                                        <td className="text-xs">{formatDate(b.confirmedAt, true)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={batches.meta} onPage={(page) => router.get('/school/sms/bulk', { page }, { preserveScroll: true })} />
            </section>
        </>
    );
}
