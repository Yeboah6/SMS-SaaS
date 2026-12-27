import { Head } from '@inertiajs/react';

import { PeriodFilter } from '@/components/finance/period-filter';
import { FilterErrors, ReportActions, ReportBody } from '@/components/reports/report-view';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

const CHOICE_LABELS = {
    group: 'Default grouping',
    status: 'Any status',
    type: 'Any type',
    channel: 'Any channel',
    category: 'Any category',
};

/**
 * One report of the Phase 14 workspace. The filters shown are the ones the report understands (`controls`); the
 * server validates every id against the current school and the user's teaching scope, so the options here are only a
 * convenience. Export links repeat the current filters.
 */
export default function ReportWorkspace({ report, result, filters, controls, options, exportFormats = [], currency }) {
    const f = useFilters(`/school/reports/${report.key}`, filters);
    const has = (name) => controls.includes(name);
    const period = ['year', 'term', 'from', 'to'].filter(has);
    const yearOptions = (options.years ?? []).map((y) => ({ value: y.value, label: y.label }));
    const streams = (options.classes ?? []).find((c) => c.value === f.values.class)?.streams ?? [];
    const choices = Object.entries(options.choices ?? {}).filter(([name]) => has(name));

    return (
        <>
            <Head title={report.title} />
            <PageHeader
                title={report.title}
                description={report.description}
                breadcrumbs={[
                    { title: 'Reports and analytics', href: '/school/reports' },
                    { title: report.categoryTitle },
                    { title: report.title },
                ]}
                actions={<ReportActions formats={exportFormats} url={`/school/reports/${report.key}/export`} values={f.values} />}
            />
            <section className="panel !p-0">
                {controls.length > 0 && (
                    <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4 print:hidden">
                        {period.length > 0 && (
                            <PeriodFilter values={f.values} years={options.years ?? []} onChange={f.setMany} show={period} />
                        )}
                        {has('yearOnly') && (
                            <FilterSelect label="Current year" value={f.values.year} options={yearOptions} onChange={f.set('year')} />
                        )}
                        {has('examination') && (
                            <FilterSelect
                                label="Latest published examination"
                                value={f.values.examination}
                                options={options.examinations ?? []}
                                onChange={f.set('examination')}
                            />
                        )}
                        {has('class') && (
                            <FilterSelect
                                label="All classes"
                                value={f.values.class}
                                options={options.classes ?? []}
                                onChange={(value) => f.setMany({ class: value, ...(has('stream') ? { stream: '' } : {}) })}
                            />
                        )}
                        {has('stream') && streams.length > 0 && (
                            <FilterSelect label="All streams" value={f.values.stream} options={streams} onChange={f.set('stream')} />
                        )}
                        {has('subject') && (
                            <FilterSelect
                                label="All subjects"
                                value={f.values.subject}
                                options={options.subjects ?? []}
                                onChange={f.set('subject')}
                            />
                        )}
                        {choices.map(([name, list]) => (
                            <FilterSelect
                                key={name}
                                label={CHOICE_LABELS[name] ?? 'Any'}
                                value={f.values[name]}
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
                <ReportBody result={result} currency={currency} onPage={f.goToPage} />
            </section>
        </>
    );
}
