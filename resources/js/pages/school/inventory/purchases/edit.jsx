import { Head } from '@inertiajs/react';

import { PurchaseForm } from '@/components/inventory/purchase-form';
import { PageHeader } from '@/components/shared/page-header';

export default function EditPurchase({ purchase, options, today, currency }) {
    return (
        <>
            <Head title={`Edit ${purchase.reference}`} />
            <PageHeader
                title={`Edit ${purchase.reference}`}
                description="Only a draft can be changed."
                breadcrumbs={[
                    { title: 'Inventory', href: '/school/inventory/items' },
                    { title: 'Purchases', href: '/school/inventory/purchases' },
                    { title: purchase.reference, href: `/school/inventory/purchases/${purchase.id}` },
                    { title: 'Edit' },
                ]}
            />
            <PurchaseForm
                initial={purchase.form}
                options={options}
                today={today}
                currency={currency}
                url={`/school/inventory/purchases/${purchase.id}`}
                method="put"
                cancelHref={`/school/inventory/purchases/${purchase.id}`}
                submitLabel="Save draft"
            />
        </>
    );
}
