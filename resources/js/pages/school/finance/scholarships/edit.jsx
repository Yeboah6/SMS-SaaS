import { Head } from '@inertiajs/react';

import { ScholarshipForm } from '@/components/finance/scholarship-form';
import { PageHeader } from '@/components/shared/page-header';

export default function EditScholarship({ scholarship, options, currency }) {
    return (
        <>
            <Head title={`Edit ${scholarship.name}`} />
            <PageHeader
                title={`Edit ${scholarship.name}`}
                description="Changes apply to invoices generated from now on. Invoices already issued are unchanged."
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Scholarships', href: '/school/finance/scholarships' },
                    { title: scholarship.name, href: `/school/finance/scholarships/${scholarship.id}` },
                    { title: 'Edit' },
                ]}
            />
            <ScholarshipForm
                initial={scholarship.form}
                options={options}
                currency={currency}
                url={`/school/finance/scholarships/${scholarship.id}`}
                method="put"
                cancelHref={`/school/finance/scholarships/${scholarship.id}`}
                submitLabel="Save scholarship"
            />
        </>
    );
}
