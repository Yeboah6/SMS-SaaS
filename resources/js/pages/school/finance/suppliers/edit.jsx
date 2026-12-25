import { Head } from '@inertiajs/react';

import { SupplierForm } from '@/components/finance/supplier-form';
import { PageHeader } from '@/components/shared/page-header';

export default function EditSupplier({ supplier, statuses }) {
    return (
        <>
            <Head title={`Edit ${supplier.name}`} />
            <PageHeader
                title={`Edit ${supplier.name}`}
                breadcrumbs={[
                    { title: 'Suppliers', href: '/school/suppliers' },
                    { title: supplier.name, href: `/school/suppliers/${supplier.id}` },
                    { title: 'Edit' },
                ]}
            />
            <SupplierForm
                initial={supplier.form}
                statuses={statuses}
                url={`/school/suppliers/${supplier.id}`}
                method="put"
                cancelHref={`/school/suppliers/${supplier.id}`}
                submitLabel="Save supplier"
            />
        </>
    );
}
