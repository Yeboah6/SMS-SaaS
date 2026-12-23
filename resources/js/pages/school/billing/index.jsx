import { Head, Link } from '@inertiajs/react';
import { InvoicesTable, PaymentsTable, ReceiptsTable } from '@/components/billing/tables';

import { PageHeader } from '@/components/shared/page-header';
import { StatCard } from '@/components/shared/stat-card';
import { Panel } from '@/components/subscriptions/panels';

import { Button } from '@/components/ui/button';
import { formatDate, formatMoney } from '@/utils/format';

export default function SchoolBilling({ school, subscription, invoices, payments, receipts, outstanding, paymentsAvailable, can }) {
    const open = invoices.filter((invoice) => invoice.payable);
    const history = invoices.filter((invoice) => !invoice.payable);
    const due = outstanding[0];

    return (
        <>
            <Head title="Billing" />
            <PageHeader
                title="Billing"
                description="Invoices, online payments and receipts for your subscription."
                breadcrumbs={[{ title: 'School' }, { title: 'Billing' }]}
                actions={
                    <Button asChild variant="outline">
                        <Link href="/school/subscription">Subscription</Link>
                    </Button>
                }
            />

            {!paymentsAvailable && open.length > 0 && (
                <p className="mb-4 rounded-xl border border-dashed p-3 text-xs text-muted-foreground">
                    Online payment is not available at the moment. The platform team will contact you about settling the invoices below.
                </p>
            )}

            <div className="overview-kpis mb-6">
                <StatCard
                    label="Amount due"
                    value={due ? formatMoney(due.amount, due.currency) : formatMoney('0.00', school.currency || 'GHS')}
                    featured
                />
                <StatCard label="Open invoices" value={open.length} />
                <StatCard
                    label="Plan"
                    value={subscription?.plan.name ?? 'None'}
                    hint={subscription ? subscription.status.replace('_', ' ') : undefined}
                />
                <StatCard
                    label="Next renewal"
                    value={
                        subscription?.currentPeriodEnd && !subscription.cancelAtPeriodEnd ? formatDate(subscription.currentPeriodEnd) : '—'
                    }
                    hint={
                        subscription?.price
                            ? `${formatMoney(subscription.price.amount, subscription.price.currency)} per ${subscription.billingFrequency === 'termly' ? 'term' : subscription.billingFrequency === 'annual' ? 'year' : 'month'}`
                            : undefined
                    }
                />
            </div>

            <div className="grid gap-4">
                <Panel title="Invoices to pay">
                    <InvoicesTable invoices={open} side="school" empty="Nothing to pay right now." />
                    {open.length > 0 && can.pay && paymentsAvailable && (
                        <p className="mt-3 text-xs text-muted-foreground">
                            Open an invoice to pay it with Mobile Money or card through our payment provider.
                        </p>
                    )}
                </Panel>
                <Panel title="Payments">
                    <PaymentsTable payments={payments} side="school" />
                </Panel>
                <Panel title="Receipts">
                    <ReceiptsTable receipts={receipts} side="school" />
                </Panel>
                <Panel title="Invoice history">
                    <InvoicesTable invoices={history} side="school" empty="Paid and cancelled invoices appear here." />
                </Panel>
            </div>
        </>
    );
}
