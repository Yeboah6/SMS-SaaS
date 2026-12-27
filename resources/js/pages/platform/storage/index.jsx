import { Head } from '@inertiajs/react';

import { formatBytes } from '@/components/sms/panels';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { ProgressBar } from '@/components/shared/progress-bar';
import { SearchBox } from '@/components/shared/search-box';
import { StatCard } from '@/components/shared/stat-card';
import { useFilters } from '@/hooks/use-filters';
import { titleCase } from '@/utils/format';

/** Storage each school uses against its plan and storage add-ons. Totals only; no file is named. */
export default function PlatformStorage({ schools, totals, filters, warningPercent }) {
    const f = useFilters('/platform/storage', filters);

    return (
        <>
            <Head title="Storage" />
            <PageHeader
                title="Storage"
                description="Files registered per school. The quota is the plan's storage plus active storage add-ons. A school whose plan has no storage configured cannot upload files."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Storage' }]}
            />
            <div className="mb-5 grid gap-4 sm:grid-cols-2">
                <StatCard label="Stored across schools" value={formatBytes(totals.bytes)} featured />
                <StatCard label="Files" value={totals.files.toLocaleString('en-GB')} />
            </div>
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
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
                                    <th>Plan</th>
                                    <th className="text-right">Files</th>
                                    <th>Used</th>
                                    <th className="text-right">Quota</th>
                                </tr>
                            </thead>
                            <tbody>
                                {schools.data.map((s) => (
                                    <tr key={s.id}>
                                        <td className="font-medium">{s.name}</td>
                                        <td className="text-xs">
                                            {s.plan ?? '—'}
                                            {s.subscriptionStatus && (
                                                <p className="text-muted-foreground">{titleCase(s.subscriptionStatus)}</p>
                                            )}
                                        </td>
                                        <td className="text-right tabular-nums">{s.files.toLocaleString('en-GB')}</td>
                                        <td className="min-w-[10rem]">
                                            <p className="text-xs">{formatBytes(s.usedBytes)}</p>
                                            {s.percent !== null && (
                                                <ProgressBar
                                                    value={s.percent}
                                                    warning={s.percent >= warningPercent}
                                                    label={`${s.name} storage`}
                                                />
                                            )}
                                        </td>
                                        <td className="text-right text-xs">
                                            {s.configured ? (
                                                formatBytes(s.quotaBytes)
                                            ) : (
                                                <span className="text-destructive">Not configured · uploads refused</span>
                                            )}
                                            {s.addonMb > 0 && (
                                                <p className="text-muted-foreground">incl. {formatBytes(s.addonMb * 1048576)} add-ons</p>
                                            )}
                                        </td>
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
