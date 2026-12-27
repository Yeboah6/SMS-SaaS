import { Link } from '@inertiajs/react';

import { formatDate, titleCase } from '@/utils/format';

function contextText(context) {
    return (
        Object.entries(context ?? {})
            .map(([key, value]) => `${titleCase(key)}: ${value}`)
            .join(' · ') || '—'
    );
}

/**
 * Read-only activity log rows (Phase 14), shared by the school and platform logs. The server has already removed
 * passwords, tokens, secrets and message contents from `context`; nothing here can change or delete an entry.
 */
export function ActivityTable({ logs, showSchool = false }) {
    const headings = ['When', 'Action', 'Done by', showSchool ? 'School or record' : 'Record', 'Details', 'From'];

    return (
        <div className="table-wrap">
            <table className="data-table">
                <thead>
                    <tr>
                        {headings.map((h) => (
                            <th key={h} scope="col">
                                {h}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {logs.map((log) => (
                        <tr key={log.id}>
                            <td className="whitespace-nowrap text-muted-foreground">{formatDate(log.at, true)}</td>
                            <td>
                                <p className="font-medium">{log.label}</p>
                                <p className="font-mono text-[10px] text-muted-foreground">{log.action}</p>
                            </td>
                            <td>{log.actor?.name ?? 'System'}</td>
                            <td>
                                {showSchool && log.school ? (
                                    <Link href={`/platform/schools/${log.school.publicId}`} className="hover:text-primary">
                                        {log.school.name}
                                    </Link>
                                ) : (
                                    (log.target ?? '—')
                                )}
                            </td>
                            <td className="max-w-md text-[11px] break-words text-muted-foreground">{contextText(log.context)}</td>
                            <td className="text-[11px] whitespace-nowrap text-muted-foreground">
                                {log.ip ?? '—'}
                                {log.client ? <span className="block">{log.client}</span> : null}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
