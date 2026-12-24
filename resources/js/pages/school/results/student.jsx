import { Head, Link } from '@inertiajs/react';

import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { formatDate } from '@/utils/format';

const dash = (v) => (v === null || v === undefined ? '—' : v);

export default function StudentResults({ student, examinations, reportCards }) {
    return (
        <>
            <Head title={`Results · ${student.name}`} />
            <PageHeader
                title={`Results · ${student.name}`}
                description={`${student.admissionNumber} · published results only`}
                breadcrumbs={[
                    { title: 'Students', href: '/school/students' },
                    { title: student.name, href: `/school/students/${student.id}` },
                    { title: 'Results' },
                ]}
            />
            {reportCards.length > 0 && (
                <section className="panel mb-5">
                    <h2 className="panel-title">Report cards</h2>
                    <ul className="mt-3 divide-y text-sm">
                        {reportCards.map((c) => (
                            <li key={c.id} className="flex items-center justify-between py-2">
                                <Link href={`/school/report-cards/${c.id}`} className="font-medium hover:text-primary">
                                    {c.examination} · {c.term}
                                </Link>
                                <span className="text-xs text-muted-foreground">
                                    Version {c.version} · {formatDate(c.publishedAt)}
                                </span>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
            {examinations.length === 0 ? (
                <div className="panel">
                    <EmptyState title="No published results" description="Results appear once an examination's results are published." />
                </div>
            ) : (
                examinations.map((e) => (
                    <section key={e.id} className="panel mb-5 !p-0">
                        <div className="flex flex-wrap items-center justify-between gap-2 border-b p-4">
                            <div>
                                <h2 className="panel-title">{e.name}</h2>
                                <p className="text-xs text-muted-foreground">
                                    {e.term} · {e.year} · {e.class}
                                </p>
                            </div>
                            <p className="text-sm">
                                Average <strong>{dash(e.average)}</strong>
                            </p>
                        </div>
                        <div className="table-wrap">
                            <table className="data-table">
                                <thead>
                                    <tr>
                                        <th>Subject</th>
                                        <th>Score</th>
                                        <th>Grade</th>
                                        <th>Remark</th>
                                        <th>Position</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {e.subjects.map((s) => (
                                        <tr key={s.subject}>
                                            <td className="font-medium">{s.subject}</td>
                                            <td>{s.exempt ? 'Exempt' : dash(s.score)}</td>
                                            <td>{dash(s.grade)}</td>
                                            <td>{dash(s.remark)}</td>
                                            <td>{dash(s.position)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                ))
            )}
        </>
    );
}
