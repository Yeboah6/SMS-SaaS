import { Head } from '@inertiajs/react';

import { StaffForm } from '@/components/people/staff-form';

import { PageHeader } from '@/components/shared/page-header';

export default function EditStaff({ category, member, options }) {
    const name = `${member.firstName} ${member.lastName}`;

    return (
        <>
            <Head title={`Edit ${name}`} />
            <PageHeader
                title={`Edit ${name}`}
                breadcrumbs={[
                    { title: category.plural, href: category.base },
                    { title: name, href: `${category.base}/${member.id}` },
                    { title: 'Edit' },
                ]}
            />
            <div className="panel max-w-5xl">
                <StaffForm category={category} member={member} options={options} />
            </div>
        </>
    );
}
