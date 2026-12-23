import { Head } from '@inertiajs/react';

import { StaffForm } from '@/components/people/staff-form';

import { PageHeader } from '@/components/shared/page-header';

export default function CreateStaff({ category, options, numbering, identityDomain }) {
    return (
        <>
            <Head title={`Add ${category.singular}`} />
            <PageHeader
                title={`Add ${category.singular}`}
                breadcrumbs={[{ title: category.plural, href: category.base }, { title: 'Add' }]}
            />
            <div className="panel max-w-5xl">
                <StaffForm category={category} options={options} numberExample={numbering.example} identityDomain={identityDomain} />
            </div>
        </>
    );
}
