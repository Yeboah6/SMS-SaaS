import { Link, router, usePage } from '@inertiajs/react';
import { AlertTriangle, Download, Info, Printer } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Bar, BarChart, CartesianGrid, Legend, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

import { AreaTrend } from '@/components/charts/area-trend';
import { chartColors } from '@/components/charts/colors';
import { EmptyState } from '@/components/shared/empty-state';
import { Pagination } from '@/components/shared/pagination';
import { statusVariant } from '@/components/shared/status-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDate, formatMoney } from '@/utils/format';

/*
 * Shared presentation of a report result (Phase 14). Every report service returns the same shape: columns (key,
 * label, type), rows, optional totals, summary chips, period, scope, chart, notes and pagination. The screen and the
 * PDF/CSV/Excel export are built from the same result, so they show the same figures.
 */

const RIGHT = ['money', 'number', 'percent'];
const SERIES_COLORS = [chartColors.primary, chartColors.secondary, chartColors.success, chartColors.warning, chartColors.danger];
const FORMAT_LABELS = { csv: 'CSV', xlsx: 'Excel', pdf: 'PDF' };

export function periodLabel(period) {
    if (!period) {
        return null;
    }

    if (period.label) {
        return period.label;
    }

    if (period.year) {
        return period.year;
    }

    if (period.from || period.to) {
        return `${period.from ? formatDate(period.from) : 'Start'} – ${period.to ? formatDate(period.to) : 'today'}`;
    }

    return null;
}

function formatNumber(value) {
    const number = Number(value);

    return Number.isFinite(number) ? number.toLocaleString() : String(value);
}

