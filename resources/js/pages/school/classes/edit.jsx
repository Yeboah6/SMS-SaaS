import { Head } from '@inertiajs/react';
import { ClassForm } from '@/components/people/class-form';
import { PageHeader } from '@/components/shared/page-header';

export default function EditClass({ schoolClass, options }) {
    return (
        <>
            <Head title={`Edit ${schoolClass.name}`} />
            <PageHeader
                title={`Edit ${schoolClass.name}`}
                breadcrumbs={[
                    { title: 'Classes', href: '/school/classes' },
                    { title: schoolClass.name, href: `/school/classes/${schoolClass.id}` },
                    { title: 'Edit' },
                ]}
            />
            <div className="panel max-w-5xl">
                <ClassForm schoolClass={schoolClass} options={options} />
            </div>
        </>
    );
}
