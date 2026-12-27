import { Head, Link } from '@inertiajs/react';
import { Activity, Building2, CreditCard, FileBarChart, Gauge, Layers } from 'lucide-react';

import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { StatCard } from '@/components/shared/stat-card';
import { formatMoney } from '@/utils/format';

const ICONS = { schools: Building2, subscriptions: Layers, revenue: CreditCard, usage: Gauge, activity: Activity };

/**
 * Phase 14 platform analytics (platform.analytics.view). Aggregates from the platform's own tables only; revenue
 * figures appear only for users with platform.billing.view. No school's own records are listed here.
 */
export default function PlatformAnalyticsIndex({ headline, categories }) {
    const revenue = headline.revenue;
    const subscriptions = headline.subscriptions ?? {};

    return (
        <>
            <Head title="Analytics" />
            <PageHeader
                title="Analytics"
                description="Schools, subscriptions, SaaS revenue and usage across the platform, worked out from recorded data when you open a report."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Analytics' }]}
            />
            <div className="section-gap grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard label="Schools" value={headline.schools} hint={`${headline.activeSchools} active`} />
                <StatCard
                    label="Paying subscriptions"
                    value={(subscriptions.active ?? 0) + (subscriptions.past_due ?? 0) + (subscriptions.grace_period ?? 0)}
                    hint={`${subscriptions.trial ?? 0} on trial`}
                />
                <StatCard label="Active students" value={headline.activeStudents} hint="Students with an active enrolment" />
                {revenue ? (
                    <StatCard
                        featured
                        label="MRR"
                        value={revenue.currencies.length ? revenue.currencies.map((c) => formatMoney(c.mrr, c.currency)).join(' · ') : '—'}
                        hint={
                            revenue.unpriced > 0
                                ? `${revenue.counted} counted · ${revenue.unpriced} without an agreed price left out`
                                : `${revenue.counted} subscriptions counted`
                        }
                    />
                ) : (
                    <StatCard label="MRR" value="—" hint="Visible with billing access" />
                )}
            </div>
            {categories.length === 0 ? (
                <EmptyState title="No reports available" description="Your platform role does not include any analytics report." />
            ) : (
                <div className="space-y-6">
                    {categories.map((c) => {
                        const Icon = ICONS[c.key] ?? FileBarChart;

                        return (
                            <section key={c.key} aria-labelledby={`analytics-${c.key}`}>
                                <div className="mb-3 flex items-center gap-2">
                                    <span className="grid size-8 place-items-center rounded-xl bg-accent text-primary">
                                        <Icon className="size-4" aria-hidden="true" />
                                    </span>
                                    <div>
                                        <h2 id={`analytics-${c.key}`} className="panel-title">
                                            {c.title}
                                        </h2>
                                        <p className="text-xs text-muted-foreground">{c.description}</p>
                                    </div>
                                </div>
                                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                    {c.reports.map((r) => (
                                        <Link key={r.key} href={r.href} className="panel block transition-colors hover:border-primary">
                                            <p className="font-medium">{r.title}</p>
                                            <p className="mt-1 text-xs text-muted-foreground">{r.description}</p>
                                        </Link>
                                    ))}
                                </div>
                            </section>
                        );
                    })}
                </div>
            )}
        </>
    );
}
