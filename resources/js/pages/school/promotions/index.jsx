import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';

import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

export default function Promotions({ batches, years, classes }) {
    const [from, setFrom] = useState(years[1]?.value ?? years[0]?.value ?? '');
    const [to, setTo] = useState(years.length > 1 ? years[0].value : '');
    const [klass, setKlass] = useState('');
    const [stream, setStream] = useState('');
    const streams = classes.find((c) => c.value === klass)?.streams ?? [];

    const preview = (e) => {
        e.preventDefault();
        router.get(
            '/school/promotions/preview',
            Object.fromEntries(Object.entries({ from, to, class: klass, stream }).filter(([, v]) => v !== '')),
        );
    };

    return (
        <>
            <Head title="Promotions" />
            <PageHeader
                title="Promotions"
                description="Move students into the next academic year: promote, repeat, graduate or leave out. You review every decision before anything changes, and nothing is saved unless every decision succeeds."
                breadcrumbs={[{ title: 'Academics' }, { title: 'Promotions' }]}
            />
            <form onSubmit={preview} className="panel mb-5 flex flex-wrap items-end gap-3">
                <div className="space-y-1">
                    <label htmlFor="from" className="text-xs font-medium">
                        From year
                    </label>
                    <select id="from" className="field" value={from} onChange={(e) => setFrom(e.target.value)}>
                        {years.map((y) => (
                            <option key={y.value} value={y.value}>
                                {y.label}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="space-y-1">
                    <label htmlFor="to" className="text-xs font-medium">
                        Into year
                    </label>
                    <select id="to" className="field" value={to} onChange={(e) => setTo(e.target.value)}>
                        <option value="">Choose a year</option>
                        {years
                            .filter((y) => y.value !== from)
                            .map((y) => (
                                <option key={y.value} value={y.value}>
                                    {y.label}
                                </option>
                            ))}
                    </select>
                </div>
                <div className="space-y-1">
                    <label htmlFor="class" className="text-xs font-medium">
                        Class
                    </label>
                    <select
                        id="class"
                        className="field"
                        value={klass}
                        onChange={(e) => {
                            setKlass(e.target.value);
                            setStream('');
                        }}
                    >
                        <option value="">All classes</option>
                        {classes.map((c) => (
                            <option key={c.value} value={c.value}>
                                {c.label}
                            </option>
                        ))}
                    </select>
                </div>
                {streams.length > 0 && (
                    <div className="space-y-1">
                        <label htmlFor="stream" className="text-xs font-medium">
                            Stream
                        </label>
                        <select id="stream" className="field" value={stream} onChange={(e) => setStream(e.target.value)}>
                            <option value="">All streams</option>
                            {streams.map((s) => (
                                <option key={s.value} value={s.value}>
                                    {s.label}
                                </option>
                            ))}
                        </select>
                    </div>
                )}
                <Button type="submit" disabled={!from || !to}>
                    Preview
                </Button>
                {years.length < 2 && (
                    <p className="w-full text-xs text-muted-foreground">
                        Create the next academic year in Settings → Academic years first.
                    </p>
                )}
            </form>
            <section className="panel !p-0">
                <h2 className="panel-title p-4 pb-0">History</h2>
                {batches.data.length === 0 ? (
                    <EmptyState title="No promotions yet" />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>When</th>
                                    <th>Years</th>
                                    <th>Class</th>
                                    <th>Promoted</th>
                                    <th>Repeating</th>
                                    <th>Graduated</th>
                                    <th>Left out</th>
                                    <th>By</th>
                                </tr>
                            </thead>
                            <tbody>
                                {batches.data.map((b) => (
                                    <tr key={b.id}>
                                        <td className="whitespace-nowrap">
                                            <Link href={`/school/promotions/${b.id}`} className="font-medium hover:text-primary">
                                                {formatDate(b.performedAt, true)}
                                            </Link>
                                        </td>
                                        <td className="whitespace-nowrap">
                                            {b.from} → {b.to}
                                        </td>
                                        <td>{b.class ?? 'All classes'}</td>
                                        <td>{b.promoted}</td>
                                        <td>{b.repeated}</td>
                                        <td>{b.graduated}</td>
                                        <td>{b.excluded}</td>
                                        <td>{b.performedBy ?? '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={batches.meta} onPage={(page) => router.get('/school/promotions', { page }, { preserveScroll: true })} />
            </section>
        </>
    );
}
