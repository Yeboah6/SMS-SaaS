import { Head } from '@inertiajs/react';
import { BillingNav } from '@/components/billing/billing-nav';
import { PaymentsTable } from '@/components/billing/tables';

import { PageHeader } from '@/components/shared/page-header';
import { StatCard } from '@/components/shared/stat-card';
import { Panel } from '@/components/subscriptions/panels';
import { Badge } from '@/components/ui/badge';
import { formatMoney } from '@/utils/format';

export default function BillingOverview({ collected, outstanding, counts, providers, recent }) {
    const month = collected[0];
    const due = outstanding[0];

    return (
        <>
            <Head title="Billing and payments" />
            <PageHeader
                title="Billing and payments"
                description="Payments collected through Paystack and Flutterwave, invoices, refunds and reconciliation."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Billing' }]}
            />
            <BillingNav />

            <div className="overview-kpis mb-6">
                <StatCard
                    label="Collected this month"
                    value={month ? formatMoney(month.amount, month.currency) : formatMoney('0.00')}
                    hint={`${month?.count ?? 0} payments, net of refunds`}
                    featured
                />
                <StatCard
                    label="Outstanding invoices"
                    value={due ? formatMoney(due.amount, due.currency) : formatMoney('0.00')}
                    hint={`${due?.count ?? 0} open · ${counts.overdue} overdue`}
                />
                <StatCard label="Awaiting provider" value={counts.pending} />
                <StatCard label="Failed (7 days)" value={counts.failed7d} />
                <StatCard label="Needs review" value={counts.review} />
                <StatCard
                    label="Open refunds"
                    value={counts.openRefunds}
                    hint={`${counts.webhookProblems} webhook events need attention`}
                />
            </div>

            <div className="grid gap-4">
                <Panel title="Providers">
                    <div className="grid gap-3 md:grid-cols-2">
                        {providers.map((provider) => (
                            <div key={provider.name} className="rounded-md border p-3 text-xs">
                                <div className="flex items-center justify-between">
                                    <span className="font-medium">{provider.label}</span>
                                    <span className="space-x-1">
                                        {provider.isDefault && <Badge>Default</Badge>}
                                        <Badge variant={provider.mode === 'live' ? 'warning' : 'muted'}>{provider.mode}</Badge>
                                        {provider.configured && provider.enabled ? (
                                            <Badge variant="success">Available</Badge>
                                        ) : (
                                            <Badge variant="danger">Unavailable</Badge>
                                        )}
                                    </span>
                                </div>
                                {provider.problems.length > 0 && (
                                    <ul className="mt-2 list-disc pl-4 text-muted-foreground">
                                        {provider.problems.map((problem) => (
                                            <li key={problem}>{problem}</li>
                                        ))}
                                    </ul>
                                )}
                                {!provider.enabled && provider.problems.length === 0 && (
                                    <p className="mt-2 text-muted-foreground">Switched off in the provider settings.</p>
                                )}
                            </div>
                        ))}
                    </div>
                </Panel>
                <Panel title="Recent payments">
                    <PaymentsTable payments={recent} side="platform" />
                </Panel>
            </div>
        </>
    );
}
