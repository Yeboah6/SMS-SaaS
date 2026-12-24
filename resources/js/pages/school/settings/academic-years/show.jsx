import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';

import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

export default function ShowAcademicYear({ year }) {
    const [processing, setProcessing] = useState(false);
    const post = (url, close) =>
        router.post(
            url,
            {},
            { preserveScroll: true, onStart: () => setProcessing(true), onFinish: () => setProcessing(false), onSuccess: close },
        );
    const hasActiveTerm = year.terms.some((t) => t.status === 'active');

    return (
        <>
            <Head title={year.name} />
            <PageHeader
                title={year.name}
                description={`${year.startDate} – ${year.endDate}${year.code ? ` · ${year.code}` : ''}`}
                breadcrumbs={[
                    { title: 'Settings', href: '/school/settings' },
                    { title: 'Academic years', href: '/school/settings/academic-years' },
                    { title: year.name },
                ]}
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        {year.isCurrent && <Badge variant="success">Current dates</Badge>}
                        <StatusBadge value={year.status} />
                        {year.status !== 'closed' && (
                            <Button variant="outline" asChild>
                                <Link href={`/school/settings/academic-years/${year.id}/edit`}>Edit</Link>
                            </Button>
                        )}
                        {year.status === 'planned' && (
                            <ConfirmDialog
                                trigger={<Button>Make current</Button>}
                                title={`Make ${year.name} the current year?`}
                                description="Only one academic year can be current. Close the current year first if there is one."
                                confirmLabel="Make current"
                                processing={processing}
                                onConfirm={(_, close) => post(`/school/settings/academic-years/${year.id}/activate`, close)}
                            />
                        )}
                        {year.status === 'planned' && (
                            <ConfirmDialog
                                trigger={<Button variant="outline">Delete</Button>}
                                title={`Delete ${year.name}?`}
                                description="Only a planned year that nothing refers to can be deleted. Years with enrolments, registers, examinations or other records are kept as academic history."
                                confirmLabel="Delete year"
                                destructive
                                processing={processing}
                                onConfirm={(_, close) =>
                                    router.delete(`/school/settings/academic-years/${year.id}`, {
                                        onStart: () => setProcessing(true),
                                        onFinish: () => setProcessing(false),
                                        onSuccess: close,
                                    })
                                }
                            />
                        )}
                        {year.status === 'active' && (
                            <ConfirmDialog
                                trigger={<Button variant="outline">Close year</Button>}
                                title={`Close ${year.name}?`}
                                description="A closed year can no longer be edited or made current. Its current term is closed as well."
                                confirmLabel="Close year"
                                destructive
                                processing={processing}
                                onConfirm={(_, close) => post(`/school/settings/academic-years/${year.id}/close`, close)}
                            />
                        )}
                    </div>
                }
            />
            <div className="panel max-w-5xl overflow-x-auto p-0">
                <table className="data-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Term</th>
                            <th>Code</th>
                            <th>Dates</th>
                            <th>Status</th>
                            <th className="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {year.terms.map((term) => (
                            <tr key={term.id}>
                                <td>{term.sequence}</td>
                                <td className="font-medium">
                                    {term.name}
                                    {term.isCurrent && <span className="ml-2 text-xs font-normal text-success">· today</span>}
                                </td>
                                <td>{term.code ?? '—'}</td>
                                <td className="whitespace-nowrap">
                                    {term.startDate} – {term.endDate}
                                </td>
                                <td>
                                    <StatusBadge value={term.status} />
                                </td>
                                <td className="text-right">
                                    {term.status === 'planned' && year.status === 'active' && !hasActiveTerm && (
                                        <ConfirmDialog
                                            trigger={<Button size="sm">Make current</Button>}
                                            title={`Make ${term.name} the current term?`}
                                            description="Only one term can be current."
                                            confirmLabel="Make current"
                                            processing={processing}
                                            onConfirm={(_, close) => post(`/school/settings/academic-terms/${term.id}/activate`, close)}
                                        />
                                    )}
                                    {term.status === 'active' && (
                                        <ConfirmDialog
                                            trigger={
                                                <Button size="sm" variant="outline">
                                                    Close term
                                                </Button>
                                            }
                                            title={`Close ${term.name}?`}
                                            description="A closed term cannot be reopened."
                                            confirmLabel="Close term"
                                            destructive
                                            processing={processing}
                                            onConfirm={(_, close) => post(`/school/settings/academic-terms/${term.id}/close`, close)}
                                        />
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {year.status === 'planned' && (
                <p className="mt-3 text-xs text-muted-foreground">Make the year current before choosing its current term.</p>
            )}
        </>
    );
}
