import { Head } from '@inertiajs/react';
import { SubjectForm } from '@/components/people/subject-form';
import { PageHeader } from '@/components/shared/page-header';

export default function EditSubject({ subject, options }) {
    return (
        <>
            <Head title={`Edit ${subject.name}`} />
            <PageHeader
                title={`Edit ${subject.name}`}
                breadcrumbs={[
                    { title: 'Subjects', href: '/school/subjects' },
                    { title: subject.name, href: `/school/subjects/${subject.id}` },
                    { title: 'Edit' },
                ]}
            />
            <div className="panel max-w-5xl">
                <SubjectForm subject={subject} options={options} />
            </div>
        </>
    );
}
