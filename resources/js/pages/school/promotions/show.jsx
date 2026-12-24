import { Head, Link } from '@inertiajs/react';

import { PageHeader } from '@/components/shared/page-header';
import { StatCard } from '@/components/shared/stat-card';
import { StatusBadge } from '@/components/shared/status-badge';
import { formatDate } from '@/utils/format';

export default function PromotionShow({ batch, students }) {
    return (
        <>
            <Head title={`Promotion ${batch.from} → ${batch.to}`} />
            <PageHeader
                title={`Promotion ${batch.from} → ${batch.to}`}
                description={`${batch.class ?? 'All classes'} · by ${batch.performedBy ?? 'unknown'} on ${formatDate(batch.performedAt, true)}`}
                breadcrumbs={[{ title: 'Promotions', href: '/school/promotions' }, { title: `${batch.from} → ${batch.to}` }]}
            />
            <div className="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard label="Promoted" value={batch.promoted} featured />
                <StatCard label="Repeating" value={batch.repeated} />
                <StatCard label="Graduated" value={batch.graduated} />
                <StatCard label="Left out" value={batch.excluded} />
            </div>
            {batch.notes && <p className="panel mb-5 text-sm">{batch.notes}</p>}
            <section className="panel mb-5 !p-0">
                <div className="table-wrap">
                    <table className="data-table">
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Decision</th>
                                <th>From</th>
                                <th>Into</th>
                                <th>Reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            {students.map((s) => (
                                <tr key={s.studentId}>
                                    <td>
                                        {s.studentId ? (
                                            <Link href={`/school/students/${s.studentId}`} className="font-medium hover:text-primary">
                                                {s.name}
                                            </Link>
                                        ) : (
                                            s.name
                                        )}
                                        <span className="block text-xs text-muted-foreground">{s.admissionNumber}</span>
                                    </td>
                                    <td>
                                        <StatusBadge value={s.decision} />
                                    </td>
                                    <td>{s.from}</td>
                                    <td>{s.to ?? '—'}</td>
                                    <td>{s.reason ?? ''}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </section>
            {batch.exclusions.length > 0 && (
                <section className="panel">
                    <h2 className="panel-title">Left out</h2>
                    <ul className="mt-3 space-y-1 text-sm">
                        {batch.exclusions.map((e) => (
                            <li key={e.student}>
                                <strong>{e.name}</strong> ({e.class}){e.reason ? `: ${e.reason}` : ''}
                            </li>
                        ))}
                    </ul>
                </section>
            )}
        </>
    );
}
