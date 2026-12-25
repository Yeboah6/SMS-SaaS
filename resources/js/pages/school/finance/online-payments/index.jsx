import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';

import { Money, StudentCell } from '@/components/finance/shared';
import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';
import { formatDate } from '@/utils/format';

/** Every online checkout started, whatever happened to it: the reconciliation record for provider payments. */
export default function OnlinePayments({ checkouts, filters, statuses, available }) {
    const f = useFilters('/school/finance/online-payments', filters);

    return (
        <>
            <Head title="Online payments" />
            <PageHeader
                title="Online payments"
                description="Checkouts through the payment provider. A payment is recorded only after the provider confirms it."
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Payments', href: '/school/finance/payments' },
                    { title: 'Online' },
                ]}
                actions={
                    available && (
                        <Can permission="finance.payments.record">
                            <Button asChild>
                                <Link href="/school/finance/online-payments/create">
                                    <Plus className="size-4" /> New checkout
                                </Link>
                            </Button>
                        </Can>
                    )
                }
            />
            {!available && (
                <div className="panel mb-4 text-sm text-muted-foreground">
                    Online fee payment is not set up for this school. It needs a payment provider and a settlement account linked to the
                    school, so that the money goes to the school and not to the platform.
                </div>
            )}
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <FilterSelect label="All statuses" value={f.values.status} options={statuses} onChange={f.set('status')} />
                </div>
                {checkouts.data.length === 0 ? (
                    <EmptyState
                        title="No online payments"
                        description="Checkouts started for students appear here with what the provider reported."
                    />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Reference</th>
                                    <th>Student</th>
                                    <th>Provider</th>
                                    <th>Started</th>
                                    <th className="text-right">Amount</th>
                                    <th>Status</th>
                                    <th>Receipt</th>
                                </tr>
                            </thead>
                            <tbody>
                                {checkouts.data.map((c) => (
                                    <tr key={c.id}>
                                        <td>
                                            <Link
                                                href={`/school/finance/online-payments/${c.id}`}
                                                className="font-medium hover:text-primary"
                                            >
                                                {c.reference}
                                            </Link>
                                        </td>
                                        <td>
                                            <StudentCell student={c.student} />
                                        </td>
                                        <td>{c.provider}</td>
                                        <td className="text-xs">
                                            {formatDate(c.startedAt, true)}
                                            {c.startedBy && <p className="text-muted-foreground">{c.startedBy}</p>}
                                        </td>
                                        <td className="text-right">
                                            <Money value={c.amount} currency={c.currency} />
                                        </td>
                                        <td>
                                            <StatusBadge value={c.status} />
                                        </td>
                                        <td>
                                            {c.payment ? (
                                                <Link
                                                    href={`/school/finance/payments/${c.payment.id}`}
                                                    className="text-primary hover:underline"
                                                >
                                                    {c.payment.receipt}
                                                </Link>
                                            ) : (
                                                '—'
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={checkouts.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
