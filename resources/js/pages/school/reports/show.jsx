import { Head } from '@inertiajs/react';

import { PeriodFilter } from '@/components/finance/period-filter';
import { FilterErrors, ReportActions, ReportBody } from '@/components/reports/report-view';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

// The collection trend is monthly unless weeks are chosen.
const GROUPS = [{ value: 'week', label: 'By week' }];

/**
 * One finance or inventory report: filters the report understands, summary, chart, table and totals, and (Phase 14)
 * print and export with the same filters.
 */
export default function Report({ report, result, filters, controls, options, base, section, currency, exportFormats = [], exportBase }) {
    const f = useFilters(`${base}/${report.key}`, filters);
    const home =
        section === 'Finance'
            ? { title: 'School finance', href: '/school/finance' }
            : { title: 'Inventory', href: '/school/inventory/items' };
    const has = (name) => controls.includes(name);
    const period = ['year', 'term', 'from', 'to'].filter(has);
    const yearOptions = (options.years ?? []).map((y) => ({ value: y.value, label: y.label }));

    return (
        <>
            <Head title={report.title} />
            <PageHeader
                title={report.title}
                description={report.description}
                breadcrumbs={[home, { title: 'Reports', href: base }, { title: report.title }]}
                actions={<ReportActions formats={exportFormats} url={`${exportBase ?? base}/${report.key}/export`} values={f.values} />}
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
                        {has('class') && (
                            <FilterSelect
                                label="All classes"
                                value={f.values.class}
                                options={options.classes ?? []}
                                onChange={f.set('class')}
                            />
                        )}
                        {has('category') && (
                            <FilterSelect
                                label="All categories"
                                value={f.values.category}
                                options={options.categories ?? []}
                                onChange={f.set('category')}
                            />
                        )}
                        {has('inventoryCategory') && (
                            <FilterSelect
                                label="All categories"
                                value={f.values.category}
                                options={options.inventoryCategories ?? []}
                                onChange={f.set('category')}
                            />
                        )}
                        {has('type') && (
                            <FilterSelect
                                label="All movement types"
                                value={f.values.type}
                                options={options.types ?? []}
                                onChange={f.set('type')}
                            />
                        )}
                        {has('method') && (
                            <FilterSelect
                                label="All methods"
                                value={f.values.method}
                                options={options.methods ?? []}
                                onChange={f.set('method')}
                            />
                        )}
                        {has('status') && (options.statuses ?? []).length > 0 && (
                            <FilterSelect
                                label="Any status"
                                value={f.values.status}
                                options={options.statuses}
                                onChange={f.set('status')}
                            />
                        )}
                        {has('group') && (
                            <FilterSelect label="By month" value={f.values.group} options={GROUPS} onChange={f.set('group')} />
                        )}
                        <Button variant="ghost" size="sm" onClick={f.reset}>
                            Clear
                        </Button>
                    </div>
                )}
                <FilterErrors />
                <ReportBody result={result} currency={currency} />
            </section>
        </>
    );
}
