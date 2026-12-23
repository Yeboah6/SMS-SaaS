import { Head, Link } from '@inertiajs/react';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatCard } from '@/components/shared/stat-card';
import { StatusBadge } from '@/components/shared/status-badge';

import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

import { formatDate, formatMoney, titleCase } from '@/utils/format';

const columns = [
    { label: 'School' },
    { label: 'Plan' },
    { label: 'Billing' },
    { label: 'Price' },
    { label: 'Trial ends', sort: 'trial_ends_at' },
    { label: 'Period ends', sort: 'current_period_end' },
    { label: 'Status', sort: 'status' },
];

/** The date that matters most for a subscription in this state. */
function keyDate(subscription) {
    if (subscription.status === 'grace_period') return `Grace ends ${formatDate(subscription.graceEndsAt)}`;
    if (subscription.cancelAtPeriodEnd) return `Ends ${formatDate(subscription.currentPeriodEnd)}`;

    return formatDate(subscription.currentPeriodEnd);
}

export default function SubscriptionsIndex({ subscriptions, counts, filters, options }) {
    const f = useFilters('/platform/subscriptions', filters);
    const sortBy = (key) => f.setMany({ sort: key, dir: f.values.sort === key && f.values.dir === 'asc' ? 'desc' : 'asc' });

    return (
        <>
            <Head title="Subscriptions" />
            <PageHeader
                title="Subscriptions"
                description="Every school's plan, billing frequency and subscription state."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Subscriptions' }]}
                actions={
                    <Button asChild variant="outline">
                        <Link href="/platform/subscriptions/activity">Subscription activity</Link>
                    </Button>
                }
            />

            <div className="overview-kpis mb-6">
                <StatCard label="Active" value={counts.active ?? 0} featured />
                <StatCard label="On trial" value={counts.trial ?? 0} />
                <StatCard label="Awaiting payment" value={counts.pending_payment ?? 0} />
                <StatCard label="Past due" value={counts.past_due ?? 0} />
                <StatCard label="In grace period" value={counts.grace_period ?? 0} />
                <StatCard
                    label="Expired"
                    value={counts.expired ?? 0}
                    hint={`${counts.cancelled ?? 0} cancelled · ${counts.suspended ?? 0} suspended`}
                />
            </div>

            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.q} onChange={f.set('q', 300)} placeholder="Search school or reference" />
                    <FilterSelect label="Status" value={f.values.status} options={options.statuses} onChange={f.set('status')} />
                    <FilterSelect label="Plan" value={f.values.plan} options={options.plans} onChange={f.set('plan')} />
                    <FilterSelect label="Billing" value={f.values.frequency} options={options.frequencies} onChange={f.set('frequency')} />
                </div>

                {subscriptions.data.length === 0 ? (
                    <EmptyState
                        title="No subscriptions found"
                        description="Subscriptions appear once a school starts a trial or chooses a plan."
                    >
                        <Button variant="outline" onClick={f.reset}>
                            Clear filters
                        </Button>
                    </EmptyState>
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    {columns.map((column) => (
                                        <th key={column.label}>
                                            {column.sort ? (
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    className="!h-auto !p-0 font-normal text-muted-foreground"
                                                    onClick={() => sortBy(column.sort)}
                                                >
                                                    {column.label}
                                                    {f.values.sort === column.sort ? (f.values.dir === 'asc' ? ' ↑' : ' ↓') : ''}
                                                </Button>
                                            ) : (
                                                column.label
                                            )}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {subscriptions.data.map((subscription) => (
                                    <tr key={subscription.publicId}>
                                        <td>
                                            <Link
                                                href={`/platform/subscriptions/${subscription.publicId}`}
                                                className="font-medium hover:text-primary"
                                            >
                                                {subscription.school.name}
                                            </Link>
                                            <p className="mt-1 font-mono text-[10px] text-muted-foreground">{subscription.reference}</p>
                                        </td>
                                        <td>{subscription.plan.name}</td>
                                        <td>{subscription.billingFrequency ? titleCase(subscription.billingFrequency) : '—'}</td>
                                        <td>
                                            {subscription.price ? formatMoney(subscription.price.amount, subscription.price.currency) : '—'}
                                        </td>
                                        <td className="text-muted-foreground">{formatDate(subscription.trialEndsAt)}</td>
                                        <td className="text-muted-foreground">{keyDate(subscription)}</td>
                                        <td>
                                            <StatusBadge value={subscription.status} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={subscriptions.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
