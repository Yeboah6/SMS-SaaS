import { Head } from '@inertiajs/react';
import { AcademicYearForm } from '@/components/school-settings/academic-year-form';
import { PageHeader } from '@/components/shared/page-header';

export default function CreateAcademicYear() {
    return (
        <>
            <Head title="New academic year" />
            <PageHeader
                title="New academic year"
                breadcrumbs={[
                    { title: 'Settings', href: '/school/settings' },
                    { title: 'Academic years', href: '/school/settings/academic-years' },
                    { title: 'New' },
                ]}
            />
            <div className="panel max-w-5xl">
                <AcademicYearForm cancelHref="/school/settings/academic-years" />
            </div>
        </>
    );
}
