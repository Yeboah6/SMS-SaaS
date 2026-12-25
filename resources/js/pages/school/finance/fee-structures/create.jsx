import { Head } from '@inertiajs/react';

import { FeeStructureForm } from '@/components/finance/fee-structure-form';
import { PageHeader } from '@/components/shared/page-header';

export default function CreateFeeStructure({ options, currency }) {
    return (
        <>
            <Head title="New fee structure" />
            <PageHeader
                title="New fee structure"
                description="Saved as a draft. Nothing is billed until you activate it and generate invoices."
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Fee structures', href: '/school/finance/fee-structures' },
                    { title: 'New' },
                ]}
            />
            <div className="panel max-w-5xl">
                <FeeStructureForm options={options} currency={currency} />
            </div>
        </>
    );
}
