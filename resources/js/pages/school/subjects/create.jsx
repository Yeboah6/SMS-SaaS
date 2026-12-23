import { Head } from '@inertiajs/react';
import { SubjectForm } from '@/components/people/subject-form';
import { PageHeader } from '@/components/shared/page-header';

export default function CreateSubject({ options }) {
    return (
        <>
            <Head title="Add subject" />
            <PageHeader title="Add subject" breadcrumbs={[{ title: 'Subjects', href: '/school/subjects' }, { title: 'Add' }]} />
            <div className="panel max-w-5xl">
                <SubjectForm options={options} />
            </div>
        </>
    );
}
