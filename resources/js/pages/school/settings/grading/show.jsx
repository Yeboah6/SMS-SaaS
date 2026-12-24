import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';

import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';

export default function ShowGradingSystem({ system }) {
    const [processing, setProcessing] = useState(false);

    return (
        <>
            <Head title={system.name} />
            <PageHeader
                title={system.name}
                description={system.description ?? undefined}
                breadcrumbs={[
                    { title: 'Settings', href: '/school/settings' },
                    { title: 'Grading', href: '/school/settings/grading' },
                    { title: system.name },
                ]}
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        {system.isDefault && <StatusBadge value="default" />}
                        {!system.isActive && <StatusBadge value="inactive" />}
                        <Button variant="outline" asChild>
                            <Link href={`/school/settings/grading/${system.publicId}/edit`}>Edit</Link>
                        </Button>
                        {!system.isDefault && system.isActive && (
                            <ConfirmDialog
                                trigger={<Button>Make default</Button>}
                                title={`Make ${system.name} the default?`}
                                description="The default grading system is used unless another one is chosen."
                                confirmLabel="Make default"
                                processing={processing}
                                onConfirm={(_, close) =>
                                    router.post(
                                        `/school/settings/grading/${system.publicId}/default`,
                                        {},
                                        {
                                            preserveScroll: true,
                                            onStart: () => setProcessing(true),
                                            onFinish: () => setProcessing(false),
                                            onSuccess: close,
                                        },
                                    )
                                }
                            />
                        )}
                    </div>
                }
            />
            <div className="panel max-w-4xl overflow-x-auto p-0">
                <table className="data-table">
                    <thead>
                        <tr>
                            <th>Grade</th>
                            <th>Range (%)</th>
                            <th>Remark</th>
                            <th>Description</th>
                            <th>Points</th>
                            <th>Result</th>
                        </tr>
                    </thead>
                    <tbody>
                        {system.bands.map((band) => (
                            <tr key={band.code}>
                                <td className="font-medium">{band.code}</td>
                                <td className="whitespace-nowrap">
                                    {band.minScore} – {band.maxScore}
                                </td>
                                <td>{band.remark ?? '—'}</td>
                                <td>{band.description ?? '—'}</td>
                                <td>{band.gradePoint ?? '—'}</td>
                                <td>{band.isPass ? 'Pass' : 'Fail'}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </>
    );
}
