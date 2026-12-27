import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowUpRight, ChevronRight } from 'lucide-react';
import { AreaTrend } from '@/components/charts/area-trend';
import { chartColors } from '@/components/charts/colors';
import { Donut } from '@/components/charts/donut';
import { Avatar } from '@/components/shared/avatar';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { PendingPanel } from '@/components/shared/pending-panel';
import { ProgressBar } from '@/components/shared/progress-bar';
import { StatCard } from '@/components/shared/stat-card';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useAuthorization } from '@/hooks/use-authorization';
import { formatDate, formatMoney, formatRelative } from '@/utils/format';

function AttentionItem({ pill, tone, text, note, action }) {
    return (
        <div className={`attention-item ${tone ?? ''}`}>
            <span className={`pill ${pill.tone ?? ''}`}>{pill.label}</span>
            <div className="mt-3 flex items-center justify-between gap-2">
                <p>
                    {text} {note && <span className={note.className}>{note.text}</span>}
                </p>
                {action && (
                    <Button asChild variant="outline" size="sm">
                        <Link href={action.href}>{action.label}</Link>
                    </Button>
                )}
            </div>
        </div>
    );
}

export default function PlatformDashboard({
    schools,
    registrations,
    recentSchools,
    support,
    recentActivity,
    subscriptions,
    payments,
    sms,
    revenue,
    students,
}) {
    const user = usePage().props.auth.user;
    const notifications = usePage().props.platformNotifications;
    const { can } = useAuthorization();
    const firstName = user?.name.split(' ')[0];
    const hasRegistrations = registrations.some((month) => month.total > 0);
    const other = Math.max(0, schools.total - schools.active - schools.onboarding - schools.suspended);
    const share = (count) => (schools.total > 0 ? (count / schools.total) * 100 : 0);

    return (
        <>
            <Head title="Platform dashboard" />
            <PageHeader
                title={firstName ? `Good day, ${firstName}` : 'Platform dashboard'}
                description="An operational overview of every school on the platform."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Dashboard' }]}
                actions={
                    can('platform.schools.manage') && (
                        <Button asChild>
                            <Link href="/platform/schools/create">Add school</Link>
                        </Button>
                    )
                }
            />

            <div className="overview-kpis">
                <StatCard
                    label="Registered schools"
                    value={schools.total}
                    featured
                    series={hasRegistrations ? registrations.map((month) => month.total) : undefined}
                />
                <StatCard label="Active" value={schools.active} />
                <StatCard label="Pending setup" value={schools.onboarding} hint="Onboarding" />
                <StatCard label="Suspended" value={schools.suspended} />
                <StatCard
                    label="On trial"
                    value={subscriptions.trial}
                    hint={subscriptions.trialEndingSoon > 0 ? `${subscriptions.trialEndingSoon} ending soon` : 'Subscriptions'}
                />
                <StatCard label="Expired" value={subscriptions.expired} hint="Subscriptions" />
            </div>
            <p className="mt-3 text-[11px] text-muted-foreground">
                The first four counts show the school account status. Trial and expired count subscriptions, which are a separate lifecycle.
            </p>

            <section className="panel section-gap" aria-labelledby="attention-title">
                <h2 id="attention-title" className="panel-title">
                    Needs attention
                </h2>
                <div className="attention">
                    <AttentionItem
                        tone="billing"
                        pill={{ label: 'Billing', tone: 'danger' }}
                        text={
                            payments
                                ? `${payments.failed7d} failed payment${payments.failed7d === 1 ? '' : 's'} (7 days)`
                                : 'Payment figures need billing access'
                        }
                        action={
                            payments && can('platform.billing.view')
                                ? { href: '/platform/billing/reconciliation', label: 'Review' }
                                : undefined
                        }
                    />
                    <AttentionItem
                        tone="trials"
                        pill={{ label: 'Trials', tone: 'warning' }}
                        text={`${subscriptions.trialEndingSoon} trial${subscriptions.trialEndingSoon === 1 ? '' : 's'} ending soon`}
                        action={
                            can('platform.subscriptions.view') ? { href: '/platform/subscriptions?status=trial', label: 'View' } : undefined
                        }
                    />
                    <AttentionItem
                        pill={{ label: 'Support' }}
                        text={`${support.open} open ticket${support.open === 1 ? '' : 's'}`}
                        note={support.urgent > 0 ? { text: `(${support.urgent} urgent)`, className: 'text-destructive' } : undefined}
                        action={can('platform.support.view') ? { href: '/platform/support', label: 'View' } : undefined}
                    />
                    <AttentionItem
                        tone="storage"
                        pill={{ label: 'Subscriptions', tone: 'muted' }}
                        text={`${subscriptions.pendingPayment} awaiting payment`}
                        note={
                            subscriptions.pastDue > 0
                                ? { text: `· ${subscriptions.pastDue} past due`, className: 'text-destructive' }
                                : undefined
                        }
                        action={
                            can('platform.subscriptions.view')
                                ? { href: '/platform/subscriptions?status=pending_payment', label: 'View' }
                                : undefined
                        }
                    />
                </div>
            </section>

            <div className="overview-major section-gap">
                <section className="panel">
                    <h2 className="panel-title">School registrations</h2>
                    <p className="mt-1 text-xs text-muted-foreground">New schools per month, last 6 months</p>
                    {hasRegistrations ? (
                        <AreaTrend
                            data={registrations}
                            xKey="label"
                            series={[{ key: 'total', name: 'New schools' }]}
                            ariaLabel="Schools registered per month"
                        />
                    ) : (
                        <EmptyState title="No registrations yet" description="The chart appears once schools are registered." />
                    )}
                </section>
                <section className="panel">
                    <h2 className="panel-title">School status</h2>
                    <Donut
                        total={schools.total}
                        caption="schools"
                        ariaLabel="Schools by account status"
                        segments={[
                            { name: 'Active', value: schools.active, color: chartColors.success },
                            { name: 'Pending setup', value: schools.onboarding, color: chartColors.warning },
                            { name: 'Suspended', value: schools.suspended, color: chartColors.danger },
                            ...(other > 0 ? [{ name: 'Other', value: other, color: chartColors.muted }] : []),
                        ]}
                    />
                </section>
            </div>

            <div className="overview-middle section-gap">
                <section className="panel">
                    <div className="flex min-h-8 items-center">
                        <h2 className="panel-title">Subscription health</h2>
                    </div>
                    <p className="mt-1 text-xs text-muted-foreground">Share of all schools</p>
                    <div className="mt-5 space-y-4">
                        {[
                            ['On trial', subscriptions.trial, false],
                            ['Awaiting payment', subscriptions.pendingPayment, false],
                            ['Past due or in grace period', subscriptions.pastDue, true],
                            ['Expired', subscriptions.expired, true],
                        ].map(([name, count, warning]) => (
                            <div key={name}>
                                <div className="mb-1.5 flex justify-between text-[11px]">
                                    <span>{name}</span>
                                    <b className="font-medium">{count}</b>
                                </div>
                                <ProgressBar value={share(count)} warning={warning && count > 0} label={name} />
                            </div>
                        ))}
                    </div>
                </section>
                <section className="panel">
                    <div className="flex min-h-8 items-center justify-between gap-3">
                        <h2 className="panel-title">Recent school registrations</h2>
                        {can('platform.schools.view') && (
                            <Button asChild variant="ghost" size="sm">
                                <Link href="/platform/schools" aria-label="All schools">
                                    <ArrowUpRight />
                                </Link>
                            </Button>
                        )}
                    </div>
                    {recentSchools.length === 0 ? (
                        <EmptyState title="No schools yet" description="Schools created on the platform appear here." />
                    ) : (
                        <ul className="mt-2">
                            {recentSchools.map((school) => (
                                <li key={school.publicId} className="flex items-center gap-3 border-b py-3 text-xs last:border-0">
                                    <Avatar name={school.name} />
                                    <div className="min-w-0 flex-1">
                                        <Link href={`/platform/schools/${school.publicId}`} className="font-medium hover:text-primary">
                                            {school.name}
                                        </Link>
                                        <p className="mt-0.5 truncate text-[10px] text-muted-foreground">
                                            {school.domain ?? '—'} · {formatDate(school.createdAt)}
                                        </p>
                                    </div>
                                    <StatusBadge value={school.status} />
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
                <section className="panel">
                    <div className="flex min-h-8 items-center justify-between gap-3">
                        <h2 className="panel-title">Recent platform activity</h2>
                        {can('platform.activity.view') && (
                            <Button asChild variant="ghost" size="sm" className="text-primary">
                                <Link href="/platform/activity">
                                    View all
                                    <ChevronRight />
                                </Link>
                            </Button>
                        )}
                    </div>
                    {recentActivity.length === 0 ? (
                        <EmptyState title="No activity yet" description="Administrative actions appear here." />
                    ) : (
                        <ul className="mt-5 space-y-5">
                            {recentActivity.map((log) => (
                                <li key={log.id} className="flex items-start gap-2.5">
                                    <span className="mt-1 size-1.5 shrink-0 rounded-full bg-primary" />
                                    <div>
                                        <p className="text-[11px] font-medium">{log.label}</p>
                                        <p className="mt-1 text-[10px] text-muted-foreground">
                                            {log.actor?.name ?? 'System'}
                                            {log.school ? ` · ${log.school.name}` : ''} · {formatRelative(log.at)}
                                        </p>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>

            <div className="section-gap grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                {revenue ? (
                    <section className="panel">
                        <div className="flex items-center justify-between">
                            <h2 className="panel-title">Recurring revenue</h2>
                            {can('platform.analytics.view') && (
                                <Button asChild variant="ghost" size="sm" className="text-primary">
                                    <Link href="/platform/analytics/revenue-mrr">Details</Link>
                                </Button>
                            )}
                        </div>
                        <div className="mt-3 space-y-3 text-xs">
                            {revenue.currencies.length ? (
                                revenue.currencies.map((c) => (
                                    <div key={c.currency} className="space-y-3">
                                        <div className="flex items-center justify-between">
                                            <span>MRR</span>
                                            <b>{formatMoney(c.mrr, c.currency)}</b>
                                        </div>
                                        <div className="flex items-center justify-between">
                                            <span>ARR (MRR × 12)</span>
                                            <b>{formatMoney(c.arr, c.currency)}</b>
                                        </div>
                                    </div>
                                ))
                            ) : (
                                <p className="text-muted-foreground">No paid subscriptions are running yet.</p>
                            )}
                            <div className="flex items-center justify-between">
                                <span>Paid subscriptions counted</span>
                                <b>{revenue.counted}</b>
                            </div>
                            {revenue.unpriced > 0 && (
                                <p className="text-muted-foreground">
                                    {revenue.unpriced} running subscription{revenue.unpriced === 1 ? ' has' : 's have'} no agreed price and{' '}
                                    {revenue.unpriced === 1 ? 'is' : 'are'} left out.
                                </p>
                            )}
                        </div>
                    </section>
                ) : (
                    <PendingPanel
                        title="Recurring revenue"
                        message="Revenue figures are visible to users with billing access."
                        phase="Billing"
                    />
                )}
                {payments ? (
                    <section className="panel">
                        <div className="flex items-center justify-between">
                            <h2 className="panel-title">Payments</h2>
                            <Button asChild variant="ghost" size="sm" className="text-primary">
                                <Link href="/platform/billing">Billing</Link>
                            </Button>
                        </div>
                        <div className="mt-3 space-y-3 text-xs">
                            <div className="flex items-center justify-between">
                                <span>Collected this month</span>
                                <b>
                                    {payments.collected.length
                                        ? payments.collected.map((c) => formatMoney(c.amount, c.currency)).join(' · ')
                                        : formatMoney('0.00')}
                                </b>
                            </div>
                            <div className="flex items-center justify-between">
                                <span>Awaiting the provider</span>
                                <b>{payments.awaiting}</b>
                            </div>
                            <div className="flex items-center justify-between">
                                <span>Needs review</span>
                                <b className={payments.review > 0 ? 'text-destructive' : ''}>{payments.review}</b>
                            </div>
                        </div>
                    </section>
                ) : (
                    <PendingPanel title="Payments" message="Payment figures are visible to users with billing access." phase="Billing" />
                )}
                <section className="panel">
                    <div className="flex items-center justify-between">
                        <h2 className="panel-title">Active students</h2>
                        {can('platform.analytics.view') && (
                            <Button asChild variant="ghost" size="sm" className="text-primary">
                                <Link href="/platform/analytics/usage-schools">Usage</Link>
                            </Button>
                        )}
                    </div>
                    <p className="mt-3 text-2xl font-semibold">{students.active.toLocaleString()}</p>
                    <p className="mt-1 text-xs text-muted-foreground">
                        Students with an active enrolment, across {students.schools} school{students.schools === 1 ? '' : 's'}.
                    </p>
                </section>
                {sms ? (
                    <section className="panel">
                        <div className="flex items-center justify-between">
                            <h2 className="panel-title">SMS usage</h2>
                            <Button asChild variant="ghost" size="sm" className="text-primary">
                                <Link href="/platform/sms">SMS</Link>
                            </Button>
                        </div>
                        <div className="mt-3 space-y-3 text-xs">
                            <div className="flex items-center justify-between">
                                <span>Provider</span>
                                <b className={sms.provider ? '' : 'text-destructive'}>{sms.provider ? 'Configured' : 'Not configured'}</b>
                            </div>
                            <div className="flex items-center justify-between">
                                <span>Texts, last 30 days</span>
                                <b>{sms.messages30d}</b>
                            </div>
                            <div className="flex items-center justify-between">
                                <span>Failed, last 30 days</span>
                                <b className={sms.failed30d > 0 ? 'text-destructive' : ''}>{sms.failed30d}</b>
                            </div>
                            <div className="flex items-center justify-between">
                                <span>Credits used, last 30 days</span>
                                <b>{sms.credits30d}</b>
                            </div>
                            <div className="flex items-center justify-between">
                                <span>Credits in school wallets</span>
                                <b>{sms.walletCredits}</b>
                            </div>
                        </div>
                    </section>
                ) : (
                    <PendingPanel title="SMS usage" message="SMS figures are visible to users with SMS access." phase="SMS" />
                )}
            </div>

            {notifications && (
                <section className="panel section-gap">
                    <div className="flex items-center justify-between">
                        <h2 className="panel-title">Notifications</h2>
                        <Button asChild variant="ghost" size="sm" className="text-primary">
                            <Link href="/platform/notifications">
                                Open notification centre
                                <ChevronRight />
                            </Link>
                        </Button>
                    </div>
                    {notifications.recent.length === 0 ? (
                        <EmptyState title="You're all caught up" description="New alerts appear here." />
                    ) : (
                        <ul className="mt-3 divide-y">
                            {notifications.recent.slice(0, 4).map((item) => (
                                <li key={item.id} className="flex items-start justify-between gap-3 py-3 text-xs">
                                    <div>
                                        <p className={item.read ? '' : 'font-semibold'}>{item.title}</p>
                                        <p className="mt-1 text-[10px] text-muted-foreground">{item.body}</p>
                                    </div>
                                    <span className="shrink-0 text-[10px] text-muted-foreground">{formatRelative(item.createdAt)}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            )}
        </>
    );
}
