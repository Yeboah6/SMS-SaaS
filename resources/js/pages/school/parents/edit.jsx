import { Head } from '@inertiajs/react';

import { GuardianForm } from '@/components/people/guardian-form';
import { PageHeader } from '@/components/shared/page-header';

export default function EditParent({ guardian, options }) {
    const name = `${guardian.firstName} ${guardian.lastName}`;

    return (
        <>
            <Head title={`Edit ${name}`} />
            <PageHeader
                title={`Edit ${name}`}
                breadcrumbs={[
                    { title: 'Parents/Guardians', href: '/school/parents' },
                    { title: name, href: `/school/parents/${guardian.id}` },
                    { title: 'Edit' },
                ]}
            />
            <div className="panel max-w-5xl">
                <GuardianForm guardian={guardian} options={options} />
            </div>
        </>
    );
}
