import { Head, Link } from '@inertiajs/react';

import { PolicyNote } from '@/components/sms/panels';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatCard } from '@/components/shared/stat-card';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

const number = (value) => (value ?? 0).toLocaleString('en-GB');

/** SMS across the platform: the sending provider, the policy, the last 30 days and each school's wallet. */
export default function PlatformSms({ provider, providerCount, counts, policy, schools, filters }) {
    const f = useFilters('/platform/sms', filters);

    return (
        <>
            <Head title="SMS" />
            <PageHeader
                title="SMS"
                description="Provider, charging policy and school wallets. Message texts are not shown to the platform."
                breadcrumbs={[{ title: 'Platform' }, { title: 'SMS' }]}
                actions={
                    <div className="flex flex-wrap gap-2">
                        <Button asChild variant="outline">
                            <Link href="/platform/sms/reconciliation">Reconciliation</Link>
                        </Button>
                        <Button asChild variant="outline">
                            <Link href="/platform/sms/settings">Policy</Link>
                        </Button>
                        <Button asChild>
                            <Link href="/platform/sms/providers">Providers</Link>
                        </Button>
                    </div>
                }
            />

            <section className="panel mb-5">
                <h2 className="panel-title">Sending provider</h2>
                {provider ? (
                    <div className="mt-2 flex flex-wrap items-center gap-3 text-sm">
                        <Link href={`/platform/sms/providers/${provider.id}`} className="font-medium text-primary hover:underline">
                            {provider.name}
                        </Link>
                        <span className="text-xs text-muted-foreground">{provider.driverLabel}</span>
                        <StatusBadge value="active" />
                        {provider.testDriver && (
                            <span className="text-xs text-destructive">Test adapter: no real text is sent through it.</span>
                        )}
                    </div>
                ) : (
                    <p className="mt-2 text-sm text-muted-foreground">
                        No provider is switched on and set as default, so no school can send SMS. {providerCount} configured.
                    </p>
                )}
            </section>

            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard label="Accepted by providers (30 days)" value={number(counts.status.submitted)} featured />
                <StatCard label="Reported delivered" value={number(counts.delivery.delivered)} />
                <StatCard label="Failed" value={number(counts.status.failed)} />
                <StatCard label="Credits used" value={number(counts.credits)} />
            </div>

            <section className="panel section-gap">
                <h2 className="panel-title mb-2">Policy in force</h2>
                <PolicyNote policy={policy} />
            </section>

            <section className="panel section-gap !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <h2 className="panel-title mr-auto">School wallets</h2>
                    <SearchBox value={f.values.search} onChange={f.set('search', 300)} placeholder="Search schools" />
                </div>
                {schools.data.length === 0 ? (
                    <EmptyState title="No schools" description="Schools appear here once registered." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>School</th>
                                    <th className="text-right">Balance</th>
                                    <th className="text-right">Included</th>
                                    <th className="text-right">Purchased</th>
                                    <th className="text-right">Texts (30 days)</th>
                                    <th className="text-right">Credits (30 days)</th>
                                </tr>
                            </thead>
                            <tbody>
                                {schools.data.map((s) => (
                                    <tr key={s.id}>
                                        <td>
                                            <Link
                                                href={`/platform/sms/schools/${s.id}`}
                                                className="font-medium text-primary hover:underline"
                                            >
                                                {s.name}
                                            </Link>
                                        </td>
                                        <td className="text-right tabular-nums">{number(s.balance)}</td>
                                        <td className="text-right tabular-nums">{number(s.included)}</td>
                                        <td className="text-right tabular-nums">{number(s.purchased)}</td>
                                        <td className="text-right tabular-nums">{number(s.messages)}</td>
                                        <td className="text-right tabular-nums">{number(s.credits)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={schools.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
