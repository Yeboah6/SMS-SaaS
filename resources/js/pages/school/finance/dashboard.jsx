import { Deferred, Head, Link } from '@inertiajs/react';
import { AlertTriangle, FileBarChart, Plus } from 'lucide-react';

import { AreaTrend } from '@/components/charts/area-trend';
import { chartColors } from '@/components/charts/colors';
import { Money } from '@/components/finance/shared';
import { PeriodFilter } from '@/components/finance/period-filter';
import { Can } from '@/components/shared/can';
import { SkeletonCards, SkeletonPanel } from '@/components/shared/loading-skeleton';
import { PageHeader } from '@/components/shared/page-header';
import { StatCard } from '@/components/shared/stat-card';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';
import { formatDate, formatMoney, formatRelative } from '@/utils/format';

function List({ items, empty, render }) {
    if (!items || items.length === 0) {
        return <p className="text-xs text-muted-foreground">{empty}</p>;
    }

    return <ul className="divide-y">{items.map(render)}</ul>;
}

/** Invoice status, expenses and refunds for the period: the accountant's working figures. */
function WorkspaceRow({ dashboard, money }) {
    const { invoiceStatus, expenseSummary, refundsCompleted } = dashboard;

    return (
        <div className="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard
                label="Unpaid invoices"
                value={invoiceStatus.unpaid}
                hint={`${invoiceStatus.partiallyPaid} part-paid · ${invoiceStatus.paid} paid`}
            />
            {expenseSummary && (
                <>
                    <StatCard
                        label="Expenses awaiting approval"
                        value={expenseSummary.pending.count}
                        hint={money(expenseSummary.pending.amount)}
                    />
                    <StatCard
                        label="Approved expenses"
                        value={expenseSummary.approved.count}
                        hint={money(expenseSummary.approved.amount)}
                    />
                </>
            )}
            {refundsCompleted && (
                <StatCard
                    label="Refunds completed"
                    value={refundsCompleted.count}
                    hint={`${money(refundsCompleted.amount)}${dashboard.refundsAwaitingProvider?.count ? ` · ${dashboard.refundsAwaitingProvider.count} awaiting the provider` : ''}`}
                />
            )}
        </div>
    );
}