/** One table cell, formatted by its column type. Money stays a decimal string (never a float). */
export function ReportCell({ column, row, currency, first }) {
    const value = row[column.key];
    const type = column.type ?? 'text';
    let content;

    if (value === null || value === undefined || value === '') {
        content = type === 'money' ? '' : '—';
    } else if (type === 'money') {
        content = <span className="tabular-nums">{formatMoney(String(value), row.currency ?? currency)}</span>;
    } else if (type === 'number') {
        content = formatNumber(value);
    } else if (type === 'percent') {
        content = `${value}%`;
    } else if (type === 'date') {
        content = formatDate(value);
    } else if (type === 'datetime') {
        content = formatDate(value, true);
    } else if (type === 'status') {
        content = (
            <Badge variant={statusVariant(value)} dot>
                {String(value)
                    .replace(/_/g, ' ')
                    .replace(/^\w/, (c) => c.toUpperCase())}
            </Badge>
        );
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

/** Period, scope and the report's headline figures as chips. */
export function ReportSummary({ result }) {
    const label = periodLabel(result.period);
    const scope = result.scope ?? [];
    const summary = result.summary ?? [];

    if (!label && scope.length === 0 && summary.length === 0) {
        return null;
    }

    return (
        <div className="space-y-3 border-b px-4 py-3 text-xs">
            {(label || scope.length > 0) && (
                <div className="flex flex-wrap gap-2">
                    {label && (
                        <span className="rounded-full border px-3 py-1">
                            <span className="text-muted-foreground">Period: </span>
                            <span className="font-medium">{label}</span>
                        </span>
                    )}
                    {scope.map((item) => (
                        <span key={item} className="rounded-full border border-dashed px-3 py-1 text-muted-foreground">
                            {item}
                        </span>
                    ))}
                </div>
            )}
            {summary.length > 0 && (
                <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
                    {summary.map((item) => (
                        <div key={item.label} className="rounded-xl border bg-muted/30 px-3 py-2">
                            <p className="text-[11px] text-muted-foreground">{item.label}</p>
                            <p className="mt-0.5 text-sm font-semibold tabular-nums">{item.value ?? '—'}</p>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}

/** Bar or line chart of the rows on screen. Values are converted to numbers for drawing only. */
export function ReportChart({ chart, rows }) {
    if (!chart || rows.length < 2) {
        return null;
    }

    const data = rows.map((row) => ({
        [chart.x]: row[chart.x],
        ...Object.fromEntries(
            chart.series.map((s) => [s.key, row[s.key] === null || row[s.key] === undefined ? null : Number(row[s.key])]),
        ),
    }));
    const description = `${chart.type === 'line' ? 'Line' : 'Bar'} chart of ${chart.series.map((s) => s.label).join(', ')}`;

    if (chart.type === 'line') {
        return (
            <div className="border-b px-4 py-4 print:break-inside-avoid">
                <AreaTrend
                    data={data}
                    xKey={chart.x}
                    ariaLabel={description}
                    series={chart.series.map((s, i) => ({
                        key: s.key,
                        name: s.label,
                        color: SERIES_COLORS[i % SERIES_COLORS.length],
                        dashed: i > 0,
                    }))}
                />
            </div>
        );
    }

    return (
        <div className="border-b px-4 py-4 print:break-inside-avoid">
            <div role="img" aria-label={description} className="chart">
                <ResponsiveContainer width="100%" height="100%">
                    <BarChart data={data} margin={{ top: 10, right: 8, left: 0, bottom: 0 }}>
                        <CartesianGrid vertical={false} stroke="var(--border)" strokeDasharray="3 5" />
                        <XAxis dataKey={chart.x} axisLine={false} tickLine={false} dy={10} />
                        <YAxis hide />
                        <Tooltip cursor={{ fill: 'var(--accent)' }} />
                        {chart.series.length > 1 && <Legend wrapperStyle={{ fontSize: 11 }} />}
                        {chart.series.map((s, i) => (
                            <Bar
                                key={s.key}
                                dataKey={s.key}
                                name={s.label}
                                fill={SERIES_COLORS[i % SERIES_COLORS.length]}
                                radius={[6, 6, 0, 0]}
                                maxBarSize={44}
                                animationDuration={700}
                            />
                        ))}
                    </BarChart>
                </ResponsiveContainer>
            </div>
        </div>
    );
}

export function ReportTable({ result, currency }) {
    const totals = result.totals ?? null;
    // A row's link goes on its identifying column: the first plain-text one.
    const linkColumn = result.columns.findIndex((column) => (column.type ?? 'text') === 'text');

    return (
        <div className="table-wrap">
            <table className="data-table">
                <thead>
                    <tr>
                        {result.columns.map((column) => (
                            <th key={column.key} scope="col" className={RIGHT.includes(column.type) ? 'text-right' : undefined}>
                                {column.label}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {result.rows.map((row, index) => (
                        <tr key={index}>
                            {result.columns.map((column, c) => (
                                <td key={column.key} className={RIGHT.includes(column.type) ? 'text-right tabular-nums' : undefined}>
                                    <ReportCell column={column} row={row} currency={currency} first={c === linkColumn} />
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
                                    ) : (
                                        <ReportCell column={column} row={totals} currency={currency} />
                                    )}
                                </td>
                            ))}
                        </tr>
                    </tfoot>
                )}
            </table>
        </div>
    );
}

export function ReportNotes({ notes }) {
    if (!notes || notes.length === 0) {
        return null;
    }

    return (
        <ul className="space-y-1.5 border-t px-4 py-3 text-xs text-muted-foreground">
            {notes.map((note) => (
                <li key={note} className="flex gap-2">
                    <Info className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                    <span>{note}</span>
                </li>
            ))}
        </ul>
    );
}

/** Export link for the current filters (the server applies the same filters and permissions again). */
export function exportHref(url, values, format) {
    const params = Object.fromEntries(
        Object.entries(values ?? {}).filter(([key, value]) => value !== '' && value !== null && key !== 'page'),
    );

    return `${url}?${new URLSearchParams({ ...params, format })}`;
}

/** Print plus one download button per export format the user may use. */
export function ReportActions({ formats = [], url, values }) {
    return (
        <>
            <Button variant="outline" onClick={() => window.print()}>
                <Printer className="size-4" /> Print
            </Button>
            {formats.map((format) => (
                <Button key={format} variant="outline" asChild>
                    <a href={exportHref(url, values, format)}>
                        <Download className="size-4" /> {FORMAT_LABELS[format] ?? format}
                    </a>
                </Button>
            ))}
        </>
    );
}

/** True while an Inertia visit (a filter change or a page) is in flight. */
export function useLoading() {
    const [loading, setLoading] = useState(false);

    useEffect(() => {
        const off = [router.on('start', () => setLoading(true)), router.on('finish', () => setLoading(false))];

        return () => off.forEach((stop) => stop());
    }, []);

    return loading;
}

/** Validation errors of the filters (an id from another school, a class the teacher does not teach, a bad date). */
export function FilterErrors() {
    const errors = usePage().props.errors ?? {};
    const messages = Object.values(errors);

    if (messages.length === 0) {
        return null;
    }

    return (
        <div role="alert" className="flex items-start gap-2 border-b bg-destructive/5 px-4 py-3 text-xs text-destructive">
            <AlertTriangle className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
            <ul className="space-y-1">
                {messages.map((message) => (
                    <li key={message}>{message}</li>
                ))}
            </ul>
        </div>
    );
}

/** Summary, chart, table, pagination and notes of one result, with loading and empty states. */
export function ReportBody({
    result,
    currency,
    onPage,
    emptyTitle = 'Nothing to report',
    emptyDescription = 'No records match these filters.',
}) {
    const loading = useLoading();

    return (
        <div aria-busy={loading} className={loading ? 'opacity-60 transition-opacity' : 'transition-opacity'}>
            <span className="sr-only" aria-live="polite">
                {loading ? 'Loading the report…' : ''}
            </span>
            <ReportSummary result={result} />
            {result.rows.length === 0 ? (
                <EmptyState title={emptyTitle} description={emptyDescription} />
            ) : (
                <>
                    <ReportChart chart={result.chart} rows={result.rows} />
                    <ReportTable result={result} currency={currency} />
                    {result.pagination && onPage && (
                        <div className="print:hidden">
                            <Pagination meta={result.pagination} onPage={onPage} />
                        </div>
                    )}
                </>
            )}
            <ReportNotes notes={result.notes} />
        </div>
    );
}
