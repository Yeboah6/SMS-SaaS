import { Head } from '@inertiajs/react';
import { Input } from '@/components/ui/input';

import { FilterErrors, ReportActions, ReportBody } from '@/components/reports/report-view';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

/** One platform analytics report. Money rows carry their own currency; nothing is converted between currencies. */
export default function PlatformAnalyticsReport({ report, result, filters, controls, options, exportFormats = [] }) {
    const f = useFilters(`/platform/analytics/${report.key}`, filters);
    const has = (name) => controls.includes(name);
    const choices = Object.entries(options.choices ?? {}).filter(([name]) => has(name));

    return (
        <>
            <Head title={report.title} />
            <PageHeader
                title={report.title}
                description={report.description}
                breadcrumbs={[
                    { title: 'Platform' },
                    { title: 'Analytics', href: '/platform/analytics' },
                    { title: report.categoryTitle },
                    { title: report.title },
                ]}
                actions={<ReportActions formats={exportFormats} url={`/platform/analytics/${report.key}/export`} values={f.values} />}
            />
            <section className="panel !p-0">
                {controls.length > 0 && (
                    <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4 print:hidden">
                        {has('from') && (
                            <Input
                                type="date"
                                aria-label="From"
                                className="!w-auto"
                                value={f.values.from ?? ''}
                                onChange={(e) => f.set('from')(e.target.value)}
                            />
                        )}
                        {has('to') && (
                            <Input
                                type="date"
                                aria-label="To"
                                className="!w-auto"
                                value={f.values.to ?? ''}
                                onChange={(e) => f.set('to')(e.target.value)}
                            />
                        )}
                        {choices.map(([name, list]) => (
                            <FilterSelect
                                key={name}
                                label="Any status"
                                value={f.values[name] ?? ''}
                                options={list}
                                onChange={f.set(name)}
                            />
                        ))}
                        <Button variant="ghost" size="sm" onClick={f.reset}>
                            Reset
                        </Button>
                    </div>
                )}
                <FilterErrors />
                <ReportBody result={result} onPage={f.goToPage} />
            </section>
        </>
    );
}
