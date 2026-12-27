import { Head } from '@inertiajs/react';
import { Download } from 'lucide-react';

import { ActivityTable } from '@/components/audit/activity-table';
import { exportHref, FilterErrors, useLoading } from '@/components/reports/report-view';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/hooks/use-filters';

export default function ActivityLogs({ logs, filters, categories, actors = [], schools = [], canExport = false }) {
    const f = useFilters('/platform/activity', filters);
    const loading = useLoading();

    return (
        <>
            <Head title="Activity logs" />
            <PageHeader
                title="Activity logs"
                description="Administrative actions recorded on the platform. Entries cannot be changed or deleted; secrets are never stored or shown."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Activity logs' }]}
                actions={
                    canExport && (
                        <>
                            <Button variant="outline" asChild>
                                <a href={exportHref('/platform/activity/export', f.values, 'csv')}>
                                    <Download className="size-4" /> CSV
                                </a>
                            </Button>
                            <Button variant="outline" asChild>
                                <a href={exportHref('/platform/activity/export', f.values, 'xlsx')}>
                                    <Download className="size-4" /> Excel
                                </a>
                            </Button>
                        </>
                    )
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.q} onChange={f.set('q', 300)} placeholder="Search action, person or school" />
                    <FilterSelect label="Category" value={f.values.category} options={categories} onChange={f.set('category')} />
                    <FilterSelect label="Anyone" value={f.values.actor ?? ''} options={actors} onChange={f.set('actor')} />
                    <FilterSelect label="Any school" value={f.values.school ?? ''} options={schools} onChange={f.set('school')} />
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
                    <Button variant="ghost" size="sm" onClick={f.reset}>
                        Reset
                    </Button>
                </div>
                <FilterErrors />
                <div aria-busy={loading} className={loading ? 'opacity-60 transition-opacity' : 'transition-opacity'}>
                    {logs.data.length === 0 ? (
                        <EmptyState title="No activity found" description="Try a different search or clear the filters.">
                            <Button variant="outline" onClick={f.reset}>
                                Clear filters
                            </Button>
                        </EmptyState>
                    ) : (
                        <ActivityTable logs={logs.data} showSchool />
                    )}
                    <Pagination meta={logs.meta} onPage={f.goToPage} />
                </div>
            </section>
        </>
    );
}
