import { Head } from '@inertiajs/react';
import { ExaminationForm } from '@/components/academics/examination-form';
import { PageHeader } from '@/components/shared/page-header';

export default function EditExamination({ examination, ...props }) {
    return (
        <>
            <Head title={`Edit ${examination.name}`} />
            <PageHeader
                title={`Edit ${examination.name}`}
                breadcrumbs={[
                    { title: 'Examinations', href: '/school/examinations' },
                    { title: examination.name, href: `/school/examinations/${examination.id}` },
                    { title: 'Edit' },
                ]}
            />
            <div className="panel max-w-4xl">
                <ExaminationForm examination={examination} locked={examination.status !== 'draft'} {...props} />
            </div>
        </>
    );
}
