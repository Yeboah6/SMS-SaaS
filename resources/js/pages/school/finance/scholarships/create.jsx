import { Head } from '@inertiajs/react';

import { ScholarshipForm } from '@/components/finance/scholarship-form';
import { PageHeader } from '@/components/shared/page-header';

export default function CreateScholarship({ options, currency }) {
    return (
        <>
            <Head title="New scholarship" />
            <PageHeader
                title="New scholarship"
                description="Set up what the scholarship covers, then award it to students."
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Scholarships', href: '/school/finance/scholarships' },
                    { title: 'New' },
                ]}
            />
            <ScholarshipForm
                options={options}
                currency={currency}
                url="/school/finance/scholarships"
                cancelHref="/school/finance/scholarships"
                submitLabel="Create scholarship"
            />
        </>
    );
}
