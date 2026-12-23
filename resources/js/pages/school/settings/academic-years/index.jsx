import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';

import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';

export default function AcademicYearsIndex({ years }) {
    return (
        <>
            <Head title="Academic years" />
            <PageHeader
                title="Academic years and terms"
                description="Only one year and one term can be current at a time."
                breadcrumbs={[{ title: 'School' }, { title: 'Settings', href: '/school/settings' }, { title: 'Academic years' }]}
                actions={
                    <Button asChild>
                        <Link href="/school/settings/academic-years/create">
                            <Plus className="size-4" /> New academic year
                        </Link>
                    </Button>
                }
            />
            {years.length === 0 ? (
                <EmptyState title="No academic years yet" description="Create your first academic year and its terms." />
            ) : (
                <div className="panel overflow-x-auto p-0">
                    <table className="data-table">
                        <thead>
                            <tr>
                                <th>Year</th>
                                <th>Code</th>
                                <th>Dates</th>
                                <th>Terms</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            {years.map((year) => (
                                <tr key={year.id}>
                                    <td>
                                        <Link
                                            href={`/school/settings/academic-years/${year.id}`}
                                            className="font-medium text-primary hover:underline"
                                        >
                                            {year.name}
                                        </Link>
                                    </td>
                                    <td>{year.code ?? '—'}</td>
                                    <td className="whitespace-nowrap">
                                        {year.startDate} – {year.endDate}
                                    </td>
                                    <td>{year.terms.map((t) => t.name).join(', ') || '—'}</td>
                                    <td>
                                        <StatusBadge value={year.status} />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </>
    );
}
