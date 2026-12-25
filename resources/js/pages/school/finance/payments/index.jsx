import { Head, Link } from '@inertiajs/react';
import { Globe, Plus } from 'lucide-react';

import { Money, StudentCell } from '@/components/finance/shared';
import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/hooks/use-filters';
import { formatDate } from '@/utils/format';

export default function Payments({ payments, filters, options }) {
    const f = useFilters('/school/finance/payments', filters);

    return (
        <>
            <Head title="Payments" />
            <PageHeader
                title="Payments"
                description="Every payment received, with its receipt. Payments are never edited or deleted: mistakes are reversed and refunds recorded."
                breadcrumbs={[{ title: 'School finance', href: '/school/finance' }, { title: 'Payments' }]}
                actions={
                    <>
                        <Button asChild variant="outline">
                            <Link href="/school/finance/online-payments">
                                <Globe className="size-4" /> Online payments
                            </Link>
                        </Button>
                        <Can permission="finance.payments.record">
                            <Button asChild>
                                <Link href="/school/finance/payments/create">
                                    <Plus className="size-4" /> Record payment
                                </Link>
                            </Button>
                        </Can>
                    </>
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.search} onChange={f.set('search', 300)} placeholder="Receipt, reference or student" />
                    <FilterSelect label="All statuses" value={f.values.status} options={options.statuses} onChange={f.set('status')} />
                    <FilterSelect label="All methods" value={f.values.method} options={options.methods} onChange={f.set('method')} />
                    <FilterSelect label="All sources" value={f.values.source} options={options.sources} onChange={f.set('source')} />
                    <FilterSelect label="Any refunds" value={f.values.refund} options={options.refunds} onChange={f.set('refund')} />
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
                {payments.data.length === 0 ? (
                    <EmptyState
                        title="No payments found"
                        description="Payments recorded at the counter, confirmed online or taken with a sale appear here."
                    />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Receipt</th>
                                    <th>Student</th>
                                    <th>Date</th>
                                    <th>Method</th>
                                    <th className="text-right">Amount</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {payments.data.map((p) => (
                                    <tr key={p.id}>
                                        <td>
                                            <Link href={`/school/finance/payments/${p.id}`} className="font-medium hover:text-primary">
                                                {p.receipt}
                                            </Link>
                                            <p className="text-xs text-muted-foreground">{p.sourceLabel}</p>
                                        </td>
                                        <td>
                                            <StudentCell student={p.student} />
                                        </td>
                                        <td className="text-xs">{formatDate(p.date)}</td>
                                        <td className="text-xs">
                                            {p.method}
                                            {p.reference && <p className="font-mono text-muted-foreground">{p.reference}</p>}
                                        </td>
                                        <td className="text-right">
                                            <Money value={p.amount} currency={p.currency} />
                                        </td>
                                        <td>
                                            <StatusBadge value={p.status} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={payments.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
