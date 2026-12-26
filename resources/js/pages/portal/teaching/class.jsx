import { Head, Link } from '@inertiajs/react';
import { ClipboardCheck } from 'lucide-react';

import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';

/** Teacher portal: the students currently enrolled in one of the teacher's classes or streams. */
export default function TeachingClass({ class: unit, students, canTakeAttendance }) {
    const register = `/school/attendance/register?${new URLSearchParams({
        class: unit.id,
        ...(unit.streamId ? { stream: unit.streamId } : {}),
        date: new Date().toISOString().slice(0, 10),
    })}`;

    return (
        <>
            <Head title={unit.name} />
            <PageHeader
                title={unit.name}
                description={`${students.length} student${students.length === 1 ? '' : 's'} enrolled.`}
                breadcrumbs={[
                    { title: 'Portal', href: '/portal' },
                    { title: 'My classes', href: '/portal/teaching' },
                    { title: unit.name },
                ]}
                actions={
                    canTakeAttendance && (
                        <Button asChild>
                            <Link href={register}>
                                <ClipboardCheck className="size-4" /> Today&apos;s register
                            </Link>
                        </Button>
                    )
                }
            />
            <section className="panel !p-0">
                {students.length === 0 ? (
                    <EmptyState title="No students enrolled" />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Student</th>
                                    <th>Admission number</th>
                                    <th>Gender</th>
                                    <th>Stream</th>
                                </tr>
                            </thead>
                            <tbody>
                                {students.map((s) => (
                                    <tr key={s.id}>
                                        <td>
                                            <Link href={`/school/students/${s.id}`} className="font-medium hover:text-primary">
                                                {s.name}
                                            </Link>
                                        </td>
                                        <td>{s.admissionNumber}</td>
                                        <td>{s.gender ?? '—'}</td>
                                        <td>{s.stream ?? '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>
        </>
    );
}
