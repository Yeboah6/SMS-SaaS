import { Head } from '@inertiajs/react';
import { AcademicYearForm } from '@/components/school-settings/academic-year-form';

import { PageHeader } from '@/components/shared/page-header';

export default function EditAcademicYear({ year }) {
    return (
        <>
            <Head title={`Edit ${year.name}`} />
            <PageHeader
                title={`Edit ${year.name}`}
                breadcrumbs={[
                    { title: 'Settings', href: '/school/settings' },
                    { title: 'Academic years', href: '/school/settings/academic-years' },
                    { title: year.name, href: `/school/settings/academic-years/${year.id}` },
                    { title: 'Edit' },
                ]}
            />
            <div className="panel max-w-5xl">
                <AcademicYearForm year={year} cancelHref={`/school/settings/academic-years/${year.id}`} />
            </div>
        </>
    );
}
