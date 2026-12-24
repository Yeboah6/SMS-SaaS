import { Head, Link, router } from '@inertiajs/react';

import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { StatCard } from '@/components/shared/stat-card';
import { StatusBadge } from '@/components/shared/status-badge';
import { formatDate, titleCase } from '@/utils/format';

const rate = (summary) => (summary.rate === null ? '—' : `${summary.rate}%`);

export default function StudentAttendance({ student, terms, overall, records }) {
    return (
        <>
            <Head title={`Attendance · ${student.name}`} />
            <PageHeader
                title={`Attendance · ${student.name}`}
                description={student.admissionNumber}
                breadcrumbs={[{ title: 'Class registers', href: '/school/attendance' }, { title: student.name }]}
            />
            <div className="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard label="Attendance rate" value={rate(overall)} hint="Present and late, over all registers" featured />
                <StatCard label="Registers" value={overall.total} />
                <StatCard label="Absent" value={overall.counts.absent ?? 0} />
                <StatCard label="Late" value={overall.counts.late ?? 0} />
            </div>
            {terms.length > 0 && (
                <section className="panel mb-5 !p-0">
                    <h2 className="panel-title p-4 pb-0">By term</h2>
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Term</th>
                                    {Object.keys(overall.counts).map((k) => (
                                        <th key={k}>{titleCase(k)}</th>
                                    ))}
                                    <th>Rate</th>
                                </tr>
                            </thead>
                            <tbody>
                                {terms.map((t) => (
                                    <tr key={t.term}>
                                        <td className="font-medium">{t.term}</td>
                                        {Object.keys(overall.counts).map((k) => (
                                            <td key={k}>{t.counts[k] ?? 0}</td>
                                        ))}
                                        <td>{rate(t)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}
            <section className="panel !p-0">
                <h2 className="panel-title p-4 pb-0">Registers</h2>
                {records.data.length === 0 ? (
                    <EmptyState title="No registers yet" />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Class</th>
                                    <th>Status</th>
                                    <th>Remark</th>
                                </tr>
                            </thead>
                            <tbody>
                                {records.data.map((r) => (
                                    <tr key={`${r.session}-${r.date}`}>
                                        <td className="whitespace-nowrap">
                                            <Link href={`/school/attendance/${r.session}`} className="hover:text-primary">
                                                {formatDate(r.date)}
                                            </Link>
                                        </td>
                                        <td>{r.class}</td>
                                        <td>
                                            <StatusBadge value={r.status} />
                                        </td>
                                        <td>{r.remarks ?? ''}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination
                    meta={records.meta}
                    onPage={(page) => router.get(`/school/attendance/students/${student.id}`, { page }, { preserveScroll: true })}
                />
            </section>
        </>
    );
}
