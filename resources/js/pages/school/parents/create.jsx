import { Head } from '@inertiajs/react';

import { GuardianForm } from '@/components/people/guardian-form';
import { PageHeader } from '@/components/shared/page-header';

export default function CreateParent({ options }) {
    return (
        <>
            <Head title="Add parent" />
            <PageHeader
                title="Add parent or guardian"
                description="Link the parent to students from the student's record."
                breadcrumbs={[{ title: 'Parents/Guardians', href: '/school/parents' }, { title: 'Add' }]}
            />
            <div className="panel max-w-5xl">
                <GuardianForm options={options} />
            </div>
        </>
    );
}
