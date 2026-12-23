import { Head, Link, router } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useState } from 'react';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';

export default function StudentImport({ import: data, rows, capacity }) {
    const [processing, setProcessing] = useState(false);
    const base = `/school/students/imports/${data.id}`;
    const previewing = data.status === 'previewed';

    return (
        <>
            <Head title={`Import ${data.file}`} />
            <PageHeader
                title={data.file}
                description={
                    previewing
                        ? 'Check the preview. Only valid rows are imported; invalid and duplicate rows are skipped and can be downloaded for correction.'
                        : undefined
                }
                breadcrumbs={[
                    { title: 'Students', href: '/school/students' },
                    { title: 'Import', href: '/school/students/imports' },
                    { title: data.file },
                ]}
                actions={
                    <>
                        {data.hasFailedRows && (
                            <Button variant="outline" asChild>
                                <a href={`${base}/failed`}>
                                    <Download className="size-4" /> Rows to correct
                                </a>
                            </Button>
                        )}
                        {previewing && (
                            <>
                                <Button variant="outline" disabled={processing} onClick={() => router.post(`${base}/cancel`)}>
                                    Cancel import
                                </Button>
                                <ConfirmDialog
                                    trigger={
                                        <Button disabled={processing || data.valid === 0 || capacity?.fits === false}>
                                            Import {data.valid} students
                                        </Button>
                                    }
                                    title="Confirm import"
                                    description={`${data.valid} students will be created${data.enrol ? ' and enrolled in their classes' : ' as applicants'}. This cannot be undone automatically.`}
                                    confirmLabel="Import"
                                    processing={processing}
                                    onConfirm={(_, close) => {
                                        setProcessing(true);
                                        router.post(`${base}/confirm`, {}, { onFinish: () => setProcessing(false), onSuccess: close });
                                    }}
                                />
                            </>
                        )}
                    </>
                }
            />
            <div className="mb-4 grid gap-3 sm:grid-cols-5">
                {[
                    ['Status', <StatusBadge key="s" value={data.status} />],
                    ['Rows', data.total],
                    ['Valid', data.valid],
                    ['Invalid', data.invalid],
                    ['Duplicates', data.duplicate],
                ].map(([label, value]) => (
                    <div key={String(label)} className="panel">
                        <p className="text-xs text-muted-foreground">{label}</p>
                        <p className="mt-1 text-lg font-semibold">{value}</p>
                    </div>
                ))}
            </div>
            {data.error && <p className="mb-4 rounded-xl bg-danger-soft p-3 text-sm text-destructive">{data.error}</p>}
            {capacity && data.enrol && (
                <p
                    className={`mb-4 rounded-xl border p-3 text-sm ${capacity.fits ? 'text-muted-foreground' : 'border-transparent bg-danger-soft text-destructive'}`}
                >
                    {capacity.fits
                        ? `${capacity.rows} students will be enrolled${capacity.remaining !== null ? `; ${capacity.remaining} places are currently left` : ''}. Capacity is checked again when you confirm.`
                        : capacity.message}
                </p>
            )}
            {data.status === 'completed' && (
                <p className="mb-4 rounded-xl border p-3 text-sm">
                    {data.imported} students imported.{' '}
                    <Link href="/school/students" className="text-primary">
                        View students
                    </Link>
                </p>
            )}
            {rows.data.length > 0 && (
                <section className="panel !p-0">
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    {['Row', 'Name', 'Gender', 'Class', 'Parent', 'Status', 'Problems'].map((h) => (
                                        <th key={h}>{h}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {rows.data.map((r) => (
                                    <tr key={r.row}>
                                        <td>{r.row}</td>
                                        <td className="font-medium">{r.name || '—'}</td>
                                        <td>{r.gender || '—'}</td>
                                        <td>{r.class || '—'}</td>
                                        <td>{r.guardian || '—'}</td>
                                        <td>
                                            <StatusBadge value={r.status} />
                                        </td>
                                        <td className="text-xs text-destructive">{r.errors.join(' ')}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <Pagination meta={rows.meta} onPage={(page) => router.get(base, { page }, { preserveScroll: true })} />
                </section>
            )}
        </>
    );
}
