import { Head, Link } from '@inertiajs/react';
import { Printer } from 'lucide-react';

import { PeriodFilter } from '@/components/finance/period-filter';
import { Money } from '@/components/finance/shared';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';
import { formatDate } from '@/utils/format';

const RIGHT = ['money', 'number'];

function Cell({ column, row, currency, first }) {
    // `first` marks the column that carries the row's link.
    const value = row[column.key];
    let content;

    if (value === null || value === undefined || value === '') {
        content = column.type === 'money' ? '' : '—';
    } else if (column.type === 'money') {
        content = <Money value={String(value)} currency={currency} />;
    } else if (column.type === 'date') {
        content = formatDate(value);
    } else if (column.type === 'datetime') {
        content = formatDate(value, true);
    } else if (column.type === 'status') {
        content = <StatusBadge value={value} />;
    } else {
        content = value;
    }

    if (first && row.link) {
        return (
            <Link href={row.link} className="font-medium hover:text-primary">
                {content}
            </Link>
        );
    }

    return row.strong ? <strong>{content}</strong> : content;
}

function periodLabel(period) {
    if (!period) {
        return null;
    }

    if (period.year) {
        return period.year;
    }

    if (period.from || period.to) {
        return `${period.from ? formatDate(period.from) : 'Start'} – ${period.to ? formatDate(period.to) : 'today'}`;
    }

    return null;
}

/** One finance or inventory report: filters the report understands, a table and totals. */
export default function Report({ report, result, filters, controls, options, base, section, currency }) {
    const f = useFilters(`${base}/${report.key}`, filters);
    const home =
        section === 'Finance'
            ? { title: 'School finance', href: '/school/finance' }
            : { title: 'Inventory', href: '/school/inventory/items' };
    const has = (name) => controls.includes(name);
    const period = ['year', 'term', 'from', 'to'].filter(has);
    const yearOptions = (options.years ?? []).map((y) => ({ value: y.value, label: y.label }));
    const label = periodLabel(result.period);
    const totals = result.totals ?? null;
    // A row's link goes on its identifying column: the first plain-text one (invoice, receipt, item, student…).
    const linkColumn = result.columns.findIndex((column) => (column.type ?? 'text') === 'text');

    return (
        <>
            <Head title={report.title} />
            <PageHeader
                title={report.title}
                description={report.description}
                breadcrumbs={[home, { title: 'Reports', href: base }, { title: report.title }]}
                actions={
                    <Button variant="outline" onClick={() => window.print()}>
                        <Printer className="size-4" /> Print
                    </Button>
                }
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
                        <Button variant="ghost" size="sm" onClick={f.reset}>
                            Clear
                        </Button>
                    </div>
                )}
                {(label || (result.summary ?? []).length > 0) && (
                    <div className="flex flex-wrap gap-2 border-b px-4 py-3 text-xs">
                        {label && <span className="rounded-full border px-3 py-1">Period: {label}</span>}
                        {(result.summary ?? []).map((item) => (
                            <span key={item.label} className="rounded-full border px-3 py-1">
                                <span className="text-muted-foreground">{item.label}: </span>
                                <span className="font-medium">{item.value ?? '—'}</span>
                            </span>
                        ))}
                    </div>
                )}
                {result.rows.length === 0 ? (
                    <EmptyState title="Nothing to report" description="No records match these filters." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    {result.columns.map((column) => (
                                        <th key={column.key} className={RIGHT.includes(column.type) ? 'text-right' : undefined}>
                                            {column.label}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {result.rows.map((row, index) => (
                                    <tr key={index}>
                                        {result.columns.map((column, c) => (
                                            <td
                                                key={column.key}
                                                className={RIGHT.includes(column.type) ? 'text-right tabular-nums' : undefined}
                                            >
                                                <Cell column={column} row={row} currency={currency} first={c === linkColumn} />
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                            {totals && (
                                <tfoot>
                                    <tr>
                                        {result.columns.map((column) => (
                                            <td
                                                key={column.key}
                                                className={`font-semibold ${RIGHT.includes(column.type) ? 'text-right tabular-nums' : ''}`}
                                            >
                                                {totals[column.key] === undefined || totals[column.key] === null ? (
                                                    ''
                                                ) : column.type === 'money' ? (
                                                    <Money value={String(totals[column.key])} currency={currency} />
                                                ) : (
                                                    totals[column.key]
                                                )}
                                            </td>
                                        ))}
                                    </tr>
                                </tfoot>
                            )}
                        </table>
                    </div>
                )}
            </section>
        </>
    );
}