/** The figures for the chosen period, from the school's invoices, payments and expenses. */
function Figures({ dashboard }) {
    const { totals, currency } = dashboard;
    const money = (value) => formatMoney(value, currency);
    const hasTrend = dashboard.trend.some((m) => m.collected !== 0 || m.expenses !== 0);
    const methodTotal = dashboard.byMethod.reduce((sum, m) => sum + m.value, 0);

    return (
        <>
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard featured label="Invoiced" value={money(totals.invoiced)} hint={`${totals.invoiceCount} invoices`} />
                <StatCard
                    label="Collected on these invoices"
                    value={money(totals.paidOnInvoices)}
                    hint={totals.collectionRate === null ? 'Nothing billed yet' : `${totals.collectionRate}% of what was billed`}
                />
                <StatCard label="Outstanding" value={money(totals.outstanding)} hint={`${totals.openCount} invoices with a balance`} />
                <StatCard label="Overdue" value={money(totals.overdue)} hint={`${totals.overdueCount} invoices past their due date`} />
            </div>

            <WorkspaceRow dashboard={dashboard} money={money} />

            <div className="mt-4 grid gap-4 lg:grid-cols-3">
                <section className="panel lg:col-span-2">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h2 className="panel-title">Money in and out</h2>
                        <div className="flex gap-4 text-xs">
                            <span>
                                Received{' '}
                                <b>
                                    <Money value={totals.collected} currency={currency} />
                                </b>
                            </span>
                            <span>
                                Spent{' '}
                                <b>
                                    <Money value={totals.expenses} currency={currency} />
                                </b>
                            </span>
                            <span>
                                Net{' '}
                                <b>
                                    <Money value={totals.net} currency={currency} />
                                </b>
                            </span>
                        </div>
                    </div>
                    {hasTrend ? (
                        <AreaTrend
                            data={dashboard.trend}
                            xKey="label"
                            ariaLabel="Money received and spent per month"
                            formatValue={(value) => formatMoney(Number(value).toFixed(2), currency)}
                            series={[
                                { key: 'collected', name: 'Received (less refunds)' },
                                { key: 'expenses', name: 'Approved expenses', color: chartColors.warning, dashed: true },
                            ]}
                        />
                    ) : (
                        <p className="mt-6 text-xs text-muted-foreground">No payments or approved expenses in these months yet.</p>
                    )}
                </section>

                <Panel title="Received by method">
                    {dashboard.byMethod.length === 0 ? (
                        <p className="text-xs text-muted-foreground">No payments in this period.</p>
                    ) : (
                        <ul className="space-y-3">
                            {dashboard.byMethod.map((m) => (
                                <li key={m.name} className="text-xs">
                                    <div className="flex justify-between">
                                        <span>{m.name}</span>
                                        <b>{money(m.amount)}</b>
                                    </div>
                                    <div className="mt-1 h-1.5 rounded-full bg-accent">
                                        <div
                                            className="h-1.5 rounded-full bg-primary"
                                            style={{ width: `${methodTotal ? Math.max(2, (m.value / methodTotal) * 100) : 0}%` }}
                                        />
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
            </div>

            <div className="mt-4 grid gap-4 lg:grid-cols-2">
                {dashboard.recentPayments && (
                    <Panel
                        title="Recent payments"
                        actions={
                            <span className="flex items-center gap-3 text-xs">
                                {dashboard.refundsAwaitingProvider?.count > 0 && (
                                    <Link href="/school/finance/payments?refund=awaiting_provider" className="text-warning hover:underline">
                                        {dashboard.refundsAwaitingProvider.count} refund
                                        {dashboard.refundsAwaitingProvider.count === 1 ? '' : 's'} awaiting the provider
                                    </Link>
                                )}
                                <Link href="/school/finance/payments" className="text-primary hover:underline">
                                    All payments
                                </Link>
                            </span>
                        }
                    >
                        <List
                            items={dashboard.recentPayments}
                            empty="No payments recorded yet."
                            render={(p) => (
                                <li key={p.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                                    <div className="min-w-0">
                                        <Link href={`/school/finance/payments/${p.id}`} className="font-medium hover:text-primary">
                                            {p.receipt}
                                        </Link>
                                        <p className="truncate text-xs text-muted-foreground">
                                            {p.student} · {p.method} · {formatDate(p.date)}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <Money value={p.amount} currency={currency} className="font-medium" />
                                        {p.status !== 'confirmed' && <StatusBadge value={p.status} />}
                                    </div>
                                </li>
                            )}
                        />
                    </Panel>
                )}
                {dashboard.recentExpenses && (
                    <Panel
                        title="Recent expenses"
                        actions={
                            <span className="flex items-center gap-3 text-xs">
                                {dashboard.pendingApprovals > 0 && (
                                    <Link href="/school/finance/expenses?status=pending" className="text-warning hover:underline">
                                        {dashboard.pendingApprovals} awaiting approval
                                    </Link>
                                )}
                                <Link href="/school/finance/expenses" className="text-primary hover:underline">
                                    All expenses
                                </Link>
                            </span>
                        }
                    >
                        <List
                            items={dashboard.recentExpenses}
                            empty="No expenses recorded yet."
                            render={(e) => (
                                <li key={e.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                                    <div className="min-w-0">
                                        <Link href={`/school/finance/expenses/${e.id}`} className="font-medium hover:text-primary">
                                            {e.description}
                                        </Link>
                                        <p className="text-xs text-muted-foreground">
                                            {e.reference} · {e.category} · {formatDate(e.date)}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <Money value={e.amount} currency={currency} className="font-medium" />
                                        <StatusBadge value={e.status} />
                                    </div>
                                </li>
                            )}
                        />
                    </Panel>
                )}
                {dashboard.lowStock && (
                    <Panel
                        title="Low stock"
                        actions={
                            <Link href="/school/inventory/items?stock=low" className="text-xs text-primary hover:underline">
                                All low stock
                            </Link>
                        }
                    >
                        <List
                            items={dashboard.lowStock}
                            empty="Nothing is at or below its reorder level."
                            render={(i) => (
                                <li key={i.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                                    <Link
                                        href={`/school/inventory/items/${i.id}`}
                                        className="flex min-w-0 items-center gap-2 font-medium hover:text-primary"
                                    >
                                        <AlertTriangle className="size-4 shrink-0 text-warning" />
                                        <span className="truncate">
                                            {i.name} <span className="text-xs text-muted-foreground">{i.sku}</span>
                                        </span>
                                    </Link>
                                    <span className="text-xs">
                                        <b>{i.quantity}</b> {i.unit}(s) · reorder at {i.reorderLevel}
                                    </span>
                                </li>
                            )}
                        />
                    </Panel>
                )}
                {dashboard.recentSales && (
                    <Panel
                        title="Recent sales"
                        actions={
                            <Link href="/school/inventory/sales" className="text-xs text-primary hover:underline">
                                All sales
                            </Link>
                        }
                    >
                        <List
                            items={dashboard.recentSales}
                            empty="No sales yet."
                            render={(s) => (
                                <li key={s.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                                    <div className="min-w-0">
                                        <Link href={`/school/inventory/sales/${s.id}`} className="font-medium hover:text-primary">
                                            {s.reference}
                                        </Link>
                                        <p className="truncate text-xs text-muted-foreground">
                                            {s.student} · {s.units} item(s) · {formatDate(s.date)}
                                        </p>
                                    </div>
                                    <Money value={s.total} currency={currency} className="font-medium" />
                                </li>
                            )}
                        />
                    </Panel>
                )}
                {dashboard.activity && (
                    <Panel title="Recent finance activity">
                        <List
                            items={dashboard.activity}
                            empty="No finance activity yet."
                            render={(a) => (
                                <li key={a.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                                    <div className="min-w-0">
                                        <p className="truncate font-medium">{a.label}</p>
                                        {a.actor && <p className="text-xs text-muted-foreground">{a.actor}</p>}
                                    </div>
                                    <span className="shrink-0 text-xs text-muted-foreground">{formatRelative(a.at)}</span>
                                </li>
                            )}
                        />
                    </Panel>
                )}
                {dashboard.reports && (
                    <Panel
                        title="Reports"
                        actions={
                            <Link href="/school/finance/reports" className="text-xs text-primary hover:underline">
                                All reports
                            </Link>
                        }
                    >
                        <ul className="grid gap-2 sm:grid-cols-2">
                            {dashboard.reports.map((r) => (
                                <li key={r.key}>
                                    <Link
                                        href={`/school/finance/reports/${r.key}`}
                                        className="flex items-center gap-2 rounded-lg border px-3 py-2 text-sm font-medium hover:border-primary/40 hover:bg-muted/40"
                                    >
                                        <FileBarChart className="size-4 text-primary" /> {r.title}
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </Panel>
                )}
            </div>
        </>
    );
}

/** Where the figures will appear while they load. */
function FiguresSkeleton() {
    return (
        <>
            <SkeletonCards />
            <SkeletonCards className="mt-4" />
            <div className="mt-4 grid gap-4 lg:grid-cols-3">
                <SkeletonPanel title="Money in and out" rows={5} className="lg:col-span-2" />
                <SkeletonPanel title="Received by method" rows={4} />
            </div>
        </>
    );
}

/**
 * The school's own finance figures for the chosen period, from its invoices, payments and expenses. The page and its
 * period filter arrive first; the figures are a deferred prop that the browser loads once the page is shown, with
 * placeholders meanwhile (also after the period changes).
 */
export default function FinanceDashboard({ dashboard, filters, years }) {
    const f = useFilters('/school/finance', filters);

    return (
        <>
            <Head title="Finance dashboard" />
            <PageHeader
                title="Finance dashboard"
                description="Fees billed and collected, money spent and stock alerts, from the school's own records."
                breadcrumbs={[{ title: 'School finance' }, { title: 'Dashboard' }]}
                actions={
                    <Can permission="finance.payments.record">
                        <Button asChild>
                            <Link href="/school/finance/payments/create">
                                <Plus className="size-4" /> Record payment
                            </Link>
                        </Button>
                    </Can>
                }
            />

            <div className="mb-4 flex flex-wrap items-center gap-2">
                <PeriodFilter values={f.values} years={years} onChange={f.setMany} />
                <Deferred data="dashboard" fallback={null}>
                    {() =>
                        (dashboard.period.from || dashboard.period.to) && (
                            <span className="text-xs text-muted-foreground">
                                {formatDate(dashboard.period.from)} – {formatDate(dashboard.period.to)}
                            </span>
                        )
                    }
                </Deferred>
            </div>

            <Deferred data="dashboard" fallback={<FiguresSkeleton />}>
                {() => <Figures dashboard={dashboard} />}
            </Deferred>
        </>
    );
}
