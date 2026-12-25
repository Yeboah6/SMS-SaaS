import { Head, Link } from '@inertiajs/react';
import { FileBarChart } from 'lucide-react';

import { PageHeader } from '@/components/shared/page-header';

/** Report list shared by the finance and inventory sections. */
export default function Reports({ reports, base, section }) {
    const home =
        section === 'Finance'
            ? { title: 'School finance', href: '/school/finance' }
            : { title: 'Inventory', href: '/school/inventory/items' };

    return (
        <>
            <Head title={`${section} reports`} />
            <PageHeader
                title={`${section} reports`}
                description="Worked out from the school's own records when you open them."
                breadcrumbs={[home, { title: 'Reports' }]}
            />
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                {reports.map((report) => (
                    <Link key={report.key} href={`${base}/${report.key}`} className="panel block transition-colors hover:border-primary">
                        <div className="flex items-start gap-3">
                            <span className="grid size-9 shrink-0 place-items-center rounded-xl bg-accent text-primary">
                                <FileBarChart className="size-4" />
                            </span>
                            <div className="min-w-0">
                                <p className="font-medium">{report.title}</p>
                                <p className="mt-1 text-xs text-muted-foreground">{report.description}</p>
                            </div>
                        </div>
                    </Link>
                ))}
            </div>
        </>
    );
}
