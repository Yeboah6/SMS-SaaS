import { Head } from '@inertiajs/react';
import { ClassForm } from '@/components/people/class-form';
import { PageHeader } from '@/components/shared/page-header';

export default function CreateClass({ options }) {
    return (
        <>
            <Head title="Add class" />
            <PageHeader title="Add class" breadcrumbs={[{ title: 'Classes', href: '/school/classes' }, { title: 'Add' }]} />
            <div className="panel max-w-5xl">
                <ClassForm options={options} />
            </div>
        </>
    );
}
