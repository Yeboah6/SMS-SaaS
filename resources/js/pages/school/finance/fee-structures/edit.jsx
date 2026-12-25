import { Head } from '@inertiajs/react';

import { FeeStructureForm } from '@/components/finance/fee-structure-form';
import { PageHeader } from '@/components/shared/page-header';

export default function EditFeeStructure({ structure, options, currency }) {
    return (
        <>
            <Head title={`Edit ${structure.name}`} />
            <PageHeader
                title={`Edit ${structure.name}`}
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Fee structures', href: '/school/finance/fee-structures' },
                    { title: structure.name, href: `/school/finance/fee-structures/${structure.id}` },
                    { title: 'Edit' },
                ]}
            />
            <div className="panel max-w-5xl">
                <FeeStructureForm structure={structure} options={options} currency={currency} />
            </div>
        </>
    );
}
