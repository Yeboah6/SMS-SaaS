import { Head } from '@inertiajs/react';

import { SupplierForm } from '@/components/finance/supplier-form';
import { PageHeader } from '@/components/shared/page-header';

export default function CreateSupplier({ statuses }) {
    return (
        <>
            <Head title="New supplier" />
            <PageHeader
                title="New supplier"
                description="Used for stock purchases and expenses."
                breadcrumbs={[{ title: 'Suppliers', href: '/school/suppliers' }, { title: 'New' }]}
            />
            <SupplierForm statuses={statuses} url="/school/suppliers" cancelHref="/school/suppliers" submitLabel="Add supplier" />
        </>
    );
}
