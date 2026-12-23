import { Head, Link } from '@inertiajs/react';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/hooks/use-filters';

import { formatDate, titleCase } from '@/utils/format';

export default function ActivityLogs({ logs, filters, categories }) {
    const f = useFilters('/platform/activity', filters);

    return (
        <>
            <Head title="Activity logs" />
            <PageHeader
                title="Activity logs"
                description="Administrative actions recorded on the platform. Secrets are never stored or shown."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Activity logs' }]}
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.q} onChange={f.set('q', 300)} placeholder="Search action, person or school" />
                    <FilterSelect label="Category" value={f.values.category} options={categories} onChange={f.set('category')} />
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
                {logs.data.length === 0 ? (
                    <EmptyState title="No activity found" description="Try a different search or clear the filters.">
                        <Button variant="outline" onClick={f.reset}>
                            Clear filters
                        </Button>
                    </EmptyState>
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    {['When', 'Action', 'Actor', 'Target', 'Context'].map((h) => (
                                        <th key={h}>{h}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {logs.data.map((log) => (
                                    <tr key={log.id}>
                                        <td className="whitespace-nowrap text-muted-foreground">{formatDate(log.at, true)}</td>
                                        <td className="font-medium">{log.label}</td>
                                        <td>{log.actor?.name ?? 'System'}</td>
                                        <td>
                                            {log.school ? (
                                                <Link href={`/platform/schools/${log.school.publicId}`} className="hover:text-primary">
                                                    {log.school.name}
                                                </Link>
                                            ) : (
                                                (log.target ?? '—')
                                            )}
                                        </td>
                                        <td className="text-[11px] text-muted-foreground">
                                            {Object.entries(log.context)
                                                .map(([k, v]) => `${titleCase(k)}: ${v}`)
                                                .join(' · ') || '—'}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={logs.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
