import { Head } from '@inertiajs/react';
import { ExaminationForm } from '@/components/academics/examination-form';
import { PageHeader } from '@/components/shared/page-header';

export default function CreateExamination(props) {
    return (
        <>
            <Head title="New examination" />
            <PageHeader
                title="New examination"
                description="Set up the examination and its weighted components. Papers are scheduled next; marks entry opens when you are ready."
                breadcrumbs={[{ title: 'Examinations', href: '/school/examinations' }, { title: 'New' }]}
            />
            <div className="panel max-w-4xl">
                <ExaminationForm {...props} />
            </div>
        </>
    );
}
