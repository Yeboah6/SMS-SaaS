import { Link } from '@inertiajs/react';

import { StatusPicker } from '@/components/academics/status-picker';
import { EmptyState } from '@/components/shared/empty-state';
import { Button } from '@/components/ui/button';

/** The register grid: each student with a status picker and an optional remark. Values live in `marks`. */
export function RegisterSheet({ students, statuses, marks, onChange, disabled = false, errors = {}, historyLinks = false }) {
    const counts = Object.values(marks).reduce((acc, m) => ({ ...acc, [m.status]: (acc[m.status] ?? 0) + 1 }), {});
    const setAll = (status) => onChange(Object.fromEntries(students.map((s) => [s.id, { ...(marks[s.id] ?? {}), status }])));

    if (students.length === 0) {
        return (
            <EmptyState
                title="No students on this register"
                description="Only students actively enrolled in the class (or stream) on the date are listed."
            />
        );
    }

    return (
        <>
            <div className="flex flex-wrap items-center justify-between gap-2 border-b p-4">
                <div className="flex flex-wrap gap-3 text-xs text-muted-foreground">
                    {statuses.map((s) => (
                        <span key={s.value}>
                            {s.label}: <strong className="text-foreground">{counts[s.value] ?? 0}</strong>
                        </span>
                    ))}
                    <span>
                        Not marked:{' '}
                        <strong className="text-foreground">{students.length - Object.values(marks).filter((m) => m.status).length}</strong>
                    </span>
                </div>
                {!disabled && (
                    <Button type="button" size="sm" variant="outline" onClick={() => setAll(statuses[0]?.value)}>
                        Mark everyone {statuses[0]?.label.toLowerCase()}
                    </Button>
                )}
            </div>
            <div className="table-wrap">
                <table className="data-table">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Status</th>
                            <th>Remark</th>
                        </tr>
                    </thead>
                    <tbody>
                        {students.map((s) => (
                            <tr key={s.id}>
                                <td className="whitespace-nowrap">
                                    {historyLinks ? (
                                        <Link href={`/school/attendance/students/${s.publicId}`} className="font-medium hover:text-primary">
                                            {s.name}
                                        </Link>
                                    ) : (
                                        <span className="font-medium">{s.name}</span>
                                    )}
                                    <span className="block text-xs text-muted-foreground">{s.admissionNumber}</span>
                                    {errors[`marks.${s.id}.status`] && (
                                        <span className="block text-xs text-destructive">{errors[`marks.${s.id}.status`]}</span>
                                    )}
                                </td>
                                <td>
                                    <StatusPicker
                                        name={`Status of ${s.name}`}
                                        statuses={statuses}
                                        value={marks[s.id]?.status}
                                        disabled={disabled}
                                        onChange={(status) => onChange({ ...marks, [s.id]: { ...(marks[s.id] ?? {}), status } })}
                                    />
                                </td>
                                <td>
                                    <input
                                        className="field min-w-40"
                                        aria-label={`Remark for ${s.name}`}
                                        maxLength={255}
                                        disabled={disabled}
                                        value={marks[s.id]?.remarks ?? ''}
                                        onChange={(e) =>
                                            onChange({ ...marks, [s.id]: { ...(marks[s.id] ?? {}), remarks: e.target.value } })
                                        }
                                    />
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </>
    );
}
